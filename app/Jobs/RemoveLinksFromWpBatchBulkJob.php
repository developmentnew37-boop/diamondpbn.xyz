<?php

namespace App\Jobs;

use App\Models\WpBatch;
use App\Models\WpBatchLinkDeleteRun;
use App\Models\WpBatchLinkDeleteRunSite;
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
use Illuminate\Support\Str;

/**
 * Bulk-remove selected links from a WP batch:
 * 1) Local cleanup first
 * 2) One remote DELETE /hidden-links/by-url per site with { "urls": [...] }
 *
 * Queue: remove_link_from_wp_batch
 * Trace: storage/logs/wp-link-delete.log
 */
class RemoveLinksFromWpBatchBulkJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_wp_batch';

    public const MAX_LINKS = 100;

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1900;

    /**
     * @param  array<int, int>  $linkIds
     */
    public function __construct(
        public WpBatch $batch,
        public array $linkIds,
        public string $runUuid = ''
    ) {
        $this->linkIds = array_values(array_unique(array_map('intval', $linkIds)));
        sort($this->linkIds);
        if ($this->runUuid === '') {
            $this->runUuid = (string) Str::uuid();
        }
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return 'Bulk remove WP batch links (batch '.$this->batch->id.', links '.count($this->linkIds).')';
    }

    public function uniqueId(): string
    {
        return 'remove-links-from-wp-batch-bulk-'.$this->batch->id.'-'.md5(implode(',', $this->linkIds));
    }

    public function handle(WpApiService $api): void
    {
        $log = Log::channel('wp_link_delete');
        $batch = $this->batch->fresh();

        if (! $batch) {
            $log->info('RemoveLinksFromWpBatchBulkJob: skipped', [
                'wp_batch_id' => $this->batch->id ?? null,
                'reason' => 'batch missing',
            ]);

            return;
        }

        $run = WpBatchLinkDeleteRun::query()->firstOrCreate(
            ['run_uuid' => $this->runUuid],
            [
                'wp_batch_id' => $batch->id,
                'status' => WpBatchLinkDeleteRun::STATUS_PENDING,
                'links_requested' => count($this->linkIds),
                'link_ids' => $this->linkIds,
                'started_at' => now(),
            ]
        );

        $run->update([
            'status' => WpBatchLinkDeleteRun::STATUS_PROCESSING,
            'started_at' => $run->started_at ?? now(),
        ]);

        $log->info('RemoveLinksFromWpBatchBulkJob: bulk_start', [
            'wp_batch_id' => $batch->id,
            'run_uuid' => $this->runUuid,
            'link_ids_count' => count($this->linkIds),
        ]);

        $links = WpLink::query()
            ->where('wp_batch_id', $batch->id)
            ->whereIn('id', $this->linkIds)
            ->get();

        if ($links->isEmpty()) {
            $run->update([
                'status' => WpBatchLinkDeleteRun::STATUS_COMPLETED,
                'sites_total' => 0,
                'sites_ok' => 0,
                'sites_failed' => 0,
                'completed_at' => now(),
            ]);
            $log->warning('RemoveLinksFromWpBatchBulkJob: no_links_found', [
                'wp_batch_id' => $batch->id,
                'run_uuid' => $this->runUuid,
            ]);

            return;
        }

        $normalizedUrls = [];
        foreach ($links as $link) {
            $normalized = UnicodeUrl::normalize((string) $link->url);
            if ($normalized === '') {
                continue;
            }
            $normalizedUrls[$normalized] = $normalized;
        }
        $normalizedUrls = array_values($normalizedUrls);
        $normalizedUrlSet = array_fill_keys($normalizedUrls, true);

        $chunks = WpBatchSiteChunk::where('wp_batch_id', $batch->id)->with('wpSite')->get();
        $sitesToUpdate = [];

        foreach ($chunks as $chunk) {
            $linksPayload = $chunk->links_payload ?? [];
            $matchedIndexes = [];

            foreach ($linksPayload as $index => $linkData) {
                $payloadUrl = UnicodeUrl::normalize((string) ($linkData['url'] ?? ''));
                if ($payloadUrl !== '' && isset($normalizedUrlSet[$payloadUrl])) {
                    $matchedIndexes[] = $index;
                }
            }

            if ($matchedIndexes === []) {
                continue;
            }

            if (! isset($sitesToUpdate[$chunk->wp_site_id])) {
                $sitesToUpdate[$chunk->wp_site_id] = [
                    'site' => $chunk->wpSite,
                    'urls' => [],
                    'chunks' => [],
                ];
            }

            foreach ($matchedIndexes as $index) {
                $payloadUrl = UnicodeUrl::normalize((string) (($chunk->links_payload[$index]['url'] ?? '')));
                if ($payloadUrl !== '') {
                    $sitesToUpdate[$chunk->wp_site_id]['urls'][$payloadUrl] = $payloadUrl;
                }
            }

            // Remove highest indexes first so splice positions stay valid.
            rsort($matchedIndexes);
            $sitesToUpdate[$chunk->wp_site_id]['chunks'][] = [
                'chunk' => $chunk,
                'indexes' => $matchedIndexes,
            ];
        }

        $sitesMatched = count($sitesToUpdate);
        $log->info('RemoveLinksFromWpBatchBulkJob: bulk_scan_done', [
            'wp_batch_id' => $batch->id,
            'run_uuid' => $this->runUuid,
            'chunks_scanned' => $chunks->count(),
            'sites_matched' => $sitesMatched,
            'urls_count' => count($normalizedUrls),
        ]);

        $processedToDecrement = 0;
        $successToDecrement = 0;
        $failedToDecrement = 0;

        foreach ($sitesToUpdate as $siteData) {
            foreach ($siteData['chunks'] as $chunkData) {
                $chunk = $chunkData['chunk']->fresh() ?? $chunkData['chunk'];
                $linksPayload = $chunk->links_payload ?? [];
                $resultsPayload = $chunk->results_payload ?? [];
                $successDelta = 0;
                $failedDelta = 0;

                foreach ($chunkData['indexes'] as $index) {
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
                        $successDelta++;
                    } elseif ($wasFailed) {
                        $failedToDecrement++;
                        $failedDelta++;
                    }

                    array_splice($linksPayload, $index, 1);
                    array_splice($resultsPayload, $index, 1);
                }

                $chunk->update([
                    'links_payload' => $linksPayload,
                    'results_payload' => $resultsPayload,
                    'success_count' => max(0, ($chunk->success_count ?? 0) - $successDelta),
                    'failed_count' => max(0, ($chunk->failed_count ?? 0) - $failedDelta),
                ]);
            }
        }

        $deletedLinksCount = $links->count();
        if ($deletedLinksCount > 0) {
            $batch->decrement('total_links', $deletedLinksCount);
        }
        if ($processedToDecrement > 0) {
            $batch->decrement('processed_count', $processedToDecrement);
        }
        if ($successToDecrement > 0) {
            $batch->decrement('success_count', $successToDecrement);
        }
        if ($failedToDecrement > 0) {
            $batch->decrement('failed_count', $failedToDecrement);
        }

        WpLink::query()
            ->where('wp_batch_id', $batch->id)
            ->whereIn('id', $links->pluck('id')->all())
            ->delete();

        $batch->recalculateCounters();

        $log->info('RemoveLinksFromWpBatchBulkJob: bulk_local_done', [
            'wp_batch_id' => $batch->id,
            'run_uuid' => $this->runUuid,
            'links_deleted' => $deletedLinksCount,
            'local_deleted' => true,
        ]);

        $run->update([
            'urls' => $normalizedUrls,
        ]);

        $sitesOk = 0;
        $sitesFailed = 0;

        foreach ($sitesToUpdate as $wpSiteId => $siteData) {
            $site = $siteData['site'];
            $urls = array_values($siteData['urls'] ?? []);
            $urlsCount = count($urls);

            if (! $site || $urlsCount === 0) {
                $sitesFailed++;
                WpBatchLinkDeleteRunSite::create([
                    'run_id' => $run->id,
                    'wp_site_id' => $wpSiteId,
                    'api_url' => $site?->api_url,
                    'status' => WpBatchLinkDeleteRunSite::STATUS_SKIPPED,
                    'urls_count' => $urlsCount,
                    'urls' => $urls,
                    'deleted_count' => 0,
                    'message' => ! $site ? 'wpSite missing' : 'empty urls',
                ]);
                $log->warning('RemoveLinksFromWpBatchBulkJob: bulk_remote_skip', [
                    'wp_batch_id' => $batch->id,
                    'run_uuid' => $this->runUuid,
                    'wp_site_id' => $wpSiteId,
                    'urls_count' => $urlsCount,
                ]);

                continue;
            }

            try {
                $result = $api->deleteLinksByUrls($site, $urls);
                $sitesOk++;
                $message = (string) ($result['response']['message'] ?? 'OK');
                if (! empty($result['fallback'])) {
                    $message = 'fallback: '.$message;
                }

                WpBatchLinkDeleteRunSite::create([
                    'run_id' => $run->id,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'status' => WpBatchLinkDeleteRunSite::STATUS_OK,
                    'urls_count' => $urlsCount,
                    'urls' => $urls,
                    'deleted_count' => (int) ($result['deleted_count'] ?? 0),
                    'message' => $message,
                ]);

                $log->info('RemoveLinksFromWpBatchBulkJob: bulk_remote_ok', [
                    'wp_batch_id' => $batch->id,
                    'run_uuid' => $this->runUuid,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'urls_count' => $urlsCount,
                    'deleted_count' => (int) ($result['deleted_count'] ?? 0),
                    'fallback' => (bool) ($result['fallback'] ?? false),
                ]);
            } catch (\Throwable $e) {
                $sitesFailed++;
                WpBatchLinkDeleteRunSite::create([
                    'run_id' => $run->id,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'status' => WpBatchLinkDeleteRunSite::STATUS_FAIL,
                    'urls_count' => $urlsCount,
                    'urls' => $urls,
                    'deleted_count' => 0,
                    'message' => $e->getMessage(),
                ]);

                $log->warning('RemoveLinksFromWpBatchBulkJob: bulk_remote_fail', [
                    'wp_batch_id' => $batch->id,
                    'run_uuid' => $this->runUuid,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'urls_count' => $urlsCount,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $run->update([
            'status' => WpBatchLinkDeleteRun::STATUS_COMPLETED,
            'links_requested' => $deletedLinksCount,
            'sites_total' => $sitesMatched,
            'sites_ok' => $sitesOk,
            'sites_failed' => $sitesFailed,
            'urls' => $normalizedUrls,
            'completed_at' => now(),
        ]);

        $log->info('RemoveLinksFromWpBatchBulkJob: bulk_finish', [
            'wp_batch_id' => $batch->id,
            'run_uuid' => $this->runUuid,
            'sites_matched' => $sitesMatched,
            'sites_ok' => $sitesOk,
            'sites_failed' => $sitesFailed,
            'completed' => max(0, $sitesMatched - $sitesFailed),
        ]);

        $batchId = $batch->id;
        $batch = $batch->fresh() ?? $batch;
        if ($batch->deleteIfEmpty()) {
            $log->info('RemoveLinksFromWpBatchBulkJob: empty_batch_deleted', [
                'wp_batch_id' => $batchId,
                'run_uuid' => $this->runUuid,
            ]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::channel('wp_link_delete')->error('RemoveLinksFromWpBatchBulkJob: failed', [
                'wp_batch_id' => $this->batch->id ?? null,
                'run_uuid' => $this->runUuid,
                'message' => $e->getMessage(),
            ]);
        }

        $run = WpBatchLinkDeleteRun::query()->where('run_uuid', $this->runUuid)->first();
        if ($run) {
            $run->update([
                'status' => WpBatchLinkDeleteRun::STATUS_FAILED,
                'completed_at' => now(),
            ]);
        }
    }
}
