@extends('layouts.dashboard')
@section('title', 'Bot Settings')
@section('page-title', 'Bot Settings')

@section('content')
@php
    $botsFilter = $botsFilter ?? 'all';
    $filterCounts = $filterCounts ?? ['all' => 0, 'on' => 0, 'off' => 0, 'unknown' => 0, 'unsupported' => 0];
    $listQuery = $listQuery ?? [];
    $preserveFields = function () use ($search, $botsFilter) {
        $html = '';
        if (($search ?? '') !== '') {
            $html .= '<input type="hidden" name="search" value="'.e($search).'">';
        }
        if ($botsFilter !== 'all') {
            $html .= '<input type="hidden" name="bots" value="'.e($botsFilter).'">';
        }

        return $html;
    };
@endphp
<div class="page-enter">
    <div class="mb-6">
        <h2 class="text-2xl font-bold text-slate-800">Bots-only</h2>
        <p class="text-slate-500 mt-1 text-sm">Turn the WordPress plugin <code class="text-xs">bots_only</code> setting ON or OFF. Jobs run on the <code class="text-xs">wp_bots_only</code> queue.</p>
    </div>

    <div class="mb-6 rounded-xl border border-sky-200 bg-sky-50 px-5 py-4 text-sm text-slate-700">
        <p class="font-semibold text-slate-800 mb-2">How site status works</p>
        <ul class="list-disc pl-5 space-y-1">
            <li><span class="font-medium">ON</span> — Bots-only is enabled on the site (last successful update).</li>
            <li><span class="font-medium">OFF</span> — Bots-only is disabled on the site (last successful update).</li>
            <li><span class="font-medium">Unknown</span> — We have not successfully read or set this setting yet. The site can still be turned ON or OFF.</li>
            <li><span class="font-medium">Unsupported</span> — The last try failed because the plugin did not accept this setting (often an older plugin). You can retry after updating the plugin.</li>
            <li><span class="font-medium">Pending</span> — Your ON/OFF request is queued and will apply when the worker runs.</li>
        </ul>
        <p class="mt-3 text-slate-600">Jobs run in the background. Refresh after a few seconds. The <code class="text-xs">wp_bots_only</code> queue worker must be running. If <code class="text-xs">GET /status</code> does not include <code class="text-xs">bots_only</code>, this page keeps the last successful toggle.</p>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 mb-6">
        @php
            $statCards = [
                ['key' => 'all', 'label' => 'Total sites', 'value' => $stats['total'] ?? 0, 'border' => 'border-slate-200', 'text' => 'text-slate-800'],
                ['key' => 'on', 'label' => 'Bots-only ON', 'value' => $filterCounts['on'] ?? 0, 'border' => 'border-emerald-200', 'text' => 'text-emerald-600'],
                ['key' => 'off', 'label' => 'Bots-only OFF', 'value' => $filterCounts['off'] ?? 0, 'border' => 'border-slate-200', 'text' => 'text-slate-700'],
                ['key' => 'unknown', 'label' => 'Unknown', 'value' => $filterCounts['unknown'] ?? 0, 'border' => 'border-amber-200', 'text' => 'text-amber-600'],
                ['key' => 'unsupported', 'label' => 'Unsupported', 'value' => $filterCounts['unsupported'] ?? 0, 'border' => 'border-red-200', 'text' => 'text-red-600'],
            ];
        @endphp
        @foreach($statCards as $card)
            @php
                $cardQuery = $listQuery;
                if ($card['key'] === 'all') {
                    unset($cardQuery['bots']);
                } else {
                    $cardQuery['bots'] = $card['key'];
                }
                $isActive = $botsFilter === $card['key'] || ($card['key'] === 'all' && $botsFilter === 'all');
            @endphp
            <a href="{{ route('wp-sites.bot-settings', $cardQuery) }}"
               class="block bg-white rounded-xl border p-4 shadow-sm transition-all hover:shadow-md {{ $card['border'] }} {{ $isActive ? 'ring-2 ring-sky-500/40 ring-offset-1' : '' }}">
                <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">{{ $card['label'] }}</p>
                <p class="text-2xl font-bold mt-1 tabular-nums {{ $card['text'] }}">{{ number_format($card['value']) }}</p>
            </a>
        @endforeach
    </div>

    <details class="mb-6 bg-white rounded-xl border border-slate-200 shadow-sm group">
        <summary class="px-5 py-4 cursor-pointer list-none flex items-center justify-between gap-3 select-none">
            <div>
                <span class="font-semibold text-slate-800">Manual domains</span>
                <span class="text-sm text-slate-500 ml-2">Paste domains one per line to turn bots-only ON or OFF</span>
            </div>
            <svg class="w-5 h-5 text-slate-400 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
        </summary>
        <div class="px-6 py-5 border-t border-slate-100">
            <form method="POST" action="{{ route('wp-sites.bot-settings.toggle-manual') }}" id="manual-domains-form" class="space-y-4">
                @csrf
                {!! $preserveFields() !!}
                <textarea
                    name="domains"
                    rows="5"
                    placeholder="example.com&#10;anotherdomain.cyou"
                    class="block w-full rounded-lg border border-slate-200 bg-white px-3.5 py-3 font-mono text-sm text-slate-800 shadow-sm placeholder:text-slate-400 transition-colors focus:border-sky-400 focus:outline-none focus:ring-2 focus:ring-sky-500/20"
                >{{ old('domains') }}</textarea>
                <p class="text-xs text-slate-500">Domains must already exist in WP Sites. Unknown and unsupported sites are retried. Jobs run on the <code class="text-xs">wp_bots_only</code> queue.</p>
                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <button type="submit" name="bots_only" value="1"
                        onclick="return confirm('Enable bots-only on the listed domains?');"
                        class="px-4 py-2.5 bg-sky-600 text-white text-sm font-medium rounded-lg hover:bg-sky-700 transition-colors">
                        Enable domains
                    </button>
                    <button type="submit" name="bots_only" value="0"
                        onclick="return confirm('Disable bots-only on the listed domains?');"
                        class="px-4 py-2.5 border border-slate-300 bg-white text-slate-700 text-sm font-medium rounded-lg hover:bg-slate-50 transition-colors">
                        Disable domains
                    </button>
                </div>
            </form>
        </div>
    </details>

    <div class="mb-4 hidden items-center justify-between gap-3 px-4 py-3 bg-sky-50 rounded-xl border border-sky-200" id="selection-bar">
        <span id="selection-count" class="text-sm font-medium text-sky-800">0 selected</span>
        <div class="flex flex-wrap gap-2">
            <button type="submit" form="selected-toggle-form" name="bots_only" value="1"
                onclick="return confirm('Enable bots-only on selected sites?');"
                class="px-3 py-1.5 text-sm font-medium rounded-lg bg-sky-600 text-white hover:bg-sky-700 transition-colors">
                Enable selected
            </button>
            <button type="submit" form="selected-toggle-form" name="bots_only" value="0"
                onclick="return confirm('Disable bots-only on selected sites?');"
                class="px-3 py-1.5 text-sm font-medium rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 transition-colors">
                Disable selected
            </button>
            <button type="button" id="clear-selection" class="px-3 py-1.5 text-sm text-slate-600 hover:text-slate-800">Clear</button>
        </div>
    </div>

    <form id="selected-toggle-form" method="POST" action="{{ route('wp-sites.bot-settings.toggle-selected') }}" class="hidden">
        @csrf
        {!! $preserveFields() !!}
    </form>

    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-slate-200 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div class="min-w-0">
                <h3 class="text-lg font-semibold text-slate-800">WP Sites ({{ number_format($sites->total()) }})</h3>
                <p class="text-sm text-slate-500 mt-0.5">
                    {{ number_format($stats['active'] ?? 0) }} connected · {{ number_format($filterCounts['on'] ?? 0) }} bots-only ON
                    @if(($search ?? '') !== '')
                        · searching “{{ Str::limit($search, 40) }}”
                    @endif
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3 shrink-0">
                <a href="{{ route('wp-sites.index') }}" class="px-3 py-2 text-sm text-sky-600 hover:text-sky-700 border border-sky-200 rounded-lg bg-sky-50 hover:bg-sky-100 transition-colors">Manage WP Sites</a>
                <form method="POST" action="{{ route('wp-sites.bot-settings.refresh-status') }}" class="inline">
                    @csrf
                    {!! $preserveFields() !!}
                    <button type="submit" class="px-3 py-2 text-sm font-medium rounded-lg border border-sky-200 bg-white text-sky-700 hover:bg-sky-50 transition-colors">
                        Refresh status
                    </button>
                </form>
                <button type="submit" form="toggle-all-on-form" class="px-3 py-2 text-sm font-medium rounded-lg bg-sky-600 text-white hover:bg-sky-700 transition-colors">
                    Enable all active
                </button>
                <button type="submit" form="toggle-all-off-form" class="px-3 py-2 text-sm font-medium rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 transition-colors">
                    Disable all active
                </button>
            </div>
        </div>

        <div class="px-4 sm:px-6 py-4 border-b border-slate-100 bg-slate-50/50 flex flex-col xl:flex-row xl:items-center xl:justify-between gap-4">
            <form method="GET" action="{{ route('wp-sites.bot-settings') }}" class="flex flex-col sm:flex-row sm:items-stretch gap-2 w-full xl:max-w-2xl">
                @if($botsFilter !== 'all')
                    <input type="hidden" name="bots" value="{{ $botsFilter }}">
                @endif
                <div class="relative flex-1 min-w-0">
                    <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-slate-400">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M5 11a6 6 0 1112 0 6 6 0 01-12 0z"/></svg>
                    </span>
                    <input
                        type="search"
                        name="search"
                        value="{{ $search ?? '' }}"
                        placeholder="Search domain or API URL..."
                        class="block w-full h-full rounded-lg border border-slate-200 bg-white py-2.5 pl-10 pr-3 text-sm text-slate-800 shadow-sm placeholder:text-slate-400 transition-colors focus:border-sky-400 focus:outline-none focus:ring-2 focus:ring-sky-500/20"
                    >
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    @if(($search ?? '') !== '')
                        <a href="{{ route('wp-sites.bot-settings', $botsFilter !== 'all' ? ['bots' => $botsFilter] : []) }}" class="inline-flex items-center px-3 py-2.5 text-sm font-medium text-slate-600 hover:text-slate-800 whitespace-nowrap">Clear</a>
                    @endif
                    <button type="submit" class="inline-flex items-center justify-center px-4 py-2.5 bg-sky-600 text-white text-sm font-medium rounded-lg shadow-sm hover:bg-sky-700 transition-colors whitespace-nowrap">
                        Search
                    </button>
                </div>
            </form>
            <div class="inline-flex flex-wrap rounded-xl border border-slate-200 bg-slate-100/80 p-1 gap-1 xl:justify-end" role="tablist">
                    @php
                        $filterTabs = [
                            'all' => ['label' => 'All', 'activeClass' => 'bg-slate-700 text-white'],
                            'on' => ['label' => 'ON', 'activeClass' => 'bg-emerald-600 text-white'],
                            'off' => ['label' => 'OFF', 'activeClass' => 'bg-slate-600 text-white'],
                            'unknown' => ['label' => 'Unknown', 'activeClass' => 'bg-amber-500 text-white'],
                            'unsupported' => ['label' => 'Unsupported', 'activeClass' => 'bg-red-600 text-white'],
                        ];
                    @endphp
                    @foreach($filterTabs as $key => $tab)
                        @php
                            $tabQuery = $listQuery;
                            if ($key === 'all') {
                                unset($tabQuery['bots']);
                            } else {
                                $tabQuery['bots'] = $key;
                            }
                            $isActive = $botsFilter === $key;
                        @endphp
                        <a href="{{ route('wp-sites.bot-settings', $tabQuery) }}"
                           class="px-3 py-1.5 text-sm rounded-lg transition-colors {{ $isActive ? $tab['activeClass'].' font-semibold shadow-sm' : 'text-slate-600 hover:bg-white/60 font-medium' }}"
                           @if($isActive) aria-current="page" @endif>
                            {{ $tab['label'] }}
                            <span class="tabular-nums ml-0.5 {{ $isActive ? 'opacity-90' : 'opacity-70' }}">{{ number_format($filterCounts[$key] ?? 0) }}</span>
                        </a>
                    @endforeach
            </div>
        </div>

        <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-4 py-3 text-left w-10">
                                <input type="checkbox" id="select-all-sites" class="rounded border-slate-300 text-sky-600 focus:ring-sky-500" title="Select all on page">
                            </th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider">Domain</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider">Connection</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider">Bots-only</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider">Last synced</th>
                            <th class="px-6 py-3 text-right text-xs font-medium text-slate-500 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse($sites as $site)
                            @php
                                $pending = $site->botsOnlyPending();
                            @endphp
                            <tr class="hover:bg-slate-50/50 transition-colors">
                                <td class="px-4 py-4">
                                    <input type="checkbox" form="selected-toggle-form" name="wp_site_ids[]" value="{{ $site->id }}" class="site-checkbox rounded border-slate-300 text-sky-600 focus:ring-sky-500">
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap font-medium text-slate-800">{{ $site->domain }}</td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    @php $conn = $site->status ?? 'inactive'; @endphp
                                    <span class="px-2.5 py-0.5 text-xs font-medium rounded-full {{ $conn === 'active' ? 'bg-sky-100 text-sky-700' : ($conn === 'error' ? 'bg-red-100 text-red-700' : 'bg-slate-100 text-slate-600') }}">{{ ucfirst($conn) }}</span>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @if(! $site->bots_only_supported)
                                            <span class="px-2.5 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-700">Unsupported</span>
                                        @elseif($site->bots_only === null)
                                            <span class="px-2.5 py-0.5 text-xs font-medium rounded-full bg-amber-100 text-amber-800">Unknown</span>
                                        @elseif($site->bots_only)
                                            <span class="px-2.5 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700">ON</span>
                                        @else
                                            <span class="px-2.5 py-0.5 text-xs font-medium rounded-full bg-slate-100 text-slate-600">OFF</span>
                                        @endif
                                        @if($pending)
                                            <span class="px-2.5 py-0.5 text-xs font-medium rounded-full bg-sky-100 text-sky-700">Pending {{ $site->bots_only_desired ? 'ON' : 'OFF' }}</span>
                                        @endif
                                    </div>
                                    @if($site->bots_only_last_error)
                                        <p class="mt-1 text-xs text-red-600 max-w-xs truncate" title="{{ $site->bots_only_last_error }}">{{ $site->bots_only_last_error }}</p>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-sm text-slate-500">{{ $site->bots_only_synced_at ? $site->bots_only_synced_at->diffForHumans() : '—' }}</td>
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-2">
                                        <form method="POST" action="{{ route('wp-sites.toggle-bots-only', $site) }}" class="inline">
                                            @csrf
                                            {!! $preserveFields() !!}
                                            <input type="hidden" name="bots_only" value="1">
                                            <button type="submit" class="text-xs px-2.5 py-1 rounded-md font-medium {{ $site->bots_only && ! $pending ? 'bg-sky-100 text-sky-400 cursor-default' : 'bg-sky-50 text-sky-700 hover:bg-sky-100' }}" {{ $site->bots_only && ! $pending ? 'disabled' : '' }}>ON</button>
                                        </form>
                                        <form method="POST" action="{{ route('wp-sites.toggle-bots-only', $site) }}" class="inline">
                                            @csrf
                                            {!! $preserveFields() !!}
                                            <input type="hidden" name="bots_only" value="0">
                                            <button type="submit" class="text-xs px-2.5 py-1 rounded-md font-medium {{ $site->bots_only === false && ! $pending ? 'bg-slate-100 text-slate-400 cursor-default' : 'bg-slate-50 text-slate-700 hover:bg-slate-100' }}" {{ $site->bots_only === false && ! $pending ? 'disabled' : '' }}>OFF</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-12 text-center text-slate-500">
                                    <p>No WP sites match your search or filter.</p>
                                    @if(($search ?? '') !== '' || $botsFilter !== 'all')
                                        <a href="{{ route('wp-sites.bot-settings') }}" class="inline-block mt-2 text-sky-600 hover:underline">Clear filters</a>
                                    @else
                                        <a href="{{ route('wp-sites.index') }}" class="inline-block mt-2 text-sky-600 hover:underline">Add WP sites</a>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($sites->hasPages())
                <div class="px-6 py-4 border-t border-slate-200">
                    {{ $sites->links() }}
                </div>
            @endif
        </div>

    <form id="toggle-all-on-form" method="POST" action="{{ route('wp-sites.bot-settings.toggle-all') }}" class="hidden" onsubmit="return confirm('Enable bots-only on all active WP sites, including unknown and unsupported?');">
        @csrf
        {!! $preserveFields() !!}
        <input type="hidden" name="bots_only" value="1">
    </form>
    <form id="toggle-all-off-form" method="POST" action="{{ route('wp-sites.bot-settings.toggle-all') }}" class="hidden" onsubmit="return confirm('Disable bots-only on all active WP sites, including unknown and unsupported?');">
        @csrf
        {!! $preserveFields() !!}
        <input type="hidden" name="bots_only" value="0">
    </form>
