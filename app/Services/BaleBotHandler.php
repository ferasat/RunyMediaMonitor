<?php

namespace App\Services;

use App\Models\BaleMember;
use App\Models\ContentFile;
use App\Models\DownloadRequest;
use App\Support\Jalali;
use App\Support\MediaLink;
use Illuminate\Support\Facades\Cache;

/** Handles Bale updates: membership only through this bot, then private per-member downloads. */
class BaleBotHandler
{
    public const ASK = 'لینک پست اینستاگرام یا یوتیوب را بفرست';

    public function __construct(
        protected BaleClient $bale,
        protected ManualDownloads $manual,
        protected BaleMembership $membership,
    ) {}

    /** @return string|null action taken (for logs/tests) */
    public function handle(array $update): ?string
    {
        if (isset($update['callback_query'])) {
            return $this->handleCallback($update['callback_query']);
        }

        $msg = $update['message'] ?? $update['edited_message'] ?? null;
        if (! $msg) {
            return null;
        }
        $chatId = (string) ($msg['chat']['id'] ?? '');
        $from = is_array($msg['from'] ?? null) ? $msg['from'] : [];
        $fromId = (string) ($from['id'] ?? '');
        $chatType = (string) ($msg['chat']['type'] ?? 'private');
        $text = trim((string) ($msg['text'] ?? $msg['caption'] ?? ''));
        $mid = $msg['message_id'] ?? null;

        if ($chatId === '' || ($chatType !== '' && $chatType !== 'private')) {
            return 'ignored';
        }
        if ($fromId !== '' && $fromId !== $chatId) {
            return 'ignored';
        }

        $member = $this->membership->remember($chatId, $from);
        $text = $this->normalizeButton($text);

        if ($this->membership->isOwner($chatId) && ($admin = $this->handleAdmin($member, $text, $mid))) {
            return $admin;
        }

        if (! $member->isApproved()) {
            return $this->handleGuest($member, $text, $mid);
        }

        return $this->handleMember($member, $text, $mid);
    }

    /** @param  array<string, mixed>  $callback */
    protected function handleCallback(array $callback): ?string
    {
        $id = (string) ($callback['id'] ?? '');
        $from = is_array($callback['from'] ?? null) ? $callback['from'] : [];
        $chatId = (string) ($callback['message']['chat']['id'] ?? $from['id'] ?? '');
        $data = (string) ($callback['data'] ?? '');
        if ($id !== '') {
            try {
                $this->bale->answerCallback($id);
            } catch (\Throwable) {
            }
        }
        if (! $this->membership->isOwner($chatId) || ! preg_match('~^(approve|reject):(\d+)$~', $data, $m)) {
            return 'callback-ignored';
        }
        $member = BaleMember::find($m[2]);
        if (! $member) {
            $this->bale->reply($chatId, 'این درخواست پیدا نشد.');

            return 'missing';
        }
        if ($m[1] === 'approve') {
            $this->membership->approve($member, $chatId);
            $this->bale->reply($chatId, "عضویت {$member->displayName()} تأیید شد.");

            return 'approved';
        }
        $this->membership->reject($member, $chatId);
        $this->bale->reply($chatId, "درخواست {$member->displayName()} رد شد.");

        return 'rejected';
    }

    protected function handleGuest(BaleMember $member, string $text, mixed $mid): string
    {
        if ($this->isJoin($text)) {
            $result = $this->membership->requestJoin($member);
            if ($result === 'already') {
                $this->bale->reply($member->chat_id, $this->membership->memberGuide(), $mid, $this->membership->memberKeyboard());

                return 'already';
            }
            if ($result === 'pending') {
                $this->bale->reply($member->chat_id, $this->membership->pendingGuide(), $mid, $this->membership->joinKeyboard());

                return 'pending';
            }
            $this->bale->reply($member->chat_id, "درخواست عضویت شما ثبت شد.\n".$this->membership->pendingGuide(), $mid, $this->membership->joinKeyboard());

            return 'requested';
        }
        if ($this->isStatus($text)) {
            $guide = $member->status === BaleMember::STATUS_REJECTED
                ? $this->membership->rejectedGuide()
                : ($member->requested_at ? $this->membership->pendingGuide() : $this->membership->guestGuide());
            $this->bale->reply($member->chat_id, $guide, $mid, $this->membership->joinKeyboard());

            return 'status';
        }

        $guide = $member->status === BaleMember::STATUS_REJECTED
            ? $this->membership->rejectedGuide()
            : ($member->requested_at ? $this->membership->pendingGuide() : $this->membership->guestGuide());
        if ($this->firstUrl($text)) {
            $guide = "برای دانلود باید اول عضو شوید.\n\n".$guide;
        }
        $this->bale->reply($member->chat_id, $guide, $mid, $this->membership->joinKeyboard());

        return $member->requested_at ? 'pending-guide' : 'guest-guide';
    }

