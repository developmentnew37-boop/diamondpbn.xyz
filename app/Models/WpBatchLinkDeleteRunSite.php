<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WpBatchLinkDeleteRunSite extends Model
{
    public const STATUS_OK = 'ok';

    public const STATUS_FAIL = 'fail';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'run_id',
        'wp_site_id',
        'api_url',
        'status',
        'urls_count',
        'urls',
        'deleted_count',
        'message',
    ];

    protected $casts = [
        'urls' => 'array',
    ];

    public function isRetriable(): bool
    {
        return in_array($this->status, [self::STATUS_FAIL, self::STATUS_SKIPPED], true)
            && is_array($this->urls)
            && $this->urls !== [];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WpBatchLinkDeleteRun::class, 'run_id');
    }

    public function wpSite(): BelongsTo
    {
        return $this->belongsTo(WpSite::class);
    }
}
