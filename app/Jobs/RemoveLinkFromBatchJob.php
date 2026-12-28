<?php

namespace App\Jobs;

use App\Models\Batch;
use App\Models\BatchDomainChunk;
use App\Models\Link;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * When an admin deletes a link from the batch (trash icon in "All Links" table):
 * 1. Remove the link from the batch locally (chunk payloads, counts, link record).
 * 2. Dispatch one RemoveLinkFromBatchDomainJob per domain for remote DELETE by-url.
 *
 * Queue: remove_link_from_batch
 */
class RemoveLinkFromBatchJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_batch';

    public int $timeout = 300;

    public int $tries = 1;

    /** Release unique lock if the job is killed/stuck so re-delete works. */
    public int $uniqueFor = 700;

    public function __construct(
        public Batch $batch,
        public Link $link
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return 'Remove link from batch (batch '.$this->batch->id.', link '.$this->link->id.')';
    }

    public function uniqueId(): string
    {
        return 'remove-link-from-batch-'.$this->batch->id.'-'.$this->link->id;
    }

    public function handle(): void
    {
        $batch = $this->batch->fresh();
        $link = $this->link->fresh();
        if (! $batch || ! $link || $link->batch_id !== $batch->id) {
            return;
        }

        $batchId = $batch->id;
        $linkId = $link->id;
        $linkUrl = (string) $link->url;

        $chunks = BatchDomainChunk::where('batch_id', $batchId)->get();

        $domainsToUpdate = [];
        foreach ($chunks as $chunk) {
            $linksPayload = $chunk->links_payload ?? [];

            foreach ($linksPayload as $index => $linkData) {
                if (($linkData['url'] ?? '') === $linkUrl) {
                    if (! isset($domainsToUpdate[$chunk->domain_id])) {
                        $domainsToUpdate[$chunk->domain_id] = [
                            'chunks' => [],
                        ];
                    }

                    $domainsToUpdate[$chunk->domain_id]['chunks'][] = [
                        'chunk' => $chunk,
                        'index' => $index,
                    ];
                    break;
                }
            }
        }

        $processedToDecrement = 0;
        $successToDecrement = 0;
        $failedToDecrement = 0;

        foreach ($domainsToUpdate as $domainData) {
            foreach ($domainData['chunks'] as $chunkData) {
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

        $domainIds = array_keys($domainsToUpdate);
        foreach ($domainIds as $domainId) {
            RemoveLinkFromBatchDomainJob::dispatch($batchId, (int) $domainId, $linkUrl, $linkId);
        }

        Log::info('RemoveLinkFromBatchJob: local_done_dispatched_remotes', [
            'batch_id' => $batchId,
            'link_id' => $linkId,
            'url' => $linkUrl,
            'domain_count' => count($domainIds),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::error('RemoveLinkFromBatchJob failed', [
                'batch_id' => $this->batch->id ?? null,
                'link_id' => $this->link->id ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