    protected function handleMember(BaleMember $member, string $text, mixed $mid): string
    {
        $awaitKey = "rmm-bale-await-{$member->chat_id}";
        $isCommand = (bool) preg_match('~^/new_link(@\w+)?\b~i', $text);
        $url = $this->firstUrl($text);

        if ($this->isHelp($text) || preg_match('~^/start\b~i', $text)) {
            $this->bale->reply($member->chat_id, $this->membership->memberGuide($member->is_owner), $mid, $this->membership->memberKeyboard($member->is_owner));

            return 'help';
        }
        if ($this->isMine($text)) {
            $this->bale->reply($member->chat_id, $this->historyText($member), $mid, $this->membership->memberKeyboard($member->is_owner));

            return 'history';
        }
        if ($isCommand && ! $url) {
            Cache::put($awaitKey, 1, now()->addMinutes(30));
            $this->bale->reply($member->chat_id, self::ASK, $mid);

            return 'asked';
        }
        if (! $url) {
            if (! Cache::has($awaitKey)) {
                $this->bale->reply($member->chat_id, $this->membership->memberGuide($member->is_owner), $mid, $this->membership->memberKeyboard($member->is_owner));

                return 'help';
            }
            $this->bale->reply($member->chat_id, 'لینکی پیدا نکردم. لطفاً لینک پست اینستاگرام یا یوتیوب را بفرستید.', $mid);

            return 'no-link';
        }

        Cache::forget($awaitKey);
        $link = MediaLink::parse($url);
        if (! $link) {
            $this->bale->reply($member->chat_id, "❌ این لینک پشتیبانی نمی‌شود.\nفقط لینک ویدیو/شورت یوتیوب (youtube.com یا youtu.be) یا پست/ریلز اینستاگرام (instagram.com/p/… یا /reel/…) قابل قبول است.", $mid);

            return 'invalid';
        }

        $result = $this->manual->request($link, 'bale', $member->chat_id, $member);
        $request = $result['request'];
        if ($result['action'] === 'busy') {
            $busyId = $request?->id ?? $result['content']->id;
            $this->bale->reply($member->chat_id, "⏳ این لینک همین الان در صف دانلود شماست (#{$busyId}).", $mid);

            return 'busy';
        }
        if ($result['action'] === 'waiting') {
            $this->bale->reply($member->chat_id, "⏳ این لینک در حال دانلود است. بعد از آماده شدن، فایل و لینک فقط برای خودتان ارسال می‌شود (#{$request->id}).", $mid);

            return 'waiting';
        }
        if ($result['action'] === 'reused') {
            $files = $this->manual->availableFiles($result['content'])->all();
            $this->bale->reply($member->chat_id, $this->cacheIntro($files, $request->id), $mid);

            return 'reused';
        }
        $this->bale->reply($member->chat_id, "✅ در صف دانلود قرار گرفت (#{$request->id}).\nبعد از دانلود، فایل (تا ۴۹ مگابایت) و لینک دانلود فقط برای خودتان همین‌جا ارسال می‌شود.", $mid);

        return 'queued';
    }

