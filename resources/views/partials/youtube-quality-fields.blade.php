@php
    $mode = $mode ?? 'default';
    $qualities = $qualities ?? [];
    $prefix = $prefix ?? '';
    $customOption = $customOption ?? 'کیفیت سفارشی این صفحه';
@endphp
<div class="yt-quality-fields" style="margin-top:8px;max-width:100%">
    <label>کیفیت دانلود یوتیوب
        <select name="{{ $prefix }}download_mode" class="yt-quality-mode">
            <option value="default" @selected($mode === 'default')>پیش‌فرض تنظیمات</option>
            <option value="custom" @selected($mode === 'custom')>{{ $customOption }}</option>
            <option value="audio" @selected($mode === 'audio')>فقط صدا</option>
        </select>
    </label>
    <div class="yt-quality-custom" style="{{ $mode === 'custom' ? '' : 'display:none;' }} margin-top:8px">
        <label>اول
            <select name="{{ $prefix }}quality_1">
                <option value="">انتخاب کنید</option>
                @foreach($qualityChoices as $q)
                    <option value="{{ $q }}" @selected((string) ($qualities[0] ?? '') === (string) $q)>{{ $q }}p</option>
                @endforeach
            </select>
        </label>
        <label>دوم (اختیاری)
            <select name="{{ $prefix }}quality_2">
                <option value="">—</option>
                @foreach($qualityChoices as $q)
                    <option value="{{ $q }}" @selected((string) ($qualities[1] ?? '') === (string) $q)>{{ $q }}p</option>
                @endforeach
            </select>
        </label>
        <label>سوم (اختیاری)
            <select name="{{ $prefix }}quality_3">
                <option value="">—</option>
                @foreach($qualityChoices as $q)
                    <option value="{{ $q }}" @selected((string) ($qualities[2] ?? '') === (string) $q)>{{ $q }}p</option>
                @endforeach
            </select>
        </label>
        <br><small>اگر هیچ‌کدام از کیفیت‌های انتخابی موجود نباشد، دانلود شکست نمی‌خورد: نزدیک‌ترین کیفیت پایین‌تر ترجیح داده می‌شود و اگر پایین‌تری نبود کیفیت بالاتر گرفته می‌شود. شورت عمودی با ضلع کوچک‌تر سنجیده می‌شود و صدا همراه تصویر می‌ماند.</small>
    </div>
    <div class="yt-quality-audio" style="{{ $mode === 'audio' ? '' : 'display:none;' }} margin-top:8px">
        <small>فقط ترک صدا در قالب قابل‌پخش مثل m4a گرفته می‌شود.</small>
    </div>
</div>
