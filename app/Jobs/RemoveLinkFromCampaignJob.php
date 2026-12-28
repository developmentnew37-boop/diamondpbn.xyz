<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDomainChunk;
use App\Models\CampaignLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * When an admin deletes a link from a campaign:
 * 1. Remove the link from the campaign locally (chunk payloads, counts, link record).
 * 2. Dispatch one RemoveLinkFromCampaignDomainJob per domain for remote DELETE by-url.
 *
 * Queue: remove_link_from_campaign
 */
class RemoveLinkFromCampaignJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_campaign';

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 700;

    public function __construct(
        public Campaign $campaign,
        public CampaignLink $link
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return 'Remove link from campaign (campaign '.$this->campaign->id.', link '.$this->link->id.')';
    }

    public function uniqueId(): string
    {
        return 'remove-link-from-campaign-'.$this->campaign->id.'-'.$this->link->id;
    }

    public function handle(): void
    {
        $campaign = $this->campaign->fresh();
        $link = $this->link->fresh();

        if (! $campaign || ! $link || $link->campaign_id !== $campaign->id) {
            return;
        }

        $campaignId = $campaign->id;
        $linkId = $link->id;
        $linkUrl = (string) $link->url;

        $chunks = CampaignDomainChunk::where('campaign_id', $campaignId)->get();

        $domainsToUpdate = [];
        foreach ($chunks as $chunk) {
            $linksPayload = $chunk->links_payload ?? [];

            foreach ($linksPayload as $index => $linkData) {
                if (($linkData['url'] ?? '') === $linkUrl) {
                    if (! isset($domainsToUpdate[$chunk->campaign_domain_id])) {
                        $domainsToUpdate[$chunk->campaign_domain_id] = [
                            'chunks' => [],
                        ];
                    }

                    $domainsToUpdate[$chunk->campaign_domain_id]['chunks'][] = [
                        'chunk' => $chunk,
                        'index' => $index,
                    ];
                    break;
                }
            }
        }

        $totalProcessedToDecrement = 0;
        $totalSuccessToDecrement = 0;
        $totalFailedToDecrement = 0;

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
                    $totalProcessedToDecrement++;
                }
                if ($wasSuccess) {
                    $totalSuccessToDecrement++;
                } elseif ($wasFailed) {
                    $totalFailedToDecrement++;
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

        $campaign->decrement('total_links', 1);
        if ($totalProcessedToDecrement > 0) {
            $campaign->decrement('processed_count', $totalProcessedToDecrement);
        }
        if ($totalSuccessToDecrement > 0) {
            $campaign->decrement('success_count', $totalSuccessToDecrement);
        }
        if ($totalFailedToDecrement > 0) {
            $campaign->decrement('failed_count', $totalFailedToDecrement);
        }

        $campaign->recalculateCounters();
        $link->delete();

        $domainIds = array_keys($domainsToUpdate);
        foreach ($domainIds as $campaignDomainId) {
            RemoveLinkFromCampaignDomainJob::dispatch($campaignId, (int) $campaignDomainId, $linkUrl, $linkId);
        }

        Log::info('RemoveLinkFromCampaignJob: local_done_dispatched_remotes', [
            'campaign_id' => $campaignId,
            'link_id' => $linkId,
            'url' => $linkUrl,
            'domain_count' => count($domainIds),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::error('RemoveLinkFromCampaignJob failed', [
                'campaign_id' => $this->campaign->id ?? null,
                'link_id' => $this->link->id ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
