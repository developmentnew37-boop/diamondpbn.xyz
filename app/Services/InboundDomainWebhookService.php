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
     * @param  array{domain: string, domain_type: string, api_key: string, notes?: string|null}  $payload
     * @return array{created: bool, domain_type: string, id: int, domain: string, api_url: string, status: string, registered: bool, health_error: string|null}
     */
    public function register(InboundWebhook $webhook, array $payload): array
    {
        $domainType = (string) $payload['domain_type'];
        $normalized = WebhookApiUrlBuilder::normalizeName($domainType, (string) $payload['domain']);
        $apiUrl = WebhookApiUrlBuilder::build($domainType, $normalized);
        $apiKey = (string) $payload['api_key'];
        $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }

        $urlError = SafeApiUrl::validate($apiUrl);
        if ($urlError !== null) {
            throw ValidationException::withMessages(['domain' => $urlError]);
        }

        $userId = (int) $webhook->user_id;
        $created = false;
        $model = null;

        if ($domainType === WebhookApiUrlBuilder::TYPE_DOMAIN) {
            $existing = Domain::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first();
            $created = $existing === null;
            $model = Domain::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                [
                    'domain' => $normalized,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'notes' => $notes,
                    'status' => 'inactive',
                    'last_health_error' => null,
                ]
            );
        } elseif ($domainType === WebhookApiUrlBuilder::TYPE_CAMPAIGN_DOMAIN) {
            $existing = CampaignDomain::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first();
            $created = $existing === null;
            $model = CampaignDomain::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                [
                    'domain' => $normalized,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'notes' => $notes,
                    'status' => 'inactive',
                    'last_health_error' => null,
                ]
            );
        } else {
            $existing = WpSite::query()
                ->where('user_id', $userId)
                ->where('domain_normalized', $normalized)
                ->first();
            $created = $existing === null;
            $model = WpSite::query()->updateOrCreate(
                ['user_id' => $userId, 'domain_normalized' => $normalized],
                [
                    'domain' => $normalized,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'notes' => $notes,
                    'status' => 'inactive',
                    'last_health_error' => null,
                ]
            );
        }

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
            WebhookApiUrlBuilder::TYPE_DOMAIN => DomainHealthCheckJob::dispatch($model),
            WebhookApiUrlBuilder::TYPE_CAMPAIGN_DOMAIN => CampaignDomainHealthCheckJob::dispatch($model),
            WebhookApiUrlBuilder::TYPE_WP_SITE => WpSiteHealthCheckJob::dispatch($model),
            default => null,
        };
    }
}