    protected function handleAdmin(BaleMember $owner, string $text, mixed $mid): ?string
    {
        if (preg_match('~^/(pending|members)\b~i', $text) || $text === 'درخواست‌های عضویت') {
            $pending = BaleMember::where('status', BaleMember::STATUS_PENDING)->whereNotNull('requested_at')->orderBy('id')->get();
            if ($pending->isEmpty()) {
                $this->bale->reply($owner->chat_id, 'درخواست عضویت بازی نیست.', $mid);

                return 'pending-empty';
            }
            $lines = ['درخواست‌های عضویت:'];
            foreach ($pending as $item) {
                $lines[] = "#{$item->id} {$item->displayName()} — {$item->chat_id}";
                $this->bale->reply($owner->chat_id, "درخواست #{$item->id}\n{$item->displayName()}\nشناسه: {$item->chat_id}", $mid, $this->membership->approvalKeyboard($item));
            }
            $this->bale->reply($owner->chat_id, implode("\n", $lines)."\nبرای تأیید /approve شماره و برای رد /reject شماره را بفرستید.", $mid);

            return 'pending';
        }
        if (preg_match('~^/approve(?:@\w+)?\s+(\d+)~i', $text, $m)) {
            $member = BaleMember::find($m[1]);
            if (! $member) {
                $this->bale->reply($owner->chat_id, 'این شماره عضو پیدا نشد.', $mid);

                return 'missing';
            }
            $this->membership->approve($member, $owner->chat_id);
            $this->bale->reply($owner->chat_id, "عضویت {$member->displayName()} تأیید شد.", $mid);

            return 'approved';
        }
        if (preg_match('~^/reject(?:@\w+)?\s+(\d+)~i', $text, $m)) {
            $member = BaleMember::find($m[1]);
            if (! $member) {
                $this->bale->reply($owner->chat_id, 'این شماره عضو پیدا نشد.', $mid);

                return 'missing';
            }
            $this->membership->reject($member, $owner->chat_id);
            $this->bale->reply($owner->chat_id, "درخواست {$member->displayName()} رد شد.", $mid);

            return 'rejected';
        }

        return null;
    }

    protected function historyText(BaleMember $member): string
    {
        $items = DownloadRequest::with(['content.files', 'grants.file'])
            ->where('bale_member_id', $member->id)
            ->latest('id')
            ->limit(10)
            ->get();
        if ($items->isEmpty()) {
            return 'هنوز درخواست دانلودی ندارید. لینک را همین‌جا بفرستید.';
        }
        $labels = [
            'pending' => 'در صف',
            'waiting' => 'منتظر آماده‌شدن فایل',
            'sent' => 'ارسال شد',
            'failed' => 'ناموفق',
        ];
        $lines = ['دانلودهای شما (فقط درخواست‌های خودتان):'];
        foreach ($items as $item) {
            $lines[] = '';
            $lines[] = "#{$item->id} — ".($labels[$item->status] ?? $item->status);
            $lines[] = $item->requested_url;
            $lines[] = 'زمان: '.Jalali::format($item->created_at);
            foreach ($item->grants as $grant) {
                if ($grant->isAvailable()) {
                    $file = $grant->file;
                    $lines[] = '⬇️ '.$file->kind.' '.$file->sizeMb().'MB: '.$grant->downloadUrl();
                }
            }
        }

        return implode("\n", $lines);
    }

    /** @param  ContentFile[]  $files */
    protected function cacheIntro(array $files, int $requestId): string
    {
        return app(ContentDelivery::class)->cacheOffer($files)."\nشماره درخواست شما: #{$requestId}";
    }

    protected function normalizeButton(string $text): string
    {
        return match ($text) {
            'درخواست عضویت' => '/join',
            'وضعیت عضویت' => '/status',
            'راهنما' => '/help',
            'دانلودهای من' => '/my',
            'درخواست‌های عضویت' => '/pending',
            default => $text,
        };
    }

    protected function isJoin(string $text): bool
    {
        return (bool) preg_match('~^/join(@\w+)?\b~i', $text);
    }

    protected function isStatus(string $text): bool
    {
        return (bool) preg_match('~^/status(@\w+)?\b~i', $text);
    }

    protected function isHelp(string $text): bool
    {
        return (bool) preg_match('~^/(start|help)(@\w+)?\b~i', $text);
    }

    protected function isMine(string $text): bool
    {
        return (bool) preg_match('~^/(my|history)(@\w+)?\b~i', $text);
    }

    protected function firstUrl(string $text): ?string
    {
        return preg_match('~https?://[^\s<>"]+~i', $text, $m) ? rtrim($m[0], '.,;)!؟،') : null;
    }
}
