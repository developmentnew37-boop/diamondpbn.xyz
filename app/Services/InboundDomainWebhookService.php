<?php

namespace App\Services;

use App\Jobs\CampaignDomainHealthCheckJob;
use App\Jobs\DomainHealthCheckJob;
use App\Jobs\WpSiteHealthCheckJob;
use App\Models\CampaignDomain;
use App\Models\Domain;
use App\Models\InboundWebhook;
use App\Models\WpSite;
use App\Support\SafeApiUrl;
use App\Support\WebhookApiUrlBuilder;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class InboundDomainWebhookService
{
    public function __construct(
        private PbnApiService $pbnApi,
        private WpApiService $wpApi,
    ) {}

    /**
     * @param  array{domain: string, domain_type: mixed, api_key: string, notes?: string|null}  $payload
     * @return array{created: bool, domain_type: string, id: int, domain: string, api_url: string, status: string, registered: bool, health_error: string|null}
     */
    public function register(InboundWebhook $webhook, array $payload): array
    {
        try {
            $domainType = WebhookApiUrlBuilder::normalizeType($payload['domain_type'] ?? '');
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'domain_type' => 'domain_type must be 1 (Domains), 2 (Target Domains), or 3 (WP Sites).',
            ]);
        }

        $normalized = WebhookApiUrlBuilder::normalizeName($domainType, (string) $payload['domain']);
        $apiUrl = WebhookApiUrlBuilder::build($domainType, $normalized);
        $apiKey = (string) $payload['api_key'];
        $notesProvided = array_key_exists('notes', $payload);
        $notes = null;
        if ($notesProvided) {
            $notes = trim((string) ($payload['notes'] ?? ''));
            if ($notes === '') {
                $notes = null;
            }
        }

        $urlError = SafeApiUrl::validate($apiUrl);
        if ($urlError !== null) {
            throw ValidationException::withMessages(['domain' => $urlError]);
        }

        $userId = (int) $webhook->user_id;

        $existing = match ($domainType) {
            WebhookApiUrlBuilder::TYPE_DOMAINS => Domain::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first(),
            WebhookApiUrlBuilder::TYPE_TARGET_DOMAINS => CampaignDomain::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first(),
            default => WpSite::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first(),
        };

        $created = $existing === null;
        $attributes = [
            'domain' => $normalized,
            'api_url' => $apiUrl,
            'api_key' => $apiKey,
            'status' => 'inactive',
            'last_health_error' => null,
        ];
        if ($notesProvided || $created) {
            $attributes['notes'] = $notes;
        }

        $model = match ($domainType) {
            WebhookApiUrlBuilder::TYPE_DOMAINS => Domain::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                $attributes
            ),
            WebhookApiUrlBuilder::TYPE_TARGET_DOMAINS => CampaignDomain::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                $attributes
            ),
            default => WpSite::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                $attributes
            ),
        };

        $ping = $domainType === WebhookApiUrlBuilder::TYPE_WP_SITE
            ? $this->wpApi->pingRegistered($apiUrl, $apiKey)
            : $this->pbnApi->pingRegistered($apiUrl, $apiKey);

        $registered = (bool) ($ping['ok'] ?? false);
        if ($registered) {
            $model->update([
                'status' => 'active',
                'last_checked_at' => now(),
                'last_health_error' => null,
            ]);
        } else {
            $error = $ping['error'] ?? 'Health check failed';
            $model->update([
                'status' => 'inactive',
                'last_checked_at' => now(),
                'last_health_error' => $error,
            ]);
            $this->dispatchRetryHealthCheck($domainType, $model);
            Log::warning('Inbound webhook: status?registered=1 failed', [
                'domain_type' => $domainType,
                'domain' => $normalized,
                'error' => $error,
            ]);
        }

        $webhook->forceFill(['last_used_at' => now()])->save();

        return [
            'created' => $created,
            'domain_type' => $domainType,
            'id' => (int) $model->id,
            'domain' => $normalized,
            'api_url' => $apiUrl,
            'status' => (string) $model->status,
            'registered' => $registered,
            'health_error' => $registered ? null : ($ping['error'] ?? 'Health check failed'),
        ];
    }

    private function dispatchRetryHealthCheck(string $domainType, Domain|CampaignDomain|WpSite $model): void
    {
        match ($domainType) {
            WebhookApiUrlBuilder::TYPE_DOMAINS => DomainHealthCheckJob::dispatch($model),
            WebhookApiUrlBuilder::TYPE_TARGET_DOMAINS => CampaignDomainHealthCheckJob::dispatch($model),
            WebhookApiUrlBuilder::TYPE_WP_SITE => WpSiteHealthCheckJob::dispatch($model),
            default => null,
        };
    }
}
