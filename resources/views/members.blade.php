@extends('layouts.app')
@section('content')
<div class="card">
    <h3>اعضای ربات بله</h3>
    <p>عضویت فقط از طریق ربات بله انجام می‌شود. کاربر در ربات /join می‌زند و بعد از تأیید می‌تواند لینک بفرستد. هر عضو فقط دانلودهای خودش را در ربات می‌بیند.</p>
    <table>
        <tr><th>#</th><th>نام</th><th>شناسه بله</th><th>وضعیت</th><th>درخواست‌ها</th><th>زمان</th><th></th></tr>
        @foreach($members as $m)
        @php
            $labels = ['pending' => 'در انتظار', 'approved' => 'عضو', 'rejected' => 'رد شده'];
        @endphp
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
        </tr>
        @endforeach
    </table>
    {{ $members->links() }}
</div>
@endsection
