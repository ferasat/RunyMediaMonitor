<?php

namespace App\Models;

use Database\Factories\DownloadRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DownloadRequest extends Model
{
    /** @use HasFactory<DownloadRequestFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'bale_member_id', 'content_id', 'chat_id', 'via', 'requested_url',
        'status', 'reused_cache', 'error_message', 'delivered_at',
    ];

    protected $casts = [
        'reused_cache' => 'boolean',
        'delivered_at' => 'datetime',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(BaleMember::class, 'bale_member_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    public function grants(): HasMany
    {
        return $this->hasMany(DownloadGrant::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_WAITING], true);
    }
}
