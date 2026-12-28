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

class SyncWpBotsOnlyJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'wp_bots_only';

    public int $tries = 2;

    public int $timeout = 60;

    public int $uniqueFor = 90;

    public function __construct(public WpSite $site)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'sync-wp-bots-only-'.$this->site->id;
    }

    public function handle(WpApiService $api): void
    {
        $site = $this->site->fresh();
        if (! $site) {
            return;
        }

        $result = $api->fetchStatus($site);
        if (! ($result['ok'] ?? false)) {
            $site->update([
                'bots_only_last_error' => $result['error'] ?? 'Status check failed',
            ]);

            return;
        }

        if (empty($result['bots_only_field'])) {
            return;
        }

        $botsOnly = (bool) ($result['bots_only'] ?? false);
        $updates = [
            'bots_only' => $botsOnly,
            'bots_only_synced_at' => now(),
            'bots_only_supported' => true,
            'bots_only_last_error' => null,
        ];

        if ($site->bots_only_desired !== null && (bool) $site->bots_only_desired === $botsOnly) {
            $updates['bots_only_desired'] = null;
        }

        $site->update($updates);

        Log::info('WP bots-only status synced', [
            'wp_site_id' => $site->id,
            'domain' => $site->domain,
            'bots_only' => $botsOnly,
        ]);
    }
}
