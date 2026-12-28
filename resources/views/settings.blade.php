@extends('layouts.app')
@section('content')
@php
    $labels = ['instagram' => 'اینستاگرام', 'youtube' => 'یوتیوب'];
    $hints = [
        'instagram' => 'برای پایش و دانلود اینستاگرام کوکی لازم است. از مرورگری که وارد حساب شده، فایل Netscape cookies.txt بگیرید.',
        'youtube' => 'کوکی یوتیوب اختیاری است، ولی اگر یوتیوب تأیید ربات بخواهد معمولاً لازم می‌شود. کوکی‌های google.com هم پذیرفته می‌شوند.',
    ];
    $saved = $globalQualities ?? [];
@endphp
<div class="card">
    <h3>تنظیمات</h3>
    <p>کوکی اینستاگرام و یوتیوب را از همین صفحه بارگذاری یا جایگزین کنید. مقدار کوکی‌ها بعد از ذخیره دوباره نمایش داده نمی‌شود و در لاگ نوشته نمی‌شود.</p>
    <small>اگر از پنل کوکی ذخیره نشده باشد، همان فایل تنظیم‌شده روی سرور (متغیرهای محیطی) استفاده می‌شود. نیازی به ری‌استارت سرویس نیست؛ دانلود بعدی فایل جدید را می‌خواند.</small>
</div>

<div class="card">
    <h3>کیفیت پیش‌فرض دانلود یوتیوب</h3>
    <p>{{ $qualitySummary }}</p>
    <small>هر گزینه همان کیفیت مشخص را می‌خواهد. اگر کیفیت اول برای ویدیو موجود نباشد کیفیت دوم، بعد سوم امتحان می‌شود. کیفیت عمودی شورت مثل 1080×1920 همان 1080p حساب می‌شود و صدا هم گرفته می‌شود. اگر هیچ‌کدام از سه کیفیت نبود، دانلود شکست نمی‌خورد: اول نزدیک‌ترین کیفیت پایین‌تر، و اگر پایین‌تری نبود کیفیت بالاتر. صفحات پایش می‌توانند این پیش‌فرض را عوض کنند. دانلود با لینک از صفحه دانلود دستی می‌تواند برای هر لینک یوتیوب کیفیت جدا انتخاب کند؛ اگر کیفیتی انتخاب نشود همین پیش‌فرض استفاده می‌شود. ربات بله از همین پیش‌فرض استفاده می‌کند.</small>
    @if($usesLegacyQuality)
        <p><span class="badge">رفتار فعلی</span> هنوز اولویتی ذخیره نشده است.</p>
    @else
        <p><span class="badge s-sent">ذخیره شده</span> {{ implode(' ← ', array_map(fn ($q) => $q.'p', $saved)) }}</p>
    @endif
    <form method="post" action="{{ route('settings.youtube-quality.store') }}" style="margin-top:14px">
        @csrf
        <p>
            <label>کیفیت اول
                <select name="quality_1" required>
                    <option value="">انتخاب کنید</option>
                    @foreach($qualityChoices as $q)
                        <option value="{{ $q }}" @selected((string) old('quality_1', $saved[0] ?? '') === (string) $q)>{{ $q }}p</option>
                    @endforeach
                </select>
            </label>
        </p>
        <p>
            <label>کیفیت دوم (اختیاری)
                <select name="quality_2">
                    <option value="">—</option>
                    @foreach($qualityChoices as $q)
                        <option value="{{ $q }}" @selected((string) old('quality_2', $saved[1] ?? '') === (string) $q)>{{ $q }}p</option>
                    @endforeach
                </select>
            </label>
        </p>
        <p>
            <label>کیفیت سوم (اختیاری)
                <select name="quality_3">
                    <option value="">—</option>
                    @foreach($qualityChoices as $q)
                        <option value="{{ $q }}" @selected((string) old('quality_3', $saved[2] ?? '') === (string) $q)>{{ $q }}p</option>
                    @endforeach
                </select>
            </label>
        </p>
        <button>ذخیره کیفیت پیش‌فرض</button>
    </form>
    @unless($usesLegacyQuality)
        <form method="post" action="{{ route('settings.youtube-quality.destroy') }}" style="margin-top:10px" onsubmit="return confirm('اولویت ذخیره‌شده پاک شود و رفتار قبلی برگردد؟')">
            @csrf @method('DELETE')
            <button class="gray">بازگشت به رفتار فعلی</button>
        </form>
    @endunless
</div>

@foreach($cookies as $platform => $info)
<div class="card">
    <h3>کوکی {{ $labels[$platform] }}</h3>
    <p><small>{{ $hints[$platform] }}</small></p>
    <table>
        <tr><th>وضعیت</th><td>
            @if($info['configured'] && $info['expired'])
                <span class="badge s-failed">منقضی شده</span>
            @elseif($info['configured'])
                <span class="badge s-sent">تنظیم شده</span>
            @else
                <span class="badge">تنظیم نشده</span>
            @endif
        </td></tr>
        <tr><th>منبع</th><td>
            @if($info['source'] === 'ui')
                ذخیره از پنل
                @if($info['env_configured'])<br><small>فایل سرور هم موجود است و به‌عنوان پشتیبان می‌ماند.</small>@endif
            @elseif($info['source'] === 'env')
                فایل تنظیم‌شده روی سرور
            @else
                —
            @endif
        </td></tr>
        <tr><th>آخرین به‌روزرسانی</th><td>{{ $info['updated_at'] ? \App\Support\Jalali::format($info['updated_at']) : '—' }}</td></tr>
        <tr><th>انقضا</th><td>
            @if($info['expires_at'])
                {{ \App\Support\Jalali::format($info['expires_at']) }}
                @if($info['expired']) <span class="badge s-failed">گذشته</span>@endif
            @elseif($info['configured'])
                <small>از فایل خوانده نشد (کوکی نشستی یا بدون تاریخ)</small>
            @else
                —
            @endif
        </td></tr>
        <tr><th>تعداد کوکی مرتبط</th><td>{{ $info['cookie_count'] ?? '—' }}</td></tr>
    </table>

    <form method="post" action="{{ route('settings.cookies.store', $platform) }}" enctype="multipart/form-data" style="margin-top:14px">
        @csrf
        <p>
            <label>بارگذاری فایل cookies.txt یا JSON<br>
                <input type="file" name="cookies_file" accept=".txt,.json,text/plain,application/json">
            </label>
        </p>
        <p>
            <label>یا محتوای فایل را اینجا بچسبانید<br>
                <textarea name="cookies_text" rows="6" style="width:100%;font-size:13px" placeholder="# Netscape HTTP Cookie File" autocomplete="off" spellcheck="false"></textarea>
            </label>
        </p>
        <button>{{ $info['ui_configured'] ? 'جایگزینی کوکی' : 'ذخیره کوکی' }}</button>
    </form>
    @if($info['ui_configured'])
        <form method="post" action="{{ route('settings.cookies.destroy', $platform) }}" style="margin-top:10px" onsubmit="return confirm('کوکی ذخیره‌شده حذف شود؟')">
            @csrf @method('DELETE')
            <button class="red">حذف کوکی پنل</button>
        </form>
    @endif
</div>
@endforeach
@endsection
