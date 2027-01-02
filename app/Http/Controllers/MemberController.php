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

    public function index(): View
    {
        return view('members', [
            'members' => BaleMember::withCount('downloadRequests')->latest('id')->paginate(40),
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
            return back()->withErrors(['message' => 'ارسال پیام از طریق بله ناموفق بود. وضعیت عضویت تغییر نکرد.']);
        }

        return back()->with('status', "پیام برای {$member->displayName()} ارسال شد.");
    }

    public function sendBulk(Request $request): RedirectResponse
    {
        $validated = $this->validatedText($request);
        $queued = $this->messenger->queueBulk($validated['text']);

        return back()->with('status', "پیام دست‌جمعی برای {$queued} کاربر در صف ارسال قرار گرفت.");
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
