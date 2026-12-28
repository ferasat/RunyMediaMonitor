<?php

namespace App\Services;

use App\Models\BaleMember;
use Illuminate\Support\Facades\Log;

/** Membership is granted only through the Bale bot; the owner chat approves requests. */
class BaleMembership
{
    public function __construct(protected BaleClient $bale) {}

    public function ownerChatId(): string
    {
        return (string) config('rmm.bale.chat_id');
    }

    public function isOwner(string $chatId): bool
    {
        $owner = $this->ownerChatId();

        return $owner !== '' && $chatId === $owner;
    }

    public function findByChat(string $chatId): ?BaleMember
    {
        return BaleMember::where('chat_id', $chatId)->first();
    }

    /** @param  array<string, mixed>  $from */
    public function remember(string $chatId, array $from = []): BaleMember
    {
        $member = BaleMember::firstOrNew(['chat_id' => $chatId]);
        $member->fill([
            'bale_user_id' => isset($from['id']) ? (string) $from['id'] : ($member->bale_user_id ?: $chatId),
            'username' => $from['username'] ?? $member->username,
            'first_name' => $from['first_name'] ?? $member->first_name,
            'last_name' => $from['last_name'] ?? $member->last_name,
        ]);
        if (! $member->exists) {
            $member->status = $this->isOwner($chatId) ? BaleMember::STATUS_APPROVED : BaleMember::STATUS_PENDING;
            $member->is_owner = $this->isOwner($chatId);
            if ($member->is_owner) {
                $member->decided_at = now();
            }
        }
        if ($this->isOwner($chatId)) {
            $member->status = BaleMember::STATUS_APPROVED;
            $member->is_owner = true;
            $member->decided_at = $member->decided_at ?? now();
        }
        $member->save();

        return $member;
    }

    public function ensureOwner(): ?BaleMember
    {
        $owner = $this->ownerChatId();
        if ($owner === '') {
            return null;
        }

        return $this->remember($owner);
    }

    public function requestJoin(BaleMember $member): string
    {
        if ($member->isApproved()) {
            return 'already';
        }
        if ($member->isPending() && $member->requested_at) {
            return 'pending';
        }
        $member->update([
            'status' => BaleMember::STATUS_PENDING,
            'requested_at' => now(),
            'decided_at' => null,
            'decided_by' => null,
        ]);
        $this->notifyOwnerOfRequest($member->fresh());

        return 'requested';
    }

    public function approve(BaleMember $member, string $by): bool
    {
        if ($member->is_owner) {
            return true;
        }
        $member->update([
            'status' => BaleMember::STATUS_APPROVED,
            'decided_at' => now(),
            'decided_by' => $by,
        ]);
        $this->safeReply($member->chat_id, $this->approvedNotice());

        return true;
    }

    public function reject(BaleMember $member, string $by): bool
    {
        if ($member->is_owner) {
            return false;
        }
        $member->update([
            'status' => BaleMember::STATUS_REJECTED,
            'decided_at' => now(),
            'decided_by' => $by,
        ]);
        $this->safeReply($member->chat_id, $this->rejectedNotice());

        return true;
    }

    public function guestGuide(): string
    {
        return implode("\n", [
            'سلام 👋',
            'این ربات برای دانلود ویدیو و شورت یوتیوب و پست و ریلز اینستاگرام است.',
            '',
            'عضویت فقط از همین ربات بله انجام می‌شود. از سایت، پیامک یا هیچ راه دیگری نمی‌توان عضو شد.',
            '',
            'روش عضویت:',
            '۱) دکمه «درخواست عضویت» را بزنید یا دستور /join را بفرستید.',
            '۲) منتظر تأیید مدیر بمانید. بعد از بررسی، نتیجه همین‌جا برایتان ارسال می‌شود.',
            '۳) بعد از تأیید عضویت، لینک را در همین گفتگو بفرستید تا فایل و لینک دانلود فقط برای خودتان بیاید.',
            '',
            'تا وقتی عضو نشده‌اید لینکی دانلود نمی‌شود و به فایل دیگران هم دسترسی ندارید.',
            'وضعیت عضویت: /status',
            'راهنما: /help',
        ]);
    }

