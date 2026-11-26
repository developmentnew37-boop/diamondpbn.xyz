<?php

namespace App\Jobs;

use App\Models\InboundWebhook;
use App\Support\PbnSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RotateInboundWebhookSecretsJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $hours = PbnSettings::getWebhookSecretRotationHours();
        if ($hours <= 0) {
            return;
        }

        $rotated = 0;
        InboundWebhook::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->each(function (InboundWebhook $webhook) use ($hours, &$rotated) {
                if (! $webhook->needsRotation($hours)) {
                    return;
                }
                $webhook->rotateSecret();
                $rotated++;
            });

        if ($rotated > 0) {
            Log::info('Rotated inbound webhook secrets', [
                'count' => $rotated,
                'rotation_hours' => $hours,
            ]);
        }
    }
}
