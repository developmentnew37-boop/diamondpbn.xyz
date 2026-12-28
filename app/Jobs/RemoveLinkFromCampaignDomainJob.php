<?php

namespace App\Jobs;

use App\Models\CampaignDomain;
use App\Services\PbnApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Remote-only: DELETE one URL from one campaign domain after local campaign link cleanup.
 * Queue: remove_link_from_campaign
 */
class RemoveLinkFromCampaignDomainJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_campaign';

    public int $timeout = 120;

    public int $tries = 1;

    public int $uniqueFor = 180;

    public function __construct(
        public int $campaignId,
        public int $campaignDomainId,
        public string $url,
        public ?int $linkId = null
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return "Remove link from campaign {$this->campaignId} on domain {$this->campaignDomainId}";
    }

    public function uniqueId(): string
    {
        return 'remove-link-from-campaign-domain-'.$this->campaignId.'-'.$this->campaignDomainId.'-'.md5($this->url);
    }

    public function handle(PbnApiService $api): void
    {
        if ($this->url === '') {
            return;
        }

        $domain = CampaignDomain::find($this->campaignDomainId);
        if (! $domain) {
            Log::warning('RemoveLinkFromCampaignDomainJob: domain missing', [
                'campaign_id' => $this->campaignId,
                'campaign_domain_id' => $this->campaignDomainId,
                'link_id' => $this->linkId,
                'url' => $this->url,
            ]);

            return;
        }

        try {
            $api->deleteLinkByUrlFromCampaignDomain($domain, $this->url);
        } catch (\Throwable $e) {
            Log::warning('RemoveLinkFromCampaignDomainJob: failed to delete link on domain', [
                'campaign_id' => $this->campaignId,
                'link_id' => $this->linkId,
                'domain_id' => $domain->id,
                'domain_api_url' => $domain->api_url,
                'url' => $this->url,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::error('RemoveLinkFromCampaignDomainJob failed', [
                'campaign_id' => $this->campaignId,
                'campaign_domain_id' => $this->campaignDomainId,
                'link_id' => $this->linkId,
                'url' => $this->url,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
