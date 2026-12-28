<?php

namespace App\Jobs;

use App\Models\WpBatchLinkDeleteRun;
use App\Models\WpBatchLinkDeleteRunSite;
use App\Models\WpSite;
use App\Services\WpApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Retry remote cleanup for failed/skipped sites on a bulk link-delete run.
 * Does not recreate dashboard links (already removed).
 */
class RetryWpBatchLinkDeleteSitesJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'remove_link_from_wp_batch';

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1900;

    public function __construct(public int $runId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function displayName(): string
    {
        return 'Retry WP batch link delete sites (run '.$this->runId.')';
    }

    public function uniqueId(): string
    {
        return 'retry-wp-batch-link-delete-run-'.$this->runId;
    }

    public function handle(WpApiService $api): void
    {
        $log = Log::channel('wp_link_delete');
        $run = WpBatchLinkDeleteRun::query()->with('sites')->find($this->runId);

        if (! $run) {
            $log->info('RetryWpBatchLinkDeleteSitesJob: skipped', [
                'run_id' => $this->runId,
                'reason' => 'run missing',
            ]);

            return;
        }

        $retriable = $run->sites->filter(fn (WpBatchLinkDeleteRunSite $site) => $site->isRetriable());

        $log->info('RetryWpBatchLinkDeleteSitesJob: retry_start', [
            'wp_batch_id' => $run->wp_batch_id,
            'run_id' => $run->id,
            'run_uuid' => $run->run_uuid,
            'retriable_sites' => $retriable->count(),
        ]);

        if ($retriable->isEmpty()) {
            $this->recountAndFinalize($run);
            $log->info('RetryWpBatchLinkDeleteSitesJob: retry_finish', [
                'wp_batch_id' => $run->wp_batch_id,
                'run_id' => $run->id,
                'retriable_sites' => 0,
                'note' => 'nothing to retry',
            ]);

            return;
        }

        $run->update([
            'status' => WpBatchLinkDeleteRun::STATUS_PROCESSING,
            'completed_at' => null,
        ]);

        foreach ($retriable as $siteRow) {
            $urls = array_values(array_filter(array_map('strval', $siteRow->urls ?? [])));
            $site = $siteRow->wp_site_id
                ? WpSite::query()->find($siteRow->wp_site_id)
                : null;

            if (! $site) {
                $siteRow->update([
                    'status' => WpBatchLinkDeleteRunSite::STATUS_FAIL,
                    'deleted_count' => 0,
                    'message' => 'site no longer exists',
                ]);
                $log->warning('RetryWpBatchLinkDeleteSitesJob: retry_site_fail', [
                    'run_id' => $run->id,
                    'wp_site_id' => $siteRow->wp_site_id,
                    'message' => 'site no longer exists',
                ]);

                continue;
            }

            try {
                $result = $api->deleteLinksByUrls($site, $urls);
                $message = (string) ($result['response']['message'] ?? 'OK');
                if (! empty($result['fallback'])) {
                    $message = 'fallback: '.$message;
                }

                $siteRow->update([
                    'api_url' => $site->api_url,
                    'status' => WpBatchLinkDeleteRunSite::STATUS_OK,
                    'urls_count' => count($urls),
                    'urls' => $urls,
                    'deleted_count' => (int) ($result['deleted_count'] ?? 0),
                    'message' => $message,
                ]);

                $log->info('RetryWpBatchLinkDeleteSitesJob: retry_site_ok', [
                    'run_id' => $run->id,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'urls_count' => count($urls),
                    'deleted_count' => (int) ($result['deleted_count'] ?? 0),
                ]);
            } catch (\Throwable $e) {
                $siteRow->update([
                    'api_url' => $site->api_url,
                    'status' => WpBatchLinkDeleteRunSite::STATUS_FAIL,
                    'urls_count' => count($urls),
                    'urls' => $urls,
                    'deleted_count' => 0,
                    'message' => $e->getMessage(),
                ]);

                $log->warning('RetryWpBatchLinkDeleteSitesJob: retry_site_fail', [
                    'run_id' => $run->id,
                    'wp_site_id' => $site->id,
                    'api_url' => $site->api_url,
                    'urls_count' => count($urls),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->recountAndFinalize($run->fresh('sites') ?? $run);

        $run = $run->fresh();
        $log->info('RetryWpBatchLinkDeleteSitesJob: retry_finish', [
            'wp_batch_id' => $run?->wp_batch_id,
            'run_id' => $run?->id,
            'sites_ok' => $run?->sites_ok,
            'sites_failed' => $run?->sites_failed,
            'completed' => $run ? max(0, (int) $run->sites_total - (int) $run->sites_failed) : 0,
        ]);
    }

    private function recountAndFinalize(WpBatchLinkDeleteRun $run): void
    {
        $sites = $run->sites()->get();
        $ok = $sites->where('status', WpBatchLinkDeleteRunSite::STATUS_OK)->count();
        $failed = $sites->whereIn('status', [
            WpBatchLinkDeleteRunSite::STATUS_FAIL,
            WpBatchLinkDeleteRunSite::STATUS_SKIPPED,
        ])->count();

        $run->update([
            'sites_total' => $sites->count(),
            'sites_ok' => $ok,
            'sites_failed' => $failed,
            'status' => WpBatchLinkDeleteRun::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        if ($e) {
            Log::channel('wp_link_delete')->error('RetryWpBatchLinkDeleteSitesJob: failed', [
                'run_id' => $this->runId,
                'message' => $e->getMessage(),
            ]);
        }

        $run = WpBatchLinkDeleteRun::query()->find($this->runId);
        if ($run) {
            $this->recountAndFinalize($run);
            $run->update(['status' => WpBatchLinkDeleteRun::STATUS_FAILED]);
        }
    }
}