</div>

<script>
(function () {
    const selectAll = document.getElementById('select-all-sites');
    const checkboxes = () => Array.from(document.querySelectorAll('.site-checkbox'));
    const selectionBar = document.getElementById('selection-bar');
    const selectionCount = document.getElementById('selection-count');
    const clearBtn = document.getElementById('clear-selection');

    function updateSelectionUi() {
        const boxes = checkboxes();
        const checked = boxes.filter(cb => cb.checked);
        const n = checked.length;
        if (selectionBar) {
            selectionBar.classList.toggle('hidden', n === 0);
            selectionBar.classList.toggle('flex', n > 0);
        }
        if (selectionCount) {
            selectionCount.textContent = n + ' selected';
        }
        if (selectAll && boxes.length) {
            selectAll.indeterminate = n > 0 && n < boxes.length;
            selectAll.checked = n === boxes.length;
        }
    }

    selectAll?.addEventListener('change', function () {
        checkboxes().forEach(cb => { cb.checked = this.checked; });
        updateSelectionUi();
    });

    checkboxes().forEach(cb => cb.addEventListener('change', updateSelectionUi));

    clearBtn?.addEventListener('click', function () {
        checkboxes().forEach(cb => { cb.checked = false; });
        if (selectAll) {
            selectAll.checked = false;
            selectAll.indeterminate = false;
        }
        updateSelectionUi();
    });
})();
</script>
@endsection
