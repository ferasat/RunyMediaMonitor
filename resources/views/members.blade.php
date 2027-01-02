@extends('layouts.app')
@section('content')
@php
    $labels = ['pending' => 'در انتظار', 'approved' => 'عضو', 'rejected' => 'رد شده'];
    $maxTextLength = $maxTextLength ?? 4000;
@endphp

@if(session()->has('message_sent') || session()->has('message_failed'))
    <div class="ok">نتیجه ارسال: موفق {{ session('message_sent', 0) }} — ناموفق {{ session('message_failed', 0) }}</div>
@endif
@if(session()->has('message_queued'))
    <div class="ok">پیام دست‌جمعی در صف ارسال قرار گرفت. تعداد گیرنده‌ها: {{ session('message_queued') }}</div>
@endif

<div class="card">
    <h3>مدیریت کاربران</h3>
    <p>عضویت فقط از طریق ربات بله انجام می‌شود. کاربر در ربات /join می‌زند و بعد از تأیید می‌تواند لینک بفرستد. از همین صفحه می‌توان عضویت را تأیید یا رد کرد و برای هر کاربری که ربات را استارت کرده پیام فرستاد.</p>
    <form method="get" action="{{ route('members') }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <select name="status">
            <option value="">همه وضعیت‌ها</option>
            <option value="pending" @selected(($status ?? '') === 'pending')>در انتظار</option>
            <option value="approved" @selected(($status ?? '') === 'approved')>عضو</option>
            <option value="rejected" @selected(($status ?? '') === 'rejected')>رد شده</option>
        </select>
        <input type="search" name="q" value="{{ $search ?? '' }}" placeholder="نام، نام کاربری یا شناسه بله" style="min-width:240px">
        <button>فیلتر</button>
        @if(($status ?? '') !== '' || ($search ?? '') !== '')
            <a href="{{ route('members') }}">پاک کردن فیلتر</a>
        @endif
    </form>
</div>

<div class="card">
    <h3>پیام دست‌جمعی</h3>
    <p>این پیام برای همهٔ کسانی فرستاده می‌شود که ربات را استارت کرده‌اند، شامل در انتظار، ردشده و مدیر. تعداد گیرنده‌ها: <strong>{{ $recipientCount }}</strong></p>
    <form method="post" action="{{ route('members.messages') }}" onsubmit="return confirm('پیام دست‌جمعی برای {{ $recipientCount }} کاربر ارسال شود؟')">
        @csrf
        <input type="hidden" name="bulk_message" value="1">
        <p>
            <label>متن پیام<br>
                <textarea name="text" rows="4" required maxlength="{{ $maxTextLength }}" style="width:100%;max-width:720px">{{ old('bulk_message') ? old('text') : '' }}</textarea>
            </label>
        </p>
        <small>متن اجباری است و حداکثر {{ $maxTextLength }} نویسه.</small>
        <p style="margin-top:10px"><button>ارسال دست‌جمعی</button></p>
    </form>
</div>

<div class="card">
    <h3>کاربران ({{ $members->total() }})</h3>
    <div style="overflow-x:auto">
    <table>
        <tr><th>#</th><th>نام</th><th>شناسه بله</th><th>وضعیت</th><th>درخواست‌ها</th><th>زمان</th><th>عضویت</th><th>ارسال پیام</th></tr>
        @forelse($members as $m)
        <tr>
            <td>{{ $m->id }}</td>
            <td>{{ $m->displayName() }}@if($m->is_owner) <span class="badge s-sent">مدیر</span>@endif
                @if($m->username)<br><small>{{ '@'.$m->username }}</small>@endif</td>
            <td><small>{{ $m->chat_id }}</small></td>
            <td><span class="badge {{ $m->status === 'approved' ? 's-sent' : ($m->status === 'rejected' ? 's-failed' : 's-pending') }}">{{ $labels[$m->status] ?? $m->status }}</span>
                @if($m->status === 'pending' && ! $m->requested_at)<br><small>هنوز درخواست نداده</small>@endif</td>
            <td>{{ $m->download_requests_count }}</td>
            <td><small>{{ $m->requested_at?->timezone(config('rmm.timezone'))->format('Y-m-d H:i') ?? $m->created_at?->timezone(config('rmm.timezone'))->format('Y-m-d H:i') }}</small></td>
            <td>
                @if(! $m->is_owner && $m->status !== 'approved')
                    <form method="post" action="{{ route('members.approve', $m) }}" class="inline">@csrf <button>تأیید</button></form>
                @endif
                @if(! $m->is_owner && $m->status !== 'rejected')
                    <form method="post" action="{{ route('members.reject', $m) }}" class="inline">@csrf <button class="red">رد</button></form>
                @endif
            </td>
            <td>
                <form method="post" action="{{ route('members.message', $m) }}">
                    @csrf
                    <input type="hidden" name="member_id" value="{{ $m->id }}">
                    <textarea name="text" rows="2" required maxlength="{{ $maxTextLength }}" placeholder="متن پیام" style="width:180px;max-width:100%">{{ (string) old('member_id') === (string) $m->id ? old('text') : '' }}</textarea>
                    <div style="margin-top:6px"><button>ارسال پیام</button></div>
                </form>
            </td>
        </tr>
        @empty
        <tr><td colspan="8"><small>کاربری با این فیلتر پیدا نشد.</small></td></tr>
        @endforelse
    </table>
    </div>
    {{ $members->links() }}
</div>
@endsection
