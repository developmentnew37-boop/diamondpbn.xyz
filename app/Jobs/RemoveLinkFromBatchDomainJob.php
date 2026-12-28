<?php

namespace App\Jobs;

use App\Models\Domain;
use App\Services\PbnApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Remote-only: DELETE one URL from one PBN domain after local batch link cleanup.
 * Queue: remove_link_from_batch
 */
class RemoveLinkFromBatchDomainJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_batch';

    public int $timeout = 120;

    public int $tries = 1;

    public int $uniqueFor = 180;

    public function __construct(
        public int $batchId,
        public int $domainId,
        public string $url,
        public ?int $linkId = null
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return "Remove link from batch {$this->batchId} on domain {$this->domainId}";
    }

    public function uniqueId(): string
    {
        return 'remove-link-from-batch-domain-'.$this->batchId.'-'.$this->domainId.'-'.md5($this->url);
    }

    public function handle(PbnApiService $api): void
    {
        if ($this->url === '') {
            return;
        }

        $domain = Domain::find($this->domainId);
        if (! $domain) {
            Log::warning('RemoveLinkFromBatchDomainJob: domain missing', [
                'batch_id' => $this->batchId,
                'domain_id' => $this->domainId,
                'link_id' => $this->linkId,
                'url' => $this->url,
            ]);

            return;
        }

        try {
            $api->deleteLinkByUrl($domain, $this->url);
        } catch (\Throwable $e) {
            Log::warning('RemoveLinkFromBatchDomainJob: failed to delete link on domain', [
                'batch_id' => $this->batchId,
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
            Log::error('RemoveLinkFromBatchDomainJob failed', [
                'batch_id' => $this->batchId,
                'domain_id' => $this->domainId,
                'link_id' => $this->linkId,
                'url' => $this->url,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