    public function pendingGuide(): string
    {
        return implode("\n", [
            'درخواست عضویت شما ثبت شده و در انتظار تأیید مدیر است.',
            'بعد از تأیید، همین‌جا پیام می‌گیرید و می‌توانید لینک بفرستید.',
            'عضویت فقط از همین ربات بله است و نیازی به کار دیگری نیست.',
            'وضعیت: /status',
        ]);
    }

    public function rejectedGuide(): string
    {
        return implode("\n", [
            'درخواست عضویت شما تأیید نشد.',
            'اگر می‌خواهید دوباره بررسی شود، دکمه «درخواست عضویت» را بزنید یا /join را بفرستید.',
            'عضویت فقط از همین ربات بله انجام می‌شود.',
        ]);
    }

    public function memberGuide(bool $owner = false): string
    {
        $lines = [
            'عضویت شما فعال است.',
            'لینک پست یا ریلز اینستاگرام، یا ویدیو و شورت یوتیوب را همین‌جا بفرستید.',
            'یا اول /new_link را بزنید و بعد لینک را ارسال کنید.',
            '',
            'هر عضو فقط درخواست‌ها و لینک‌های دانلود خودش را می‌بیند.',
            'فهرست دانلودهای خودتان: /my',
            'اگر همین لینک قبلاً دانلود شده باشد و هنوز منقضی نشده باشد، همان فایل آماده را می‌فرستیم و باید همان لحظه دانلود کنید.',
        ];
        if ($owner) {
            $lines[] = '';
            $lines[] = 'دستورهای مدیر:';
            $lines[] = '/pending — درخواست‌های عضویت';
            $lines[] = '/approve شماره — تأیید عضو';
            $lines[] = '/reject شماره — رد عضو';
        }

        return implode("\n", $lines);
    }

    public function approvedNotice(): string
    {
        return "عضویت شما تأیید شد.\n".$this->memberGuide();
    }

    public function rejectedNotice(): string
    {
        return $this->rejectedGuide();
    }

    public function joinKeyboard(): array
    {
        return [
            'keyboard' => [
                [['text' => 'درخواست عضویت']],
                [['text' => 'وضعیت عضویت'], ['text' => 'راهنما']],
            ],
            'resize_keyboard' => true,
        ];
    }

    public function memberKeyboard(bool $owner = false): array
    {
        $rows = [
            [['text' => 'دانلودهای من'], ['text' => 'راهنما']],
        ];
        if ($owner) {
            $rows[] = [['text' => 'درخواست‌های عضویت']];
        }

        return [
            'keyboard' => $rows,
            'resize_keyboard' => true,
        ];
    }

    public function approvalKeyboard(BaleMember $member): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => 'تأیید عضویت', 'callback_data' => 'approve:'.$member->id, 'style' => 'success'],
                ['text' => 'رد درخواست', 'callback_data' => 'reject:'.$member->id, 'style' => 'danger'],
            ]],
        ];
    }

    protected function notifyOwnerOfRequest(BaleMember $member): void
    {
        $owner = $this->ownerChatId();
        if ($owner === '' || $owner === $member->chat_id) {
            return;
        }
        $text = "درخواست عضویت جدید\n"
            ."نام: {$member->displayName()}\n"
            .'شناسه گفتگو: '.$member->chat_id."\n"
            .'شماره عضو: '.$member->id."\n"
            .'برای تأیید /approve '.$member->id.' یا برای رد /reject '.$member->id;
        try {
            $this->bale->reply($owner, $text, null, $this->approvalKeyboard($member));
        } catch (\Throwable $e) {
            Log::warning('bale membership notify failed', ['error' => $e->getMessage()]);
        }
    }

    protected function safeReply(string $chatId, string $text): void
    {
        try {
            $this->bale->reply($chatId, $text, null, $this->memberKeyboard($this->isOwner($chatId)));
        } catch (\Throwable $e) {
            Log::warning('bale membership reply failed', ['chat' => $chatId, 'error' => $e->getMessage()]);
        }
    }
}
