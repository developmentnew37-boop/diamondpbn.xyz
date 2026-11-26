<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InboundWebhook;
use App\Services\InboundDomainWebhookService;
use App\Support\WebhookApiUrlBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InboundDomainWebhookController extends Controller
{
    public function store(Request $request, InboundDomainWebhookService $service): JsonResponse
    {
        $secret = $this->extractSecret($request);
        $webhook = InboundWebhook::findActiveBySecret($secret);
        if (! $webhook) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or inactive webhook secret.',
            ], 401);
        }

        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:255'],
            'domain_type' => ['required', 'string', Rule::in(WebhookApiUrlBuilder::allowedTypes())],
            'api_key' => ['required', 'string', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $result = $service->register($webhook, $validated);

        return response()->json([
            'status' => true,
            'message' => $result['created'] ? 'Domain registered.' : 'Domain updated.',
            'data' => $result,
        ], $result['created'] ? 201 : 200);
    }

    private function extractSecret(Request $request): string
    {
        $header = trim((string) $request->header('X-Webhook-Secret', ''));
        if ($header !== '') {
            return $header;
        }

        $auth = trim((string) $request->header('Authorization', ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $matches) === 1) {
            return trim($matches[1]);
        }

        return '';
    }
}
