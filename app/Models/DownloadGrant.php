<?php

namespace App\Models;

use Database\Factories\DownloadGrantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

class DownloadGrant extends Model
{
    /** @use HasFactory<DownloadGrantFactory> */
    use HasFactory;

    protected $fillable = ['download_request_id', 'content_file_id', 'token', 'expires_at'];

    protected $casts = [
        'expires_at' => 'datetime',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(DownloadRequest::class, 'download_request_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ContentFile::class, 'content_file_id');
    }

    public function isAvailable(): bool
    {
        $file = $this->file;

        return $file && $file->isAvailable() && (! $this->expires_at || $this->expires_at->isFuture());
    }

    public function downloadUrl(): string
    {
        $expires = $this->expires_at ?? $this->file?->expires_at ?? now()->addDays(config('rmm.link_days'));

        return URL::temporarySignedRoute('media.download', $expires, [
            'token' => $this->token,
            'name' => $this->file?->name ?? 'download',
        ]);
    }
}
