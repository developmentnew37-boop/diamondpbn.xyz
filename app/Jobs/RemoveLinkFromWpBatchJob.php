<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Models\WpBatchSiteChunk;
use App\Models\WpLink;
use App\Services\WpApiService;
use App\Support\UnicodeUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * When an admin deletes a link from the WP batch (trash icon in "All Links" table):
 * 1. Remove the link from the batch (chunk payloads, counts, and link record) so the UI updates.
 * 2. Best-effort remove from remote sites via DELETE /hidden-links/by-url.
 *
 * Queue: remove_link_from_wp_batch
 * Trace logs: storage/logs/wp-link-delete.log (channel wp_link_delete)
 */
class RemoveLinkFromWpBatchJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_wp_batch';

    public int $timeout = 600;

    public int $tries = 1;

    /** Release unique lock if the job is killed/stuck so re-delete works. */
    public int $uniqueFor = 700;

    public function __construct(
        public WpBatch $batch,
        public WpLink $link
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return 'Remove link from WP batch (batch '.$this->batch->id.', link '.$this->link->id.')';
    }

    public function uniqueId(): string
    {
        return 'remove-link-from-wp-batch-'.$this->batch->id.'-'.$this->link->id;
    }

    public function handle(WpApiService $api): void
    {
        $log = Log::channel('wp_link_delete');

        $batch = $this->batch->fresh();
        $link = $this->link->fresh();
        if (! $batch || ! $link || $link->wp_batch_id !== $batch->id) {
            $log->info('RemoveLinkFromWpBatchJob: skipped', [
                'wp_batch_id' => $this->batch->id ?? null,
                'wp_link_id' => $this->link->id ?? null,
                'reason' => 'batch/link missing or mismatched',
            ]);

            return;
        }

        $linkId = $link->id;
        $batchId = $batch->id;
        $normalizedUrl = UnicodeUrl::normalize((string) $link->url);

        $log->info('RemoveLinkFromWpBatchJob: start', [
            'wp_batch_id' => $batchId,
            'wp_link_id' => $linkId,
            'url' => $normalizedUrl,
        ]);

        $chunks = WpBatchSiteChunk::where('wp_batch_id', $batchId)->with('wpSite')->get();

        $sitesToUpdate = [];

        foreach ($chunks as $chunk) {
            $linksPayload = $chunk->links_payload ?? [];

            foreach ($linksPayload as $index => $linkData) {
                $payloadUrl = UnicodeUrl::normalize((string) ($linkData['url'] ?? ''));
                if ($payloadUrl !== '' && $payloadUrl === $normalizedUrl) {
                    if (! isset($sitesToUpdate[$chunk->wp_site_id])) {
                        $sitesToUpdate[$chunk->wp_site_id] = [
                            'site' => $chunk->wpSite,
                            'chunks' => [],
                        ];
                    }

                    $sitesToUpdate[$chunk->wp_site_id]['chunks'][] = [
                        'chunk' => $chunk,
                        'index' => $index,
                    ];
                    break;
                }
            }
        }

        $sitesMatched = count($sitesToUpdate);
        $log->info('RemoveLinkFromWpBatchJob: scan_done', [
            'wp_batch_id' => $batchId,
            'wp_link_id' => $linkId,
            'url' => $normalizedUrl,
            'chunks_scanned' => $chunks->count(),
            'sites_matched' => $sitesMatched,
        ]);

        if ($sitesMatched === 0) {
            $log->warning('RemoveLinkFromWpBatchJob: no_sites_matched', [
                'wp_batch_id' => $batchId,
                'wp_link_id' => $linkId,
                'url' => $normalizedUrl,
                'note' => 'URL not found in chunk payloads; remotes will be skipped; local delete still runs',
            ]);
        }

        // Remove from dashboard first so UI is not blocked by slow/unreachable remotes.
        $processedToDecrement = 0;
        $successToDecrement = 0;
        $failedToDecrement = 0;

        foreach ($sitesToUpdate as $siteData) {
            foreach ($siteData['chunks'] as $chunkData) {
                $chunk = $chunkData['chunk'];
                $index = $chunkData['index'];

                $linksPayload = $chunk->links_payload ?? [];
                $resultsPayload = $chunk->results_payload ?? [];

                $result = $resultsPayload[$index] ?? null;
                $status = $result['status'] ?? '';
                $wasSuccess = in_array($status, ['success', 'completed', 'posted'], true);
                $wasFailed = $result !== null && ! $wasSuccess && ! in_array($status, ['', 'pending', 'processing'], true);
                $wasProcessed = $wasSuccess || $wasFailed;

                if ($wasProcessed) {
                    $processedToDecrement++;
                }
                if ($wasSuccess) {
                    $successToDecrement++;
                } elseif ($wasFailed) {
                    $failedToDecrement++;
                }

                array_splice($linksPayload, $index, 1);
                array_splice($resultsPayload, $index, 1);

                $chunk->update([
                    'links_payload' => $linksPayload,
                    'results_payload' => $resultsPayload,
                    'success_count' => max(0, ($chunk->success_count ?? 0) - ($wasSuccess ? 1 : 0)),
                    'failed_count' => max(0, ($chunk->failed_count ?? 0) - ($wasFailed ? 1 : 0)),
                ]);
            }
        }

        $batch->decrement('total_links');
        if ($processedToDecrement > 0) {
            $batch->decrement('processed_count', $processedToDecrement);
        }
        if ($successToDecrement > 0) {
            $batch->decrement('success_count', $successToDecrement);
        }
        if ($failedToDecrement > 0) {
            $batch->decrement('failed_count', $failedToDecrement);
        }

        $batch->recalculateCounters();
        $link->delete();

        $log->info('RemoveLinkFromWpBatchJob: local_done', [
            'wp_batch_id' => $batchId,
            'wp_link_id' => $linkId,
            'url' => $normalizedUrl,
            'local_deleted' => true,
        ]);

        $remoteOk = 0;
        $remoteFail = 0;

        foreach ($sitesToUpdate as $wpSiteId => $siteData) {
            $site = $siteData['site'];
            if (! $site || $normalizedUrl === '') {
                $remoteFail++;
                $log->warning('RemoveLinkFromWpBatchJob: remote_skip_site', [
                    'wp_batch_id' => $batchId,
                    'wp_link_id' => $linkId,
                    'url' => $normalizedUrl,
                    'wp_site_id' => $wpSiteId,
                    'reason' => ! $site ? 'wpSite missing' : 'empty url',
                ]);

                continue;
            }

            try {
                $response = $api->deleteLinkByUrl($site, $normalizedUrl);
                $remoteOk++;
                $log->info('RemoveLinkFromWpBatchJob: remote_ok', [
                    'wp_batch_id' => $batchId,
                    'wp_link_id' => $linkId,
                    'url' => $normalizedUrl,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'deleted_count' => $response['deleted_count'] ?? null,
                ]);
            } catch (\Throwable $e) {
                $remoteFail++;
                $log->warning('RemoveLinkFromWpBatchJob: remote_fail', [
                    'wp_batch_id' => $batchId,
                    'wp_link_id' => $linkId,
                    'url' => $normalizedUrl,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $log->info('RemoveLinkFromWpBatchJob: finish', [
            'wp_batch_id' => $batchId,
            'wp_link_id' => $linkId,
            'url' => $normalizedUrl,
            'sites_matched' => $sitesMatched,
            'remote_ok' => $remoteOk,
            'remote_fail' => $remoteFail,
        ]);

        $batch = $batch->fresh() ?? $batch;
        if ($batch->deleteIfEmpty()) {
            $log->info('RemoveLinkFromWpBatchJob: empty_batch_deleted', [
                'wp_batch_id' => $batchId,
                'wp_link_id' => $linkId,
            ]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::channel('wp_link_delete')->error('RemoveLinkFromWpBatchJob: failed', [
                'wp_batch_id' => $this->batch->id ?? null,
                'wp_link_id' => $this->link->id ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
