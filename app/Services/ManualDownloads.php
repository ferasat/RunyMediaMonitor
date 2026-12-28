<?php

namespace App\Services;

use App\Jobs\DeliverContentJob;
use App\Models\BaleMember;
use App\Models\Content;
use App\Models\DownloadRequest;
use App\Models\Source;
use App\Support\MediaLink;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/** Shared single-link pipeline used by the panel page and the Bale bot. */
class ManualDownloads
{
    public function __construct(
        protected BaleMembership $membership,
        protected YouTubeQualitySettings $qualities,
    ) {}

    /**
     * @param  array{mode?: string, qualities?: list<int>}|null  $youtubeQuality
     * @return array{0: Content, 1: bool} [content, alreadyInProgress]
     */
    public function queue(MediaLink $link, string $via = 'panel', ?array $youtubeQuality = null): array
    {
        $owner = $this->membership->ensureOwner();
        $result = $this->request($link, $via, $owner?->chat_id ?: (string) config('rmm.bale.chat_id'), $owner, $youtubeQuality);

        return [$result['content'], in_array($result['action'], ['busy', 'waiting'], true)];
    }

    /**
     * @param  array{mode?: string, qualities?: list<int>}|null  $youtubeQuality
     * @return array{action: string, content: Content, request: DownloadRequest|null}
     */
    public function request(MediaLink $link, string $via, string $chatId, ?BaleMember $member = null, ?array $youtubeQuality = null): array
    {
        $source = Source::manualFor($link->platform);
        $content = Content::withTrashed()->firstOrNew(['source_id' => $source->id, 'external_id' => $link->id]);
        $open = $this->openRequest($content, $chatId);
        if ($open) {
            return ['action' => 'busy', 'content' => $content, 'request' => $open];
        }

        $requestedQuality = $link->platform === 'youtube'
            ? $this->qualities->normalizePreference($youtubeQuality['mode'] ?? YouTubeQualitySettings::MODE_DEFAULT, $youtubeQuality['qualities'] ?? [])
            : null;
        $qualityMatches = $requestedQuality === null
            || $this->qualities->preferencesMatch($this->qualities->contentPreference($content->exists ? $content : null), $requestedQuality);

        $filesReady = $content->exists && ! $content->trashed() && $qualityMatches && $this->availableFiles($content)->isNotEmpty();
        $inFlight = $content->exists && ! $content->trashed()
            && in_array($content->status, ['pending', 'downloading', 'downloaded'], true)
            && $content->updated_at?->gt(now()->subMinutes(40));

        if ($inFlight && ! $qualityMatches) {
            return ['action' => 'busy', 'content' => $content, 'request' => null];
        }

        if (! $content->exists || $content->trashed() || (! $filesReady && ! $inFlight)) {
            if ($content->exists && ! $qualityMatches) {
                $this->discardCachedFiles($content);
            }
            $metadata = array_merge($content->metadata ?? [], [
                'manual' => true,
                'via' => $via,
                'requested_at' => now()->toIso8601String(),
            ]);
            if ($requestedQuality !== null) {
                $metadata['youtube_quality'] = $requestedQuality;
            }
            $content->fill([
                'canonical_url' => $link->url,
                'content_hash' => hash('sha256', $link->id.'|'.$link->url),
                'media_type' => $link->platform === 'instagram' ? ($link->kind === 'reel' ? 'video' : 'unknown') : 'video',
                'is_short' => $link->isShort,
                'status' => 'pending',
                'attempts' => 0,
                'error_message' => null,
                'metadata' => $metadata,
            ]);
            $content->deleted_at = null;
            $content->save();
            $content->touch();
        }

        $request = DownloadRequest::create([
            'bale_member_id' => $member?->id,
            'content_id' => $content->id,
            'chat_id' => $chatId,
            'via' => $via,
            'requested_url' => $link->url,
            'status' => $inFlight && ! $filesReady ? DownloadRequest::STATUS_WAITING : DownloadRequest::STATUS_PENDING,
            'reused_cache' => $filesReady,
        ]);

        if ($filesReady || ! $inFlight) {
            DeliverContentJob::dispatch($content->fresh('source'), $request->id);
        }

        $action = $filesReady ? 'reused' : (($inFlight && ! $filesReady) ? 'waiting' : 'queued');

        return ['action' => $action, 'content' => $content->fresh(), 'request' => $request];
    }

    public function availableFiles(Content $content): Collection
    {
        return $content->files()->get()->filter->isAvailable()->values();
    }

    public static function persianError(string $message): string
    {
        $map = [
            'AUTH_REQUIRED' => 'دسترسی ممکن نشد (پست خصوصی است یا نشست/کوکی اینستاگرام منقضی شده).',
            'INSTAGRAM_CHECKPOINT' => 'اینستاگرام درخواست تأیید امنیتی داده است.',
            'PRIVATE' => 'این پست خصوصی است.',
            'NOT_FOUND' => 'پست پیدا نشد یا حذف شده است.',
            'RATE_LIMITED' => 'محدودیت تعداد درخواست؛ کمی بعد دوباره امتحان کنید.',
            'YOUTUBE_BOT_CHECK' => 'یوتیوب درخواست تأیید ربات داده است.',
            'DISK_LOW' => 'فضای دیسک سرور کم است؛ دانلودها موقتاً متوقف شده‌اند.',
        ];
        foreach ($map as $code => $fa) {
            if (str_contains($message, "[{$code}]")) {
                return $fa;
            }
        }

        return 'خطا در دانلود.';
    }

    protected function openRequest(Content $content, string $chatId): ?DownloadRequest
    {
        if (! $content->exists) {
            return null;
        }

        return DownloadRequest::where('content_id', $content->id)
            ->where('chat_id', $chatId)
            ->whereIn('status', [DownloadRequest::STATUS_PENDING, DownloadRequest::STATUS_WAITING])
            ->latest('id')
            ->first();
    }

    protected function discardCachedFiles(Content $content): void
    {
        foreach ($content->files()->get() as $file) {
            $path = $file->absolutePath();
            if (is_file($path)) {
                File::delete($path);
            }
            $file->delete();
        }
    }
}
