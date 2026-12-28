<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WpBatchLinkDeleteRun extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'wp_batch_id',
        'run_uuid',
        'status',
        'links_requested',
        'sites_total',
        'sites_ok',
        'sites_failed',
        'link_ids',
        'urls',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'link_ids' => 'array',
        'urls' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function retriableSites()
    {
        return $this->sites()
            ->whereIn('status', [
                WpBatchLinkDeleteRunSite::STATUS_FAIL,
                WpBatchLinkDeleteRunSite::STATUS_SKIPPED,
            ])
            ->whereNotNull('urls');
    }

    public function hasRetriableSites(): bool
    {
        return $this->sites()
            ->whereIn('status', [
                WpBatchLinkDeleteRunSite::STATUS_FAIL,
                WpBatchLinkDeleteRunSite::STATUS_SKIPPED,
            ])
            ->get()
            ->contains(function (WpBatchLinkDeleteRunSite $site) {
                return is_array($site->urls) && $site->urls !== [];
            });
    }

    public function wpBatch(): BelongsTo
    {
        return $this->belongsTo(WpBatch::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(WpBatchLinkDeleteRunSite::class, 'run_id');
    }

    public function sitesCompleted(): int
    {
        return max(0, (int) $this->sites_total - (int) $this->sites_failed);
    }
}
