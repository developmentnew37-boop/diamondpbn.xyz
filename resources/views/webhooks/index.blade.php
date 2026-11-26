@extends('layouts.dashboard')
@section('title', 'Webhooks')
@section('page-title', 'Webhooks')

@section('content')
@php
    $hasNewSecret = (bool) session('new_webhook_secret');
@endphp
<div
    class="page-enter"
    x-data="{
        copiedKey: '',
        bannerOpen: {{ $hasNewSecret ? 'true' : 'false' }},
        newSecretVisible: false,
        async copy(key, text) {
            try {
                await navigator.clipboard.writeText(text);
                this.copiedKey = key;
                setTimeout(() => { if (this.copiedKey === key) this.copiedKey = ''; }, 1600);
            } catch (e) {}
        }
    }"
    @if($hasNewSecret)
        x-init="$nextTick(() => { const el = document.getElementById('new-secret-banner'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' }); })"
    @endif
>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h2 class="text-2xl font-bold text-slate-800">Inbound Webhooks</h2>
            <p class="text-slate-500 mt-1">Create a Webhook Secret for plugins. On install they POST domain data here; the dashboard replies with <code class="text-xs bg-slate-100 px-1 rounded">GET /status?registered=1</code>.</p>
        </div>
        <a href="#create-webhook-form" class="inline-flex items-center justify-center px-4 py-2 bg-orange-500 text-white rounded-lg text-sm font-medium hover:bg-orange-600 transition-colors">
            New secret
        </a>
    </div>

    @if(session('success'))
        <div class="mb-4 p-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800" role="status">{{ session('success') }}</div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
        <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 shadow-sm p-6">
            <h3 class="font-semibold text-slate-800 mb-2">Webhook URL</h3>
            <div class="flex flex-col sm:flex-row gap-2">
                <input type="text" readonly value="{{ $endpointUrl }}" class="flex-1 rounded-lg border-slate-300 bg-slate-50 text-sm font-mono focus:border-orange-500 focus:ring-orange-500">
                <button
                    type="button"
                    @click="copy('url', @js($endpointUrl))"
                    class="px-3 py-2 rounded-lg text-sm font-medium transition-colors"
                    :class="copiedKey === 'url' ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                >
                    <span x-text="copiedKey === 'url' ? 'Copied' : 'Copy URL'"></span>
                </button>
            </div>
            <p class="text-xs text-slate-500 mt-2">Secrets auto-rotate every <strong>{{ (int) $rotationHours }}</strong> hour(s). Change this in <a href="{{ route('settings.index') }}" class="text-orange-600 hover:underline">Settings</a>.</p>
            <details class="mt-3 group">
                <summary class="cursor-pointer text-sm font-medium text-slate-700 hover:text-orange-600 list-none flex items-center gap-1">
                    <svg class="w-4 h-4 text-slate-400 group-open:rotate-90 transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    How plugins call this
                </summary>
                <div class="mt-2 text-xs text-slate-600 space-y-1 pl-5">
                    <p>Header: <code class="bg-slate-100 px-1 rounded">X-Webhook-Secret</code></p>
                    <p>JSON body: <code class="bg-slate-100 px-1 rounded">domain</code>, <code class="bg-slate-100 px-1 rounded">domain_type</code> (<code>domain</code> / <code>campaign_domain</code> / <code>wp_site</code>), <code class="bg-slate-100 px-1 rounded">api_key</code></p>
                    <p>Dashboard then calls the site: <code class="bg-slate-100 px-1 rounded">GET /status?registered=1</code></p>
                </div>
            </details>
        </div>
        <div id="create-webhook-form" class="bg-white rounded-xl border border-slate-200 shadow-sm p-6">
            <h3 class="font-semibold text-slate-800 mb-3">Create Webhook Secret</h3>
            <form method="POST" action="{{ route('webhooks.store') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1">Name</label>
                    <input type="text" name="name" value="{{ old('name') }}" required placeholder="e.g. WP plugin clients" class="w-full rounded-lg border-slate-300 shadow-sm focus:border-orange-500 focus:ring-orange-500 text-sm">
                    @error('name')<p class="text-red-600 text-sm mt-1">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="w-full px-4 py-2 bg-orange-500 text-white rounded-lg text-sm font-medium hover:bg-orange-600 transition-colors">Create secret</button>
            </form>
        </div>
    </div>

    @if($hasNewSecret)
        <div
            id="new-secret-banner"
            x-show="bannerOpen"
            x-transition
            class="mb-6 p-5 rounded-xl bg-amber-50 border-2 border-amber-300 shadow-sm ring-2 ring-amber-200/60"
        >
            <div class="flex items-start justify-between gap-3 mb-3">
                <div>
                    <p class="font-semibold text-amber-950">New Webhook Secret</p>
                    <p class="text-xs text-amber-800 mt-1">1. Copy URL &nbsp;·&nbsp; 2. Copy secret &nbsp;·&nbsp; 3. Paste both in the plugin</p>
                </div>
                <button type="button" @click="bannerOpen = false" class="text-amber-700 hover:text-amber-900 text-sm font-medium shrink-0">Dismiss</button>
            </div>
            <div class="flex flex-col sm:flex-row gap-2">
                <div class="relative flex-1">
                    <input
                        readonly
                        :type="newSecretVisible ? 'text' : 'password'"
                        value="{{ session('new_webhook_secret') }}"
                        class="w-full rounded-lg border-amber-300 bg-white text-sm font-mono pr-10 focus:border-orange-500 focus:ring-orange-500"
                    >
                    <button
                        type="button"
                        @click="newSecretVisible = !newSecretVisible"
                        class="absolute right-2 top-1/2 -translate-y-1/2 p-1.5 rounded text-amber-700 hover:bg-amber-100"
                        :title="newSecretVisible ? 'Hide' : 'Show'"
                    >
                        <svg x-show="!newSecretVisible" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        <svg x-show="newSecretVisible" x-cloak class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                    </button>
                </div>
                <button
                    type="button"
                    @click="copy('new', @js(session('new_webhook_secret')))"
                    class="px-4 py-2 rounded-lg text-sm font-medium transition-colors"
                    :class="copiedKey === 'new' ? 'bg-emerald-600 text-white' : 'bg-amber-600 text-white hover:bg-amber-700'"
                >
                    <span x-text="copiedKey === 'new' ? 'Copied' : 'Copy secret'"></span>
                </button>
            </div>
        </div>
    @endif

    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
            <h3 class="font-semibold text-slate-800">Your secrets</h3>
            <span class="text-xs text-slate-500">{{ $webhooks->count() }} total</span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase">Name</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase">Secret</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase">Status</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase">Rotation</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase">Last used</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-slate-500 uppercase">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    @forelse($webhooks as $webhook)
                        @php
                            $secretValue = $webhook->plainSecret();
                            $nextRotate = $webhook->nextRotationAt($rotationHours);
                            $rotatedAt = $webhook->secret_rotated_at;
                            $progress = 0;
                            if ($rotatedAt && $nextRotate && $rotationHours > 0) {
                                $elapsed = max(0, $rotatedAt->diffInSeconds(now()));
                                $total = max(1, $rotatedAt->diffInSeconds($nextRotate));
                                $progress = (int) min(100, max(0, round(($elapsed / $total) * 100)));
                            }
                            $copyKey = 'row-'.$webhook->id;
                        @endphp
                        <tr
                            class="hover:bg-slate-50/80 transition-colors"
                            x-data="{ revealed: false }"
                        >
                            <td class="px-4 py-4 text-sm font-medium text-slate-800">{{ $webhook->name }}</td>
                            <td class="px-4 py-4 text-sm">
                                <div class="flex flex-col gap-2 max-w-sm">
                                    <code class="text-xs text-slate-700 font-mono break-all" x-text="revealed ? @js($secretValue) : @js($webhook->token_prefix.'…••••')"></code>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <button type="button" @click="revealed = !revealed" class="inline-flex items-center gap-1 px-2 py-1 rounded-md text-xs font-medium bg-slate-100 text-slate-700 hover:bg-slate-200 transition-colors">
                                            <span x-text="revealed ? 'Hide' : 'Reveal'"></span>
                                        </button>
                                        <button
                                            type="button"
                                            @click="copy(@js($copyKey), @js($secretValue))"
                                            class="inline-flex items-center gap-1 px-2 py-1 rounded-md text-xs font-medium transition-colors"
                                            :class="copiedKey === @js($copyKey) ? 'bg-emerald-600 text-white' : 'bg-orange-50 text-orange-700 hover:bg-orange-100'"
                                        >
                                            <span x-text="copiedKey === @js($copyKey) ? 'Copied' : 'Copy'"></span>
                                        </button>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-4 whitespace-nowrap">
                                <span class="px-2.5 py-0.5 text-xs font-medium rounded-full {{ $webhook->is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600' }}">
                                    {{ $webhook->is_active ? 'Active' : 'Disabled' }}
                                </span>
                            </td>
                            <td class="px-4 py-4 text-sm text-slate-600 min-w-[9rem]">
                                <p class="text-xs text-slate-500">Rotated {{ optional($rotatedAt)->diffForHumans() ?? '—' }}</p>
                                <p class="text-xs text-slate-700 mt-0.5">Next {{ $nextRotate?->diffForHumans() ?? '—' }}</p>
                                <div class="mt-2 h-1.5 w-28 rounded-full bg-slate-100 overflow-hidden" title="{{ $progress }}% of rotation window">
                                    <div class="h-full rounded-full bg-orange-500 transition-all" style="width: {{ $progress }}%"></div>
                                </div>
                            </td>
                            <td class="px-4 py-4 text-sm text-slate-600 whitespace-nowrap">{{ optional($webhook->last_used_at)->diffForHumans() ?? 'Never' }}</td>
                            <td class="px-4 py-4 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <form method="POST" action="{{ route('webhooks.rotate', $webhook) }}" onsubmit="return confirm('Rotate this secret now? Plugins must get the new value.');">
                                        @csrf
                                        <button type="submit" title="Rotate" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium border border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100 transition-colors">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                            Rotate
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('webhooks.toggle', $webhook) }}">
                                        @csrf
                                        <button type="submit" title="{{ $webhook->is_active ? 'Disable' : 'Enable' }}" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 transition-colors">
                                            {{ $webhook->is_active ? 'Disable' : 'Enable' }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('webhooks.destroy', $webhook) }}" onsubmit="return confirm('Delete this webhook?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" title="Delete" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium border border-red-200 bg-red-50 text-red-700 hover:bg-red-100 transition-colors">
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-14 text-center">
                                <p class="text-slate-700 font-medium">No webhook secrets yet</p>
                                <p class="text-sm text-slate-500 mt-1">Create one above, then give the URL and secret to your plugin.</p>
                                <a href="#create-webhook-form" class="inline-flex mt-4 px-4 py-2 bg-orange-500 text-white rounded-lg text-sm font-medium hover:bg-orange-600 transition-colors">Create your first secret</a>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
