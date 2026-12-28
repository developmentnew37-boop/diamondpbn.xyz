<?php

namespace App\Jobs;

use App\Models\WpSite;
use App\Services\WpApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ToggleWpBotsOnlyJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'wp_bots_only';

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 90;

    public function __construct(public WpSite $site)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'wp-bots-only-'.$this->site->id;
    }

    public function handle(WpApiService $api): void
    {
        for ($pass = 0; $pass < 10; $pass++) {
            $site = $this->site->fresh();
            if (! $site || $site->bots_only_desired === null) {
                return;
            }

            $desired = (bool) $site->bots_only_desired;

            try {
                $response = $api->setBotsOnly($site, $desired);
                $botsOnly = array_key_exists('bots_only', $response)
                    ? (bool) $response['bots_only']
                    : $desired;

                $site->refresh();
                $latestDesired = $site->bots_only_desired;
                $updates = [
                    'bots_only' => $botsOnly,
                    'bots_only_synced_at' => now(),
                    'bots_only_supported' => true,
                    'bots_only_last_error' => null,
                ];

                if ($latestDesired === null || (bool) $latestDesired === $desired) {
                    $updates['bots_only_desired'] = null;
                    $site->update($updates);

                    Log::info('WP bots-only setting updated', [
                        'wp_site_id' => $site->id,
                        'domain' => $site->domain,
                        'bots_only' => $botsOnly,
                    ]);

                    return;
                }

                $site->update($updates);
            } catch (\Throwable $e) {
                if ($this->isMissingRouteError($e)) {
                    $site->update([
                        'bots_only_supported' => false,
                        'bots_only_desired' => null,
                        'bots_only_last_error' => $e->getMessage(),
                    ]);

                    Log::warning('WP bots-only endpoint not found', [
                        'wp_site_id' => $site->id,
                        'domain' => $site->domain,
                        'api_url' => $site->api_url,
                        'error' => $e->getMessage(),
                    ]);

                    return;
                }

                $site->update(['bots_only_last_error' => $e->getMessage()]);

                Log::error('Failed to update WP bots-only setting', [
                    'wp_site_id' => $site->id,
                    'domain' => $site->domain,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }
    }

    private function isMissingRouteError(\Throwable $e): bool
    {
        $message = $e->getMessage();
        if (! str_contains($message, '404')) {
            return false;
        }

        return str_contains($message, 'rest_no_route')
            || str_contains($message, 'No route was found');
    }
}
