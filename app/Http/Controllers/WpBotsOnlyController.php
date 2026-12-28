<?php

namespace App\Http\Controllers;

use App\Jobs\SyncWpBotsOnlyJob;
use App\Jobs\ToggleWpBotsOnlyJob;
use App\Models\WpSite;
use App\Support\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class WpBotsOnlyController extends Controller
{
    private const BOTS_FILTERS = ['all', 'on', 'off', 'unknown', 'unsupported'];

    public function index(Request $request)
    {
        $userId = Workspace::ownerId();
        $search = substr(trim((string) $request->query('search', '')), 0, 100);
        $botsFilter = (string) $request->query('bots', 'all');
        if (! in_array($botsFilter, self::BOTS_FILTERS, true)) {
            $botsFilter = 'all';
        }

        $baseQuery = WpSite::where('user_id', $userId);
        $stats = $this->buildStats($baseQuery);
        $filterCounts = $this->buildFilterCounts($baseQuery);

        $sitesQuery = clone $baseQuery;
        $this->applySearch($sitesQuery, $search);
        $this->applyBotsFilter($sitesQuery, $botsFilter);

        $sites = $sitesQuery
            ->orderBy('domain')
            ->paginate(50)
            ->withQueryString();

        foreach ($sites as $site) {
            if ($this->statusSyncIsStale($site)) {
                SyncWpBotsOnlyJob::dispatch($site);
            }
        }

        $listQuery = array_filter([
            'search' => $search !== '' ? $search : null,
            'bots' => $botsFilter !== 'all' ? $botsFilter : null,
        ], fn ($v) => $v !== null && $v !== '');

        return view('wp-sites.bot-settings', compact(
            'sites',
            'stats',
            'search',
            'botsFilter',
            'filterCounts',
            'listQuery',
        ));
    }

    public function refreshStatus(Request $request)
    {
        $sites = WpSite::where('user_id', Workspace::ownerId())
            ->where('status', 'active')
            ->get();

        if ($sites->isEmpty()) {
            return $this->redirectBack($request)->with('error', 'No active WP sites found to refresh.');
        }

        foreach ($sites as $site) {
            SyncWpBotsOnlyJob::dispatch($site);
        }

        return $this->redirectBack($request)->with(
            'success',
            'Queued status refresh for '.$sites->count().' active site(s). Refresh after the wp_bots_only worker runs. If GET /status has no bots_only field, the last successful toggle is kept.'
        );
    }

    public function toggleAll(Request $request)
    {
        $validated = $request->validate([
            'bots_only' => 'required|boolean',
        ]);

        $sites = WpSite::where('user_id', Workspace::ownerId())
            ->where('status', 'active')
            ->get();

        if ($sites->isEmpty()) {
            return $this->redirectBack($request)->with('error', 'No active WP sites found.');
        }

        $queued = $this->dispatchToggleJobs($sites, (bool) $validated['bots_only']);

        return $this->redirectBack($request)->with('success', $this->queuedMessage($queued, (bool) $validated['bots_only']));
    }

    public function toggleSelected(Request $request)
    {
        $validated = $request->validate([
            'bots_only' => 'required|boolean',
            'wp_site_ids' => 'required|array|min:1',
            'wp_site_ids.*' => 'integer|exists:wp_sites,id',
        ]);

        $sites = WpSite::where('user_id', Workspace::ownerId())
            ->whereIn('id', $validated['wp_site_ids'])
            ->get();

        if ($sites->isEmpty()) {
            return $this->redirectBack($request)->with('error', 'No owned sites selected.');
        }

        $skipped = count($validated['wp_site_ids']) - $sites->count();
        $queued = $this->dispatchToggleJobs($sites, (bool) $validated['bots_only']);
        $message = $this->queuedMessage($queued, (bool) $validated['bots_only']);

        if ($skipped > 0) {
            $message .= " {$skipped} site(s) skipped (not owned).";
        }

        return $this->redirectBack($request)->with('success', $message);
    }

    public function toggleManual(Request $request)
    {
        $validated = $request->validate([
            'bots_only' => 'required|boolean',
            'domains' => 'required|string|max:50000',
        ]);

        $lines = array_values(array_unique(array_filter(array_map(
            fn ($line) => WpSite::normalizeDomain(trim($line)),
            preg_split('/\r\n|\r|\n/', (string) $validated['domains']) ?: []
        ))));

        if ($lines === []) {
            return $this->redirectBack($request)->with('error', 'Enter at least one domain.');
        }

        $sitesByDomain = WpSite::where('user_id', Workspace::ownerId())
            ->whereIn('domain_normalized', $lines)
            ->get()
            ->keyBy('domain_normalized');

        $toQueue = collect();
        $notFound = 0;

        foreach ($lines as $normalized) {
            $site = $sitesByDomain->get($normalized);
            if (! $site) {
                $notFound++;

                continue;
            }
            $toQueue->push($site);
        }

        if ($toQueue->isEmpty()) {
            return $this->redirectBack($request)->with('error', $this->manualResultMessage(0, $notFound, (bool) $validated['bots_only'], true));
        }

        $queued = $this->dispatchToggleJobs($toQueue, (bool) $validated['bots_only']);

        return $this->redirectBack($request)->with('success', $this->manualResultMessage($queued, $notFound, (bool) $validated['bots_only'], false));
    }

    public function toggleSite(Request $request, WpSite $wpSite)
    {
        if ($wpSite->user_id !== Workspace::ownerId()) {
            abort(403);
        }

        $validated = $request->validate([
            'bots_only' => 'required|boolean',
        ]);

        $this->dispatchToggleJobs(collect([$wpSite]), (bool) $validated['bots_only']);

        $action = $validated['bots_only'] ? 'enable' : 'disable';

        return $this->redirectBack($request)->with(
            'success',
            "Queued bots-only {$action} for {$wpSite->domain}. Refresh after a few seconds. The wp_bots_only queue worker must be running."
        );
    }

    /**
     * @param  Builder<WpSite>  $query
     * @return array<string, int>
     */
    private function buildStats(Builder $query): array
    {
        return [
            'total' => (clone $query)->count(),
            'active' => (clone $query)->where('status', 'active')->count(),
            'on' => (clone $query)->where('bots_only_supported', true)->where('bots_only', true)->count(),
            'off' => (clone $query)->where('bots_only_supported', true)->where('bots_only', false)->count(),
            'unknown' => (clone $query)->where('bots_only_supported', true)->whereNull('bots_only')->count(),
            'unsupported' => (clone $query)->where('bots_only_supported', false)->count(),
        ];
    }

    /**
     * @param  Builder<WpSite>  $query
     * @return array<string, int>
     */
    private function buildFilterCounts(Builder $query): array
    {
        return [
            'all' => (clone $query)->count(),
            'on' => (clone $query)->where('bots_only_supported', true)->where('bots_only', true)->count(),
            'off' => (clone $query)->where('bots_only_supported', true)->where('bots_only', false)->count(),
            'unknown' => (clone $query)->where('bots_only_supported', true)->whereNull('bots_only')->count(),
            'unsupported' => (clone $query)->where('bots_only_supported', false)->count(),
        ];
    }

    private function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $term = '%'.$search.'%';
        $query->where(function ($q) use ($term) {
            $q->where('domain', 'like', $term)
                ->orWhere('api_url', 'like', $term);
        });
    }

    private function applyBotsFilter(Builder $query, string $botsFilter): void
    {
        match ($botsFilter) {
            'on' => $query->where('bots_only_supported', true)->where('bots_only', true),
            'off' => $query->where('bots_only_supported', true)->where('bots_only', false),
            'unknown' => $query->where('bots_only_supported', true)->whereNull('bots_only'),
            'unsupported' => $query->where('bots_only_supported', false),
            default => null,
        };
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WpSite>  $sites
     */
    private function dispatchToggleJobs($sites, bool $botsOnly): int
    {
        foreach ($sites as $site) {
            $site->update([
                'bots_only_desired' => $botsOnly,
                'bots_only_last_error' => null,
            ]);
            ToggleWpBotsOnlyJob::dispatch($site->fresh());
        }

        return $sites->count();
    }

    private function queuedMessage(int $count, bool $botsOnly): string
    {
        $action = $botsOnly ? 'enable' : 'disable';

        return "Queued {$count} site(s) to {$action} bots-only. Refresh after a few seconds. The wp_bots_only queue worker must be running.";
    }

    private function manualResultMessage(int $queued, int $notFound, bool $botsOnly, bool $failedOnly): string
    {
        if ($failedOnly) {
            $parts = ['No sites were queued.'];
        } else {
            $action = $botsOnly ? 'enable' : 'disable';
            $parts = ["Queued {$queued} site(s) to {$action} bots-only. The wp_bots_only queue worker must be running."];
        }

        if ($notFound > 0) {
            $parts[] = "{$notFound} not found in your WP Sites.";
        }

        return implode(' ', $parts);
    }

    private function statusSyncIsStale(WpSite $site): bool
    {
        if ($site->status !== 'active') {
            return false;
        }

        return $site->bots_only_synced_at === null
            || $site->bots_only_synced_at->lt(now()->subMinutes(5));
    }

    private function redirectBack(Request $request)
    {
        $params = array_filter([
            'search' => trim((string) $request->input('search', $request->query('search', ''))) ?: null,
            'bots' => in_array($request->input('bots', $request->query('bots', 'all')), self::BOTS_FILTERS, true)
                && $request->input('bots', $request->query('bots', 'all')) !== 'all'
                ? $request->input('bots', $request->query('bots'))
                : null,
        ], fn ($v) => $v !== null && $v !== '');

        return redirect()->route('wp-sites.bot-settings', $params);
    }
}
