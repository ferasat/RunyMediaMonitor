<?php

namespace App\Models;

use Database\Factories\BaleMemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BaleMember extends Model
{
    /** @use HasFactory<BaleMemberFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'chat_id', 'bale_user_id', 'username', 'first_name', 'last_name',
        'status', 'is_owner', 'requested_at', 'decided_at', 'decided_by',
    ];

    protected $casts = [
        'is_owner' => 'boolean',
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function downloadRequests(): HasMany
    {
        return $this->hasMany(DownloadRequest::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function displayName(): string
    {
        $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
        if ($name !== '') {
            return $name;
        }
        if ($this->username) {
            return '@'.$this->username;
        }

        return 'کاربر '.$this->chat_id;
    }
}
