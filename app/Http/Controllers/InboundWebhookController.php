<?php

namespace App\Http\Controllers;

use App\Models\InboundWebhook;
use App\Support\PbnSettings;
use App\Support\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InboundWebhookController extends Controller
{
    public function index(): View
    {
        $webhooks = InboundWebhook::query()
            ->where('user_id', Workspace::ownerId())
            ->latest()
            ->get();

        $rotationHours = PbnSettings::getWebhookSecretRotationHours();
        $endpointUrl = url('/api/webhooks/domains');

        return view('webhooks.index', compact('webhooks', 'rotationHours', 'endpointUrl'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        [$webhook, $plain] = InboundWebhook::createWithSecret(
            Workspace::ownerId(),
            $validated['name']
        );

        return redirect()
            ->route('webhooks.index')
            ->with('success', 'Webhook secret created. Copy it now — it stays available on this page until it rotates.')
            ->with('new_webhook_id', $webhook->id)
            ->with('new_webhook_secret', $plain);
    }

    public function toggle(InboundWebhook $webhook): RedirectResponse
    {
        $this->assertOwned($webhook);
        $webhook->update(['is_active' => ! $webhook->is_active]);

        return back()->with('success', $webhook->is_active ? 'Webhook enabled.' : 'Webhook disabled.');
    }

    public function rotate(InboundWebhook $webhook): RedirectResponse
    {
        $this->assertOwned($webhook);
        $plain = $webhook->rotateSecret();

        return redirect()
            ->route('webhooks.index')
            ->with('success', 'Webhook secret rotated. Update plugins that used the old secret.')
            ->with('new_webhook_id', $webhook->id)
            ->with('new_webhook_secret', $plain);
    }

    public function destroy(InboundWebhook $webhook): RedirectResponse
    {
        $this->assertOwned($webhook);
        $webhook->delete();

        return back()->with('success', 'Webhook deleted.');
    }

    private function assertOwned(InboundWebhook $webhook): void
    {
        if ((int) $webhook->user_id !== Workspace::ownerId()) {
            abort(403);
        }
    }
}
