<?php

namespace App\Http\Controllers;

use App\Jobs\DeleteWpBatchJob;
use App\Jobs\DeleteWpBatchSiteJob;
use App\Jobs\PublishWpBatchChunkJob;
use App\Jobs\RemoveLinkFromWpBatchJob;
use App\Jobs\RemoveLinksFromWpBatchBulkJob;
use App\Jobs\RetryFailedWpBatchChunksJob;
use App\Jobs\RetryWpBatchLinkDeleteSitesJob;
use App\Models\WpBatch;
use App\Models\WpBatchLinkDeleteRun;
use App\Models\WpBatchSiteChunk;
use App\Models\WpLink;
use App\Models\WpSite;
use App\Models\WpSiteCategory;
use App\Support\PbnSettings;
use App\Support\PostedIdList;
use App\Support\PublishPendingChunks;
use App\Support\ReplaceFailedChunkLink;
use App\Support\RunProgress;
use App\Support\RunRemoteDelete;
use App\Support\UnicodeUrl;
use App\Support\Workspace;
use App\Support\WpBatchDeletionTracker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WpBatchController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $search = substr($search, 0, 100);

        $query = Workspace::scopeOwnPosting(WpBatch::query());

        if ($search !== '') {
            $escaped = str_replace(
                ['\\', '%', '_'],
                ['\\\\', '\%', '\_'],
                $search
            );
            $term = '%'.$escaped.'%';

            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhereHas('wpLinks', fn ($lq) => $lq->where('url', 'like', $term)
                        ->orWhere('keyword', 'like', $term)
                    );
            });
        }

        $view = $request->query('view') === 'deleting' ? 'deleting' : 'all';
        $deletingCount = (clone $query)->where('status', 'deleting')->count();
        RunRemoteDelete::applyListView($query, $view);

        $wpBatches = $query
            ->withSum('wpBatchSiteChunks as chunks_success', 'success_count')
            ->withSum('wpBatchSiteChunks as chunks_failed', 'failed_count')
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('wp-batches.index', compact('wpBatches', 'search', 'view', 'deletingCount'));
    }

    public function create()
    {
        $wpSites = WpSite::where('user_id', Workspace::ownerId())
            ->where('status', 'active')
            ->with('wpSiteCategory')
            ->orderBy('domain')
            ->get();

        $categories = WpSiteCategory::catalog()
            ->withCount(['wpSites' => fn ($q) => $q
                ->where('user_id', Workspace::ownerId())
                ->where('status', 'active')])
            ->get();

        $uncategorizedCount = $wpSites->whereNull('wp_site_category_id')->count();

        return view('wp-batches.create', compact('wpSites', 'categories', 'uncategorizedCount'));
    }

    public function store(Request $request)
    {
        PostedIdList::merge($request, 'wp_site_ids', 'wp_site_ids_json');

        $linksInput = null;

        $linksBulk = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $request->input('links_bulk', '')))));
        $keywordsBulk = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $request->input('keywords_bulk', '')))));
        if (! empty($linksBulk) && ! empty($keywordsBulk)) {
            if (count($linksBulk) !== count($keywordsBulk)) {
                return back()->withErrors([
                    'links_bulk' => 'Links and keywords must have the same number of lines ('.count($linksBulk).' vs '.count($keywordsBulk).').',
                ])->withInput();
            }
            $linksInput = [];
            foreach ($linksBulk as $i => $url) {
                $linksInput[] = [
                    'url' => $url,
                    'keyword' => $keywordsBulk[$i],
                    'no_follow' => false,
                ];
            }
        }

        if ($linksInput === null) {
            $linksInput = $request->input('links');
            if (is_string($linksInput)) {
                $linksInput = json_decode($linksInput, true) ?: [];
            }
            $linksInput = is_array($linksInput) ? $linksInput : [];
        }
        $request->merge(['links' => UnicodeUrl::normalizePayload($linksInput)]);

        $validated = $request->validate([
            'name' => 'required|string',
            'description' => 'nullable|string',
            'wp_site_ids' => 'required|array',
            'wp_site_ids.*' => 'exists:wp_sites,id',
            'links' => 'required|array',
            'links.*.url' => 'required|url|max:2048',
            'links.*.keyword' => 'required|string',
            'links.*.no_follow' => 'nullable|boolean',
        ]);

        $wpSiteIds = array_values(array_unique(array_filter($validated['wp_site_ids'], fn ($id) => WpSite::where('id', $id)->where('user_id', Workspace::ownerId())->exists())));
        if (empty($wpSiteIds)) {
            return back()->withErrors(['wp_site_ids' => 'Select at least one WP site you own.'])->withInput();
        }

        $wpBatch = WpBatch::create([
            'user_id' => auth()->id(),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => 'pending',
            'total_links' => count($validated['links']),
            'total_domains' => count($wpSiteIds),
        ]);

        foreach ($validated['links'] as $linkData) {
            WpLink::create([
                'wp_batch_id' => $wpBatch->id,
                'user_id' => auth()->id(),
                'url' => $linkData['url'],
                'keyword' => $linkData['keyword'],
                'no_follow' => $linkData['no_follow'] ?? false,
            ]);
        }

        $links = $wpBatch->wpLinks()->orderBy('id')->get();
        $linksArray = $links->map(fn ($l) => [
            'url' => $l->url,
            'keyword' => $l->keyword,
            'nofollow' => $l->no_follow,
        ])->toArray();

        $chunkSize = WpBatchSiteChunk::CHUNK_SIZE;
        $linkChunks = array_chunk($linksArray, $chunkSize);

        $chunks = [];
        foreach ($wpSiteIds as $wpSiteId) {
            foreach ($linkChunks as $chunkIndex => $chunkLinks) {
                $chunks[] = WpBatchSiteChunk::create([
                    'wp_batch_id' => $wpBatch->id,
                    'wp_site_id' => $wpSiteId,
                    'chunk_index' => $chunkIndex,
                    'links_payload' => $chunkLinks,
                    'status' => 'pending',
                ]);
            }
        }

        $wpBatch->update(['status' => 'processing', 'started_at' => now()]);

        $delaySeconds = PbnSettings::getLinkDelaySeconds();
        foreach ($chunks as $index => $chunk) {
            PublishWpBatchChunkJob::dispatch($chunk)->delay(now()->addSeconds($index * $delaySeconds));
        }

        return redirect()->route('wp-batches.show', $wpBatch)->with('success', 'WP batch created. Links are being published to remote sites via the queue. Run the queue worker (queue: wp_batch_links) and refresh to see progress.');
    }

    public function show(Request $request, WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $siteStats = $this->buildSiteStatsForBatch($wpBatch);
        $problemSiteCount = collect($siteStats)->where('is_problem', true)->count();

        $links = $this->paginateWpBatchLinks($request, $wpBatch);
        $failedLinksTotal = (int) ($wpBatch->failed_count ?? 0);
        $hasPendingChunks = WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->whereIn('status', [WpBatchSiteChunk::STATUS_PENDING, WpBatchSiteChunk::STATUS_PROCESSING])
            ->exists();
        $isRetrying = RunProgress::isRetrying('wp-batch', $wpBatch->id);
        $publishingCount = RunProgress::publishingCount('wp-batch', $wpBatch->id);

        if (! $hasPendingChunks && ! $isRetrying) {
            $wpBatch = $wpBatch->recalculateCounters(true);
            if ($publishingCount > 0) {
                RunProgress::clearPublishing('wp-batch', $wpBatch->id);
                $publishingCount = 0;
            }
        }

        $latestLinkDeleteRun = WpBatchLinkDeleteRun::query()
            ->where('wp_batch_id', $wpBatch->id)
            ->with(['sites' => fn ($q) => $q->orderBy('id')])
            ->latest('id')
            ->first();

        return view('wp-batches.show', compact(
            'wpBatch',
            'siteStats',
            'links',
            'failedLinksTotal',
            'hasPendingChunks',
            'problemSiteCount',
            'isRetrying',
            'publishingCount',
            'latestLinkDeleteRun'
        ));
    }

    public function failedLinks(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $failedLinksLimit = 500;
        $failedLinks = $this->getFailedLinksForBatch($wpBatch, $failedLinksLimit);
        $failedLinksTotal = (int) ($wpBatch->failed_count ?? 0);
        $failedLinksTruncated = $failedLinksTotal > count($failedLinks);

        return view('wp-batches.partials.failed-links-table', compact(
            'wpBatch',
            'failedLinks',
            'failedLinksTotal',
            'failedLinksTruncated'
        ));
    }

    public function exportDomains(WpBatch $wpBatch, Request $request)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $filter = $request->query('filter', 'all');
        if (! in_array($filter, ['all', 'success', 'pending', 'failed'], true)) {
            $filter = 'all';
        }

        $siteStats = $this->buildSiteStatsForBatch($wpBatch);

        if ($filter !== 'all') {
            $siteStats = array_values(array_filter($siteStats, function (array $row) use ($filter) {
                return match ($filter) {
                    'success' => ($row['success'] ?? 0) > 0,
                    'pending' => ($row['pending'] ?? 0) > 0,
                    'failed' => ($row['failed'] ?? 0) > 0,
                    default => true,
                };
            }));
        }

        usort($siteStats, fn ($a, $b) => strcasecmp($a['domain'] ?? '', $b['domain'] ?? ''));

        $lines = [['Domain', 'Total Links', 'Success', 'Failed', 'Pending', 'Overall Status']];
        foreach ($siteStats as $row) {
            $lines[] = [
                $row['domain'] ?? '',
                $row['total'] ?? 0,
                $row['success'] ?? 0,
                $row['failed'] ?? 0,
                $row['pending'] ?? 0,
                $this->siteOverallStatus($row),
            ];
        }

        $fh = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($fh, $line);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        $slug = Str::slug($wpBatch->name ?? 'wp-batch-'.$wpBatch->id) ?: 'wp-batch-'.$wpBatch->id;
        $filterSuffix = $filter === 'all' ? '' : '-'.$filter;
        $filename = 'wp-batch-'.$wpBatch->id.'-'.$slug.'-domains'.$filterSuffix.'-'.now()->format('Ymd-His').'.csv';

        return response($csv)
            ->header('Content-Type', 'text/csv')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    public function showDomain(WpBatch $wpBatch, WpSite $wpSite)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);
        Workspace::assertInventoryOwned($wpSite->user_id);

        $chunks = WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->where('wp_site_id', $wpSite->id)
            ->orderBy('chunk_index')
            ->get();

        if ($chunks->isEmpty()) {
            return back()->with('info', 'No data for this site in this batch.');
        }

        $linksWithStatus = [];
        foreach ($chunks as $chunk) {
            $linksPayload = $chunk->links_payload ?? [];
            $resultsPayload = $chunk->results_payload ?? [];
            foreach ($linksPayload as $i => $linkData) {
                $result = $resultsPayload[$i] ?? null;
                $status = $result['status'] ?? ($chunk->status === 'pending' || $chunk->status === 'processing' ? 'pending' : '-');
                $linksWithStatus[] = [
                    'url' => $linkData['url'] ?? '-',
                    'keyword' => $linkData['keyword'] ?? '-',
                    'nofollow' => $linkData['nofollow'] ?? false,
                    'status' => $status,
                    'remote_post_id' => $result['remote_post_id'] ?? null,
                    'error' => $result['error'] ?? $result['error_message'] ?? null,
                    'chunk_index' => $chunk->chunk_index,
                    'chunk_id' => $chunk->id,
                    'chunk_status' => $chunk->status,
                    'link_index' => $i,
                ];
            }
        }

        $batchLinks = $wpBatch->wpLinks()->orderBy('id')->get();

        return view('wp-batches.domain', compact('wpBatch', 'wpSite', 'chunks', 'linksWithStatus', 'batchLinks'));
    }

    public function pause(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if (! $wpBatch->canPause()) {
            return back()->with('error', 'This WP batch cannot be paused in its current state.');
        }

        $wpBatch->update(['status' => 'paused']);

        return back()->with('success', 'WP batch paused. Remaining queued posts will wait until you resume. One chunk already in progress may still finish.');
    }

    public function resume(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if (! $wpBatch->canResume()) {
            return back()->with('error', 'This WP batch is not paused.');
        }

        $wpBatch->update(['status' => 'processing', 'started_at' => $wpBatch->started_at ?? now()]);

        return $this->publishPending($wpBatch);
    }

    public function publishPending(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if ($wpBatch->status === 'deleting') {
            return back()->with('info', 'Cannot publish while WP batch deletion is in progress.');
        }

        $queued = PublishPendingChunks::forWpBatch($wpBatch);
        if ($queued === 0) {
            $wpBatch->recalculateCounters(true);

            return back()->with('info', 'No pending/stale chunks to publish.');
        }

        return back()->with('success', 'Publishing '.$queued.' pending/stale chunk(s). Status is now Processing. Refresh to see progress.');
    }

    private function buildSiteStatsForBatch(WpBatch $wpBatch): array
    {
        $batchSettled = in_array($wpBatch->status, ['completed', 'partial', 'failed', 'delete_failed'], true);

        $linkCountExpr = Schema::hasColumn('wp_batch_site_chunks', 'links_count')
            ? 'CASE WHEN COALESCE(wp_batch_site_chunks.links_count, 0) > 0'
                .' THEN wp_batch_site_chunks.links_count'
                .' ELSE COALESCE(JSON_LENGTH(wp_batch_site_chunks.links_payload), 0)'
                .' END'
            : 'COALESCE(JSON_LENGTH(wp_batch_site_chunks.links_payload), 0)';

        $rows = WpBatchSiteChunk::query()
            ->where('wp_batch_site_chunks.wp_batch_id', $wpBatch->id)
            ->join('wp_sites', 'wp_sites.id', '=', 'wp_batch_site_chunks.wp_site_id')
            ->selectRaw(
                'wp_batch_site_chunks.wp_site_id,
                wp_sites.domain,
                wp_sites.status as domain_status,
                SUM('.$linkCountExpr.') as total,
                SUM(COALESCE(wp_batch_site_chunks.success_count, 0)) as success,
                SUM(COALESCE(wp_batch_site_chunks.failed_count, 0)) as failed,
                SUM(CASE
                    WHEN wp_batch_site_chunks.status IN (?, ?)
                    THEN '.$linkCountExpr.'
                    ELSE 0
                END) as pending',
                [WpBatchSiteChunk::STATUS_PENDING, WpBatchSiteChunk::STATUS_PROCESSING]
            )
            ->groupBy('wp_batch_site_chunks.wp_site_id', 'wp_sites.domain', 'wp_sites.status')
            ->orderBy('wp_sites.domain')
            ->get();

        return $rows->map(function ($row) use ($batchSettled) {
            $success = (int) $row->success;
            $failed = (int) $row->failed;
            $pending = (int) $row->pending;
            $total = (int) $row->total;

            return [
                'wp_site_id' => (int) $row->wp_site_id,
                'domain' => $row->domain ?? 'N/A',
                'domain_status' => $row->domain_status ?? 'unknown',
                'total' => $total,
                'success' => $success,
                'failed' => $failed,
                'pending' => $pending,
                'is_problem' => $failed > 0 || ($batchSettled && $total > 0 && $success < $total),
            ];
        })->values()->all();
    }

    private function siteOverallStatus(array $row): string
    {
        $total = (int) ($row['total'] ?? 0);
        $success = (int) ($row['success'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);
        $pending = (int) ($row['pending'] ?? 0);

        if ($total === 0) {
            return 'empty';
        }
        if ($success === $total) {
            return 'success';
        }
        if ($pending === $total) {
            return 'pending';
        }
        if ($failed === $total) {
            return 'failed';
        }
        if ($pending > 0) {
            return 'in_progress';
        }

        return 'partial';
    }

    /**
     * @return array<int, object{wpSite: ?WpSite, url: string, keyword: string, error_message: string}>
     */
    private function getFailedLinksForBatch(WpBatch $wpBatch, int $limit = 500): array
    {
        if ($limit < 1) {
            return [];
        }

        $failed = [];
        $query = WpBatchSiteChunk::query()
            ->where('wp_batch_id', $wpBatch->id)
            ->where('failed_count', '>', 0)
            ->with('wpSite:id,domain')
            ->orderBy('wp_site_id')
            ->orderBy('chunk_index')
            ->select([
                'id',
                'wp_site_id',
                'chunk_index',
                'links_payload',
                'results_payload',
                'failed_count',
                'status',
            ]);

        foreach ($query->cursor() as $chunk) {
            $results = $chunk->results_payload ?? [];
            $links = $chunk->links_payload ?? [];
            $wpSite = $chunk->wpSite;
            foreach ($chunk->failedLinkIndices() as $i) {
                $r = $results[$i] ?? [];
                $linkData = $links[$i] ?? [];
                $failed[] = (object) [
                    'wpSite' => $wpSite,
                    'url' => $linkData['url'] ?? '-',
                    'keyword' => $linkData['keyword'] ?? '-',
                    'error_message' => $r['error'] ?? $r['error_message'] ?? 'Failed',
                    'chunk_id' => $chunk->id,
                    'link_index' => $i,
                    'chunk_status' => $chunk->status,
                ];
                if (count($failed) >= $limit) {
                    return $failed;
                }
            }
        }

        return $failed;
    }

    /**
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, \App\Models\WpLink>
     */
    private function paginateWpBatchLinks(Request $request, WpBatch $wpBatch)
    {
        $search = substr(trim((string) $request->input('links_search', '')), 0, 100);
        $query = $wpBatch->wpLinks()->orderBy('id');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search);
            $term = '%'.$escaped.'%';
            $query->where(function ($q) use ($term) {
                $q->where('url', 'like', $term)
                    ->orWhere('keyword', 'like', $term);
            });
        }

        return $query
            ->paginate(100, ['id', 'wp_batch_id', 'url', 'keyword', 'no_follow'], 'links_page')
            ->withQueryString();
    }

    public function destroyLink(WpBatch $wpBatch, WpLink $wpLink)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);
        if ($wpLink->wp_batch_id !== $wpBatch->id) {
            abort(403);
        }

        $orderedLinks = $wpBatch->wpLinks()->orderBy('id')->get();
        $linkIndex = $orderedLinks->search(fn ($l) => $l->id === $wpLink->id);
        if ($linkIndex === false) {
            return back()->with('error', 'Link not found in batch.');
        }

        $isLastLink = $wpBatch->wpLinks()->count() === 1;

        RemoveLinkFromWpBatchJob::dispatch($wpBatch, $wpLink);

        Log::channel('wp_link_delete')->info('RemoveLinkFromWpBatchJob: dispatched', [
            'wp_batch_id' => $wpBatch->id,
            'wp_link_id' => $wpLink->id,
            'url' => (string) $wpLink->url,
            'queue' => RemoveLinkFromWpBatchJob::QUEUE,
            'will_delete_empty_batch' => $isLastLink,
        ]);

        if ($isLastLink) {
            return redirect()
                ->route('wp-batches.index')
                ->with('success', 'Last link removal queued. After cleanup, the empty WP batch will also be deleted. Ensure the queue worker is running (queue: remove_link_from_wp_batch).');
        }

        return back()->with('success', 'Link removal queued. It will be removed from this batch first, then cleaned up on remote sites. Ensure the queue worker is running (queue: remove_link_from_wp_batch).');
    }

    public function destroyLinksBulk(Request $request, WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $validated = $request->validate([
            'link_ids' => ['required', 'array', 'min:1', 'max:'.RemoveLinksFromWpBatchBulkJob::MAX_LINKS],
            'link_ids.*' => ['integer'],
        ]);

        $linkIds = array_values(array_unique(array_map('intval', $validated['link_ids'])));
        $ownedCount = WpLink::query()
            ->where('wp_batch_id', $wpBatch->id)
            ->whereIn('id', $linkIds)
            ->count();

        if ($ownedCount !== count($linkIds)) {
            throw ValidationException::withMessages([
                'link_ids' => 'One or more selected links do not belong to this batch.',
            ]);
        }

        $runUuid = (string) Str::uuid();
        WpBatchLinkDeleteRun::create([
            'wp_batch_id' => $wpBatch->id,
            'run_uuid' => $runUuid,
            'status' => WpBatchLinkDeleteRun::STATUS_PENDING,
            'links_requested' => count($linkIds),
            'link_ids' => $linkIds,
            'started_at' => now(),
        ]);

        $deletesEntireBatch = count($linkIds) === (int) $wpBatch->wpLinks()->count();

        RemoveLinksFromWpBatchBulkJob::dispatch($wpBatch, $linkIds, $runUuid);

        Log::channel('wp_link_delete')->info('RemoveLinksFromWpBatchBulkJob: dispatched', [
            'wp_batch_id' => $wpBatch->id,
            'run_uuid' => $runUuid,
            'link_ids_count' => count($linkIds),
            'queue' => RemoveLinksFromWpBatchBulkJob::QUEUE,
            'will_delete_empty_batch' => $deletesEntireBatch,
        ]);

        if ($deletesEntireBatch) {
            return redirect()
                ->route('wp-batches.index')
                ->with('success', 'All '.count($linkIds).' link(s) queued for removal. After cleanup, the empty WP batch will also be deleted. Ensure the queue worker is running (queue: remove_link_from_wp_batch).');
        }

        return back()->with('success', 'Bulk link removal queued ('.count($linkIds).' link(s)). Local cleanup runs first, then remote sites. Refresh to see the site-wise report.');
    }

    public function retryFailedLinkDeleteSites(WpBatch $wpBatch, WpBatchLinkDeleteRun $run)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if ((int) $run->wp_batch_id !== (int) $wpBatch->id) {
            abort(404);
        }

        if ($run->status === WpBatchLinkDeleteRun::STATUS_PROCESSING) {
            return back()->with('info', 'A delete/retry job is already processing for this report. Refresh shortly.');
        }

        if (! $run->hasRetriableSites()) {
            return back()->with('info', 'No failed sites with stored URLs to retry. Re-run bulk delete if this report is from an older run.');
        }

        $run->update([
            'status' => WpBatchLinkDeleteRun::STATUS_PROCESSING,
            'completed_at' => null,
        ]);

        RetryWpBatchLinkDeleteSitesJob::dispatch($run->id);

        Log::channel('wp_link_delete')->info('RetryWpBatchLinkDeleteSitesJob: dispatched', [
            'wp_batch_id' => $wpBatch->id,
            'run_id' => $run->id,
            'run_uuid' => $run->run_uuid,
            'queue' => RetryWpBatchLinkDeleteSitesJob::QUEUE,
        ]);

        return back()->with('success', 'Retry queued for failed sites (remote cleanup only). Refresh to see updated statuses.');
    }

    public function replaceFailedLink(Request $request, WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $request->merge([
            'url' => UnicodeUrl::normalize((string) $request->input('url')),
        ]);

        $validated = $request->validate([
            'chunk_id' => 'required|integer',
            'link_index' => 'required|integer|min:0',
            'url' => 'required|url|max:2048',
            'keyword' => 'required|string',
        ]);

        $chunk = WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->where('id', $validated['chunk_id'])
            ->firstOrFail();

        try {
            ReplaceFailedChunkLink::update(
                $chunk,
                (int) $validated['link_index'],
                $validated['url'],
                $validated['keyword']
            );
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Failed link updated. Use Retry failed, then Publish pending, to post the new URL.');
    }

    public function retryFailed(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if ($wpBatch->status === 'paused') {
            return back()->with('error', 'Resume the WP batch before retrying failed links.');
        }

        if ($wpBatch->status === 'deleting') {
            return back()->with('error', 'Cannot retry failed links while WP batch deletion is in progress.');
        }

        $failedChunks = WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)->where('failed_count', '>', 0)->count();
        if ($failedChunks === 0) {
            return back()->with('info', 'No failed links to retry.');
        }

        if (! RunProgress::markRetrying('wp-batch', $wpBatch->id)) {
            return back()->with('info', 'Retry is already running. Refresh to see progress.');
        }

        RetryFailedWpBatchChunksJob::dispatch($wpBatch->id);
        $wpBatch->update(['status' => 'processing']);

        return back()->with('success', 'Retrying '.number_format((int) ($wpBatch->failed_count ?? 0)).' failed link(s). Status is now Processing. Pending chunks publish automatically when retry finishes.');
    }

    public function destroyDomain(WpBatch $wpBatch, WpSite $wpSite)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);
        Workspace::assertInventoryOwned($wpSite->user_id);

        if ($wpBatch->status === 'deleting') {
            return back()->with('info', 'Cannot remove sites while batch deletion is in progress.');
        }

        $removed = $this->removeSitesFromBatch($wpBatch, [$wpSite->id]);
        if ($removed === 0) {
            return back()->with('info', 'This site is not part of this batch.');
        }

        return back()->with('success', 'Site removed from batch. Any links already posted will be cleaned from the remote site in the background (skipped if the site is down).');
    }

    public function removeProblemDomains(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        if ($wpBatch->status === 'deleting') {
            return back()->with('info', 'Cannot remove sites while batch deletion is in progress.');
        }

        $wpSiteIds = $this->problemBatchSiteIds($wpBatch);
        if ($wpSiteIds === []) {
            return back()->with('info', 'No problem sites found to remove.');
        }

        $removed = $this->removeSitesFromBatch($wpBatch, $wpSiteIds);

        return back()->with('success', "Removed {$removed} problem site(s) from the batch. Remote cleanup was queued for live sites.");
    }

    /**
     * @param  array<int>  $wpSiteIds
     */
    private function removeSitesFromBatch(WpBatch $wpBatch, array $wpSiteIds): int
    {
        $wpSiteIds = array_values(array_unique(array_map('intval', $wpSiteIds)));
        if ($wpSiteIds === []) {
            return 0;
        }

        $ownedIds = WpSite::where('user_id', Workspace::ownerId())
            ->whereIn('id', $wpSiteIds)
            ->pluck('id')
            ->all();

        if ($ownedIds === []) {
            return 0;
        }

        $existingIds = WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->whereIn('wp_site_id', $ownedIds)
            ->distinct()
            ->pluck('wp_site_id')
            ->all();

        if ($existingIds === []) {
            return 0;
        }

        foreach ($existingIds as $wpSiteId) {
            DeleteWpBatchSiteJob::dispatch($wpBatch->id, (int) $wpSiteId);
        }

        WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->whereIn('wp_site_id', $existingIds)
            ->delete();

        $this->refreshBatchSiteTotals($wpBatch);

        return count($existingIds);
    }

    /** @return array<int> */
    private function problemBatchSiteIds(WpBatch $wpBatch): array
    {
        return collect($this->buildSiteStatsForBatch($wpBatch))
            ->filter(fn (array $row) => $row['is_problem'] ?? false)
            ->pluck('wp_site_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function refreshBatchSiteTotals(WpBatch $wpBatch): void
    {
        $remainingSites = (int) WpBatchSiteChunk::where('wp_batch_id', $wpBatch->id)
            ->distinct()
            ->count('wp_site_id');

        $wpBatch->update(['total_domains' => $remainingSites]);

        if ($remainingSites === 0) {
            WpBatchDeletionTracker::forget($wpBatch->id);
            $wpBatch->update([
                'status' => 'completed',
                'completed_at' => now(),
                'processed_count' => 0,
                'success_count' => 0,
                'failed_count' => 0,
            ]);

            return;
        }

        $wpBatch->recalculateCounters();
    }

    public function destroy(WpBatch $wpBatch)
    {
        Workspace::assertCanManageRun($wpBatch->user_id);

        $remoteSiteIds = RunRemoteDelete::ownerIds(WpBatchSiteChunk::class, 'wp_batch_id', 'wp_site_id', $wpBatch->id);

        if ($remoteSiteIds === []) {
            WpBatchDeletionTracker::forget($wpBatch->id);
            $wpBatch->delete();

            return redirect()->route('wp-batches.index')->with('success', 'WP batch deleted.');
        }

        if ($wpBatch->status === 'deleting') {
            return back()->with('info', 'Batch deletion is already in progress. Run the queue worker (delete_wp_batch_links).');
        }

        DeleteWpBatchJob::dispatch($wpBatch)->onQueue('delete_wp_batch_links');

        $message = match ($wpBatch->status) {
            'delete_failed' => 'Batch delete re-queued. Remaining sites will be retried. Run the queue worker (delete_wp_batch_links).',
            'semi_deleted' => 'Batch delete re-queued for remaining sites. Run the queue worker (delete_wp_batch_links).',
            default => 'Batch delete queued. Links will be removed from live sites first; the batch is kept if some sites fail. Run the queue worker (delete_wp_batch_links).',
        };

        return redirect()->route('wp-batches.index')->with('success', $message);
    }
}
