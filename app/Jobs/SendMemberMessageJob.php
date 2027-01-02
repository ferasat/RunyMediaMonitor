<?php

namespace App\Jobs;

use App\Models\BaleMember;
use App\Services\MemberMessenger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendMemberMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public BaleMember $member, public string $text) {}

    public function handle(MemberMessenger $messenger): void
    {
        $member = $this->member->fresh();
        if (! $member) {
            return;
        }

        $messenger->sendQueued($member, $this->text);
    }
}
