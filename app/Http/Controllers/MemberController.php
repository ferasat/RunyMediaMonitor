<?php

namespace App\Http\Controllers;

use App\Models\BaleMember;
use App\Services\BaleMembership;
use App\Services\MemberMessenger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class MemberController extends Controller
{
    public function __construct(
        protected BaleMembership $membership,
        protected MemberMessenger $messenger,
    ) {}

    public function index(Request $request): View
    {
        $status = $request->string('status')->toString();
        $search = trim($request->string('q')->toString());
        $allowedStatuses = [
            BaleMember::STATUS_PENDING,
            BaleMember::STATUS_APPROVED,
            BaleMember::STATUS_REJECTED,
        ];

        $members = BaleMember::query()
            ->withCount('downloadRequests')
            ->when(in_array($status, $allowedStatuses, true), fn ($query) => $query->where('status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';
                $query->where(function ($inner) use ($like) {
                    $inner->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('username', 'like', $like)
                        ->orWhere('chat_id', 'like', $like)
                        ->orWhere('bale_user_id', 'like', $like);
                });
            })
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        return view('members', [
            'members' => $members,
            'status' => $status,
            'search' => $search,
            'recipientCount' => BaleMember::query()->count(),
            'maxTextLength' => MemberMessenger::MAX_TEXT_LENGTH,
        ]);
    }

    public function approve(BaleMember $member): RedirectResponse
    {
        $this->membership->approve($member, 'panel');

        return back()->with('status', "عضویت {$member->displayName()} تأیید شد.");
    }

    public function reject(BaleMember $member): RedirectResponse
    {
        if (! $this->membership->reject($member, 'panel')) {
            return back()->withErrors(['member' => 'حساب مدیر را نمی‌توان رد کرد.']);
        }

        return back()->with('status', "درخواست {$member->displayName()} رد شد.");
    }

    public function send(Request $request, BaleMember $member): RedirectResponse
    {
        $validated = $this->validatedText($request);

        try {
            $this->messenger->sendNow($member, $validated['text']);
        } catch (Throwable) {
            return back()
                ->withErrors(['message' => 'ارسال پیام از طریق بله ناموفق بود. وضعیت عضویت تغییر نکرد.'])
                ->with('message_sent', 0)
                ->with('message_failed', 1);
        }

        return back()
            ->with('status', "پیام برای {$member->displayName()} ارسال شد. موفق: 1 — ناموفق: 0")
            ->with('message_sent', 1)
            ->with('message_failed', 0);
    }

    public function sendBulk(Request $request): RedirectResponse
    {
        $validated = $this->validatedText($request);
        $this->messenger->queueBulk($validated['text']);
        $result = $this->messenger->lastBulkResult();

        return back()
            ->with('status', "ارسال دست‌جمعی انجام شد. موفق: {$result['sent']} — ناموفق: {$result['failed']}")
            ->with('message_sent', $result['sent'])
            ->with('message_failed', $result['failed']);
    }

    /**
     * @return array{text: string}
     */
    protected function validatedText(Request $request): array
    {
        return $request->validate([
            'text' => ['required', 'string', 'max:'.MemberMessenger::MAX_TEXT_LENGTH],
        ]);
    }
}
