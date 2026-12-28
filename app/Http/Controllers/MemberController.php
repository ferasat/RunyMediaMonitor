<?php

namespace App\Http\Controllers;

use App\Models\BaleMember;
use App\Services\BaleMembership;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class MemberController extends Controller
{
    public function __construct(protected BaleMembership $membership) {}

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
}
