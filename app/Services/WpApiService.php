<?php

namespace App\Services;

use App\Models\WpBatchSiteChunk;
use App\Models\WpSite;
use App\Support\ApiUrlHelper;
use App\Support\PbnSettings;
use App\Support\SafeApiUrl;
use App\Support\UnicodeUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class WpApiService
{
    private function timeout(): int
    {
        return PbnSettings::getApiTimeoutSeconds();
    }

    private function http(int $timeoutSeconds = 0): PendingRequest
    {
        return Http::withoutVerifying()->timeout($timeoutSeconds > 0 ? $timeoutSeconds : $this->timeout());
    }

    private function assertSafeApiUrl(string $apiUrl): void
    {
        SafeApiUrl::assertSafe($apiUrl);
    }

    private function apiKeyFor(WpSite $site): string
    {
        return $site->api_key ?: (string) env('SITE_API_KEY', '');
    }

    /**
     * @template T
     *
     * @param  callable(string $apiBase): T  $callback
     * @return T
     */
    private function callWithApiUrlFallback(string $storedApiUrl, callable $callback): mixed
    {
        $candidates = ApiUrlHelper::candidateApiUrls($storedApiUrl);
        if ($candidates === []) {
            throw new \InvalidArgumentException('API URL is required.');
        }

        $last = null;
        foreach ($candidates as $index => $apiBase) {
            try {
                return $callback($apiBase);
            } catch (\Throwable $e) {
                $last = $e;
                $hasAlternate = $index < count($candidates) - 1;
                if ($hasAlternate && ApiUrlHelper::shouldTryNextUrlAfterFailure($e)) {
                    continue;
                }
                throw $e;
            }
        }

        throw $last ?? new \RuntimeException('API request failed.');
    }

    private function authHeaders(WpSite $site): array
    {
        $key = $this->apiKeyFor($site);
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept' => 'application/json',
        ];
        if ($key !== '') {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $headers;
    }

    public function postChunk(WpSite $site, WpBatchSiteChunk $chunk): array
    {
        $headers = $this->authHeaders($site);
        $payload = UnicodeUrl::normalizePayload(is_array($chunk->links_payload) ? $chunk->links_payload : []);
        $body = [
            'payload' => $payload,
            'batch_id' => $chunk->wp_batch_id,
            'chunk_id' => $chunk->chunk_index,
            'domain_id' => $chunk->wp_site_id,
        ];

        return $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($headers, $body) {
            $url = rtrim($apiBase, '/').'/hidden-links';
            $this->assertSafeApiUrl($apiBase);
            $response = $this->http()
                ->withHeaders($headers)
                ->withBody(UnicodeUrl::jsonBody($body), 'application/json; charset=utf-8')
                ->post($url);

            if ($response->failed()) {
                throw new \RuntimeException('API Error '.$response->status().': '.$response->body());
            }

            return $response->json();
        });
    }

    public function deleteLinkByUrl(WpSite $site, string $url): array
    {
        return $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($site, $url) {
            $endpoint = rtrim($apiBase, '/').'/hidden-links/by-url';
            $this->assertSafeApiUrl($apiBase);
            $response = $this->http()
                ->withHeaders($this->authHeaders($site))
                ->acceptJson()
                ->withOptions([
                    'allow_redirects' => ['max' => 5, 'strict' => true, 'protocols' => ['https', 'http']],
                ])
                ->withBody(UnicodeUrl::jsonBody(['url' => UnicodeUrl::normalize($url)]), 'application/json; charset=utf-8')
                ->delete($endpoint);

            if ($response->failed()) {
                throw new \RuntimeException('API Error '.$response->status().': '.$this->truncateResponseBody($response->body()));
            }

            return $response->json() ?? [];
        });
    }

    /**
     * Delete multiple URLs on a site in one request.
     * Body: { "urls": ["https://a.example/1", "https://b.example/2"] }
     * Falls back to single-url deletes when the plugin rejects the bulk payload.
     *
     * @param  array<int, string>  $urls
     * @return array{deleted_count: int, fallback: bool, response: array<string, mixed>}
     */
    public function deleteLinksByUrls(WpSite $site, array $urls): array
    {
        $normalized = [];
        foreach ($urls as $url) {
            $value = UnicodeUrl::normalize((string) $url);
            if ($value !== '') {
                $normalized[$value] = $value;
            }
        }
        $normalized = array_values($normalized);

        if ($normalized === []) {
            return [
                'deleted_count' => 0,
                'fallback' => false,
                'response' => ['status' => true, 'deleted_count' => 0, 'message' => 'No URLs to delete.'],
            ];
        }

        if (count($normalized) === 1) {
            $response = $this->deleteLinkByUrl($site, $normalized[0]);

            return [
                'deleted_count' => (int) ($response['deleted_count'] ?? 0),
                'fallback' => false,
                'response' => $response,
            ];
        }

        try {
            $response = $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($site, $normalized) {
                $endpoint = rtrim($apiBase, '/').'/hidden-links/by-url';
                $this->assertSafeApiUrl($apiBase);
                $httpResponse = $this->http()
                    ->withHeaders($this->authHeaders($site))
                    ->acceptJson()
                    ->withOptions([
                        'allow_redirects' => ['max' => 5, 'strict' => true, 'protocols' => ['https', 'http']],
                    ])
                    ->withBody(UnicodeUrl::jsonBody(['urls' => $normalized]), 'application/json; charset=utf-8')
                    ->delete($endpoint);

                if ($httpResponse->failed()) {
                    throw new \RuntimeException('API Error '.$httpResponse->status().': '.$this->truncateResponseBody($httpResponse->body()));
                }

                return $httpResponse->json() ?? [];
            });

            return [
                'deleted_count' => (int) ($response['deleted_count'] ?? 0),
                'fallback' => false,
                'response' => $response,
            ];
        } catch (\Throwable $e) {
            if (! $this->shouldFallbackBulkUrlDelete($e)) {
                throw $e;
            }

            $deleted = 0;
            $messages = [];
            foreach ($normalized as $url) {
                $single = $this->deleteLinkByUrl($site, $url);
                $deleted += (int) ($single['deleted_count'] ?? 0);
                if (! empty($single['message'])) {
                    $messages[] = (string) $single['message'];
                }
            }

            return [
                'deleted_count' => $deleted,
                'fallback' => true,
                'response' => [
                    'status' => true,
                    'deleted_count' => $deleted,
                    'message' => $messages !== [] ? implode(' | ', array_unique($messages)) : 'Deleted via single-url fallback.',
                ],
            ];
        }
    }

    private function shouldFallbackBulkUrlDelete(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'api error 400')
            || str_contains($message, 'api error 422')
            || str_contains($message, 'urls')
            || str_contains($message, 'url field')
            || str_contains($message, 'required')
            || str_contains($message, 'invalid')
            || str_contains($message, 'unsupported');
    }

    public function deleteLinksByBatchId(WpSite $site, int $batchId): array
    {
        return $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($site, $batchId) {
            $url = rtrim($apiBase, '/').'/hidden-links/by-batch-id';

            return $this->deleteJsonWithRetries($this->apiKeyFor($site), $url, ['batch_id' => $batchId]);
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function deleteJsonWithRetries(string $apiKey, string $url, array $body): array
    {
        $this->assertSafeApiUrl($url);

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $timeout = 60;
        $maxAttempts = 2;
        $retryableStatuses = [408, 429, 500, 502, 503, 504, 508, 522, 524];
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $this->http($timeout)
                    ->withHeaders($headers)
                    ->acceptJson()
                    ->asJson()
                    ->withOptions([
                        'allow_redirects' => [
                            'max' => 5,
                            'strict' => true,
                            'protocols' => ['https', 'http'],
                        ],
                    ])
                    ->connectTimeout(60)
                    ->delete($url, $body);

                if ($response->successful()) {
                    return $response->json() ?? [];
                }

                $message = 'API Error '.$response->status().': '.$this->truncateResponseBody($response->body());
                $lastException = new \RuntimeException($message);

                if (in_array($response->status(), $retryableStatuses, true) && $attempt < $maxAttempts) {
                    sleep(5);
                    continue;
                }

                throw $lastException;
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $lastException = $e;
                if ($attempt < $maxAttempts) {
                    sleep(5);
                    continue;
                }
                throw $e;
            }
        }

        throw $lastException ?? new \RuntimeException('Delete request failed after retries.');
    }

    private function truncateResponseBody(?string $body, int $maxLength = 300): string
    {
        $body = trim((string) $body);
        if ($body === '') {
            return '';
        }

        return strlen($body) <= $maxLength ? $body : substr($body, 0, $maxLength).'…';
    }

    /**
     * @return array{ok: bool, error: string|null, block_inspect: bool|null, block_inspect_field: bool, show_hidden_links: bool|null, bots_only: bool|null, bots_only_field: bool, http_status: int|null}
     */
    public function fetchStatus(WpSite $site): array
    {
        return $this->fetchStatusFromUrl($site->api_url, $this->apiKeyFor($site));
    }

    /**
     * @return array{ok: bool, error: string|null}
     */
    public function ping(WpSite $site): array
    {
        $result = $this->fetchStatus($site);

        return [
            'ok' => $result['ok'],
            'error' => $result['error'],
        ];
    }

    /**
     * Health check that also tells the site it was registered (webhook flow).
     *
     * @return array{ok: bool, error: string|null}
     */
    public function pingRegistered(string $apiUrl, string $apiKey): array
    {
        $result = $this->fetchStatusFromUrl($apiUrl, $apiKey, ['registered' => '1']);

        return [
            'ok' => $result['ok'],
            'error' => $result['error'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toggleInspect(WpSite $site, bool $blockInspect): array
    {
        return $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($site, $blockInspect) {
            $url = rtrim($apiBase, '/').'/hidden-links/toggle-inspect';
            $this->assertSafeApiUrl($apiBase);
            $response = $this->http()
                ->withHeaders($this->authHeaders($site))
                ->post($url, ['block_inspect' => $blockInspect]);

            if ($response->failed()) {
                throw new \RuntimeException('API Error '.$response->status().': '.$this->truncateResponseBody($response->body()));
            }

            return $response->json() ?? [];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function setBotsOnly(WpSite $site, bool $botsOnly): array
    {
        return $this->callWithApiUrlFallback($site->api_url, function (string $apiBase) use ($site, $botsOnly) {
            $url = rtrim($apiBase, '/').'/settings/bots-only';
            $this->assertSafeApiUrl($apiBase);
            $response = $this->http()
                ->withHeaders($this->authHeaders($site))
                ->post($url, ['bots_only' => $botsOnly]);

            if ($response->failed()) {
                throw new \RuntimeException('API Error '.$response->status().': '.$this->truncateResponseBody($response->body()));
            }

            $json = $response->json() ?? [];
            if (array_key_exists('status', $json) && $json['status'] === false) {
                throw new \RuntimeException((string) ($json['message'] ?? 'Bots-only update failed.'));
            }

            return is_array($json) ? $json : [];
        });
    }

    /**
     * @param  array<string, string>  $query
     * @return array{ok: bool, error: string|null, block_inspect: bool|null, block_inspect_field: bool, show_hidden_links: bool|null, bots_only: bool|null, bots_only_field: bool, http_status: int|null}
     */
    private function fetchStatusFromUrl(string $apiUrl, string $apiKey, array $query = []): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $candidates = ApiUrlHelper::candidateApiUrls($apiUrl);

        foreach ($candidates as $index => $apiBase) {
            $this->assertSafeApiUrl($apiBase);
            $base = rtrim($apiBase, '/');
            $url = str_ends_with($base, '/status') ? $base : $base.'/status';
            if ($query !== []) {
                $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
            }

            try {
                $response = $this->http()->withHeaders($headers)->get($url);

                if ($response->successful()) {
                    $decoded = $response->json();
                    $blockInspect = null;
                    $blockInspectField = false;
                    $showHiddenLinks = null;
                    $botsOnly = null;
                    $botsOnlyField = false;
                    if (is_array($decoded)) {
                        if (array_key_exists('block_inspect', $decoded)) {
                            $blockInspectField = true;
                            $blockInspect = (bool) $decoded['block_inspect'];
                        }
                        if (array_key_exists('show_hidden_links', $decoded)) {
                            $showHiddenLinks = (bool) $decoded['show_hidden_links'];
                        }
                        if (array_key_exists('bots_only', $decoded)) {
                            $botsOnlyField = true;
                            $botsOnly = (bool) $decoded['bots_only'];
                        }
                    }

                    return [
                        'ok' => true,
                        'error' => null,
                        'block_inspect' => $blockInspect,
                        'block_inspect_field' => $blockInspectField,
                        'show_hidden_links' => $showHiddenLinks,
                        'bots_only' => $botsOnly,
                        'bots_only_field' => $botsOnlyField,
                        'http_status' => $response->status(),
                    ];
                }

                $status = $response->status();
                $body = $response->body();
                $error = "HTTP {$status}";
                $decoded = @json_decode($body, true);
                if (is_array($decoded) && ! empty($decoded['message'])) {
                    $error = $decoded['message'];
                } elseif (trim($body) !== '') {
                    $preview = strlen($body) > 200 ? substr($body, 0, 200).'…' : $body;
                    $error .= ' — '.$preview;
                }
                if ($status === 401 && $apiKey === '') {
                    $error = 'Invalid or missing API key. Set the site API key in Edit.';
                }

                return $this->failedStatusResult($error, $status);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $error = 'Connection failed: '.$e->getMessage();
                if ($index < count($candidates) - 1 && ApiUrlHelper::shouldTryNextUrlAfterFailure($e)) {
                    continue;
                }

                return $this->failedStatusResult($error, null);
            } catch (\Exception $e) {
                $error = $e->getMessage();
                if ($index < count($candidates) - 1 && ApiUrlHelper::shouldTryNextUrlAfterFailure($e)) {
                    continue;
                }

                return $this->failedStatusResult($error, null);
            }
        }

        return $this->failedStatusResult('Health check failed for all API URL variants.', null);
    }

    /**
     * @return array{ok: bool, error: string|null, block_inspect: bool|null, block_inspect_field: bool, show_hidden_links: bool|null, bots_only: bool|null, bots_only_field: bool, http_status: int|null}
     */
    private function failedStatusResult(string $error, ?int $httpStatus): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'block_inspect' => null,
            'block_inspect_field' => false,
            'show_hidden_links' => null,
            'bots_only' => null,
            'bots_only_field' => false,
            'http_status' => $httpStatus,
        ];
    }
}
