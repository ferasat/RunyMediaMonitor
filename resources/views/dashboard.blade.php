@extends('layouts.app')
@section('content')
<div class="card">
    <h3>افزودن منبع</h3>
    <form method="post" action="/sources">
        @csrf
        <input type="url" name="url" placeholder="https://www.youtube.com/@channel یا https://www.instagram.com/page/" required style="width:45%">
        <input type="text" name="name" placeholder="نام (اختیاری)">
        <select name="send_latest" title="در اولین اسکن، چند پست آخر هم ارسال شود؟">
            <option value="0">اسکن اول: فقط علامت‌گذاری (بدون ارسال)</option>
            <option value="1">اسکن اول: ارسال ۱ پست آخر</option>
            <option value="2">اسکن اول: ارسال ۲ پست آخر</option>
        </select>
        @include('partials.youtube-quality-fields', [
            'qualityChoices' => $qualityChoices,
            'mode' => old('download_mode', 'default'),
            'qualities' => array_values(array_filter([old('quality_1'), old('quality_2'), old('quality_3')], fn ($v) => $v !== null && $v !== '')),
        ])
        <p style="margin-top:10px"><button>افزودن</button></p>
    </form>
    <small>بررسی خودکار: هر روز ساعت {{ implode(' و ', config('rmm.check_times')) }} ({{ config('rmm.timezone') }}) — {{ config('rmm.pages') }} صفحه آخر هر منبع (ویدیوها + شورت‌ها / پست‌ها + ریلز). فایل‌ها {{ config('rmm.retention_days') }} روز نگهداری می‌شوند. کیفیت دانلود یوتیوب برای هر صفحه جداگانه قابل تنظیم است؛ پیش‌فرض از تنظیمات خوانده می‌شود.</small>
</div>

<div class="card">
    <h3>منابع ({{ $sources->count() }})</h3>
    <table>
        <tr><th>#</th><th>نوع</th><th>نام / لینک</th><th>کیفیت دانلود</th><th>آخرین بررسی</th><th>تعداد</th><th>وضعیت</th><th></th></tr>
        @foreach($sources as $s)
        @php $pagePref = $s->type === 'youtube' ? $qualitySettings->pagePreference($s) : null; @endphp
        <tr>
            <td>{{ $s->id }}</td>
            <td>{{ $s->type }}</td>
            <td>{{ $s->name }}<br><small><a href="{{ $s->url }}" target="_blank" rel="noopener">{{ $s->url }}</a></small>
                @if($s->last_error)<br><small style="color:#b91c1c">{{ \Illuminate\Support\Str::limit($s->last_error, 160) }}</small>@endif</td>
            <td>
                @if($s->type === 'youtube')
                    {{ $qualitySettings->pageLabel($s) }}
                    <details style="margin-top:6px">
                        <summary>ویرایش کیفیت</summary>
                        <form method="post" action="{{ route('sources.quality', $s) }}" style="margin-top:8px">
                            @csrf
                            @include('partials.youtube-quality-fields', [
                                'qualityChoices' => $qualityChoices,
                                'mode' => $pagePref['mode'],
                                'qualities' => $pagePref['qualities'],
                            ])
                            <p style="margin-top:8px"><button>ذخیره کیفیت این صفحه</button></p>
                        </form>
                    </details>
                @else
                    —
                @endif
            </td>
            <td><small>{{ $s->last_checked_at?->timezone(config('rmm.timezone'))->format('Y-m-d H:i') ?? '—' }}</small></td>
            <td>{{ $s->contents_count }}</td>
            <td>{!! $s->is_active ? '<span class="badge s-sent">فعال</span>' : '<span class="badge">غیرفعال</span>' !!}</td>
            <td>
                <form method="post" action="/sources/{{ $s->id }}/check" class="inline">@csrf <button>بررسی الان</button></form>
                <form method="post" action="/sources/{{ $s->id }}/toggle" class="inline">@csrf <button class="gray">{{ $s->is_active ? 'توقف' : 'فعال‌سازی' }}</button></form>
                <form method="post" action="/sources/{{ $s->id }}" class="inline" onsubmit="return confirm('حذف شود؟')">@csrf @method('DELETE') <button class="red">حذف</button></form>
            </td>
        </tr>
        @endforeach
    </table>
</div>

<div class="card">
    <h3>پست‌های دریافتی (۱۰۰ مورد آخر)</h3>
    <small>{{ $seenCount }} پست قدیمی در اسکن اولیه فقط علامت‌گذاری شده‌اند.</small>
    <table>
        <tr><th>#</th><th>منبع</th><th>عنوان</th><th>وضعیت</th><th>فایل‌ها</th><th></th></tr>
        @foreach($contents as $c)
        <tr>
            <td>{{ $c->id }}</td>
            <td>{{ $c->source?->name }}{{ $c->is_short ? ' (Shorts)' : '' }}</td>
            <td><a href="{{ $c->canonical_url }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit($c->title ?: $c->body ?: $c->external_id, 80) }}</a>
                @if($c->error_message)<br><small style="color:#b91c1c">{{ \Illuminate\Support\Str::limit($c->error_message, 160) }}</small>@endif</td>
            <td><span class="badge s-{{ $c->status }}">{{ $c->status }}</span><br><small>{{ $c->sent_at?->timezone(config('rmm.timezone'))->format('m-d H:i') }}</small></td>
            <td>
                @foreach($c->files as $f)
                    @if($f->isAvailable())
                        <a href="{{ $f->downloadUrl() }}">{{ $f->kind }} {{ $f->sizeMb() }}MB</a>
                        @if($f->kind === 'audio')
                            <br><audio controls preload="none" src="{{ $f->downloadUrl() }}" style="max-width:220px;margin-top:4px"></audio>
                        @endif
                    @else
                        <small>{{ $f->kind }} (منقضی)</small>
                    @endif
                    <br>
                @endforeach
            </td>
            <td><form method="post" action="/contents/{{ $c->id }}/send" class="inline">@csrf <button class="gray">ارسال مجدد</button></form></td>
        </tr>
        @endforeach
    </table>
</div>
<script>
document.querySelectorAll('.yt-quality-fields').forEach(function (box) {
    var mode = box.querySelector('.yt-quality-mode');
    var custom = box.querySelector('.yt-quality-custom');
    var audio = box.querySelector('.yt-quality-audio');
    function sync() {
        custom.style.display = mode.value === 'custom' ? '' : 'none';
        audio.style.display = mode.value === 'audio' ? '' : 'none';
    }
    mode.addEventListener('change', sync);
    sync();
});
</script>
@endsection
