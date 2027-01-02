<?php

namespace App\Services;

use App\Jobs\SendMemberMessageJob;
use App\Models\BaleMember;
use Illuminate\Support\Facades\Log;
use Throwable;

class MemberMessenger
{
    public const MAX_TEXT_LENGTH = 4000;

    public function __construct(protected BaleClient $bale) {}

    /**
     * Send a text message to one member immediately.
     *
     * @throws Throwable
     */
    public function sendNow(BaleMember $member, string $text): void
    {
        try {
            $this->bale->reply($member->chat_id, $text);
            $this->logResult($member, true, 'single');
        } catch (Throwable $e) {
            $this->logResult($member, false, 'single', $e->getMessage());

            throw $e;
        }
    }

    /**
     * Deliver a queued bulk message. Failures are logged and swallowed so other recipients continue.
     */
    public function sendQueued(BaleMember $member, string $text): bool
    {
        try {
            $this->bale->reply($member->chat_id, $text);
            $this->logResult($member, true, 'bulk');

            return true;
        } catch (Throwable $e) {
            $this->logResult($member, false, 'bulk', $e->getMessage());

            return false;
        }
    }

    /**
     * Queue one job per member who has started the bot.
     */
    public function queueBulk(string $text): int
    {
        $members = BaleMember::query()->orderBy('id')->get();

        foreach ($members as $member) {
            SendMemberMessageJob::dispatch($member, $text);
        }

        Log::info('member bulk message queued', ['recipients' => $members->count()]);

        return $members->count();
    }

    protected function logResult(BaleMember $member, bool $ok, string $mode, ?string $error = null): void
    {
        $context = [
            'member_id' => $member->id,
            'chat_id' => $member->chat_id,
            'status' => $member->status,
            'is_owner' => $member->is_owner,
            'mode' => $mode,
            'ok' => $ok,
        ];

        if ($ok) {
            Log::info('member message sent', $context);

            return;
        }

        Log::warning('member message failed', $context + ['error' => $error]);
    }
}
