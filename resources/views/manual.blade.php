@extends('layouts.app')
@if($busy)
    @push('head')<meta http-equiv="refresh" content="10">@endpush
@endif
@section('content')
@php
    $oldUrl = (string) old('url', '');
    $showYoutubeQuality = (bool) preg_match('~(youtube\.com|youtu\.be)~i', $oldUrl);
    $qualityMode = old('download_mode', 'default');
    $qualityValues = array_values(array_filter([old('quality_1'), old('quality_2'), old('quality_3')], fn ($v) => $v !== null && $v !== ''));
@endphp
<div class="card">
    <h3>دانلود با لینک</h3>
    <form method="post" action="/manual" id="manual-download-form">
        @csrf
        <input type="url" name="url" id="manual-url" value="{{ old('url') }}" required style="width:100%;max-width:720px"
               placeholder="لینک ویدیو/شورت یوتیوب یا پست/ریلز اینستاگرام">
        <div id="manual-youtube-quality" style="{{ $showYoutubeQuality ? '' : 'display:none;' }}">
            @include('partials.youtube-quality-fields', [
                'qualityChoices' => $qualityChoices,
                'mode' => $qualityMode,
                'qualities' => $qualityValues,
                'customOption' => 'کیفیت سفارشی این دانلود',
            ])
        </div>
        <p style="margin-top:10px"><button>دانلود و ارسال به بله</button></p>
    </form>
    <small>{{ $qualitySummary }} فایل تا {{ config('rmm.bale.max_upload_mb') }} مگابایت خودِ فایل + لینک، بزرگ‌تر فقط لینک. لینک‌ها {{ config('rmm.link_days') }} روز معتبرند. درخواست‌ها در صف و یکی‌یکی انجام می‌شوند. برای لینک یوتیوب می‌توانید کیفیت همین دانلود را مشخص کنید.</small>
</div>
<div class="card">
    <h3>تاریخچه دانلودهای دستی</h3>
    @if($busy)<small>⏳ در حال پردازش… صفحه هر ۱۰ ثانیه به‌روز می‌شود.</small>@endif
    <div style="overflow-x:auto">
    <table>
        <tr><th>#</th><th>پلتفرم</th><th>کیفیت</th><th>درخواست‌کننده</th><th>لینک / عنوان</th><th>وضعیت</th><th>فایل‌ها (لینک دانلود)</th><th>زمان</th><th></th></tr>
        @foreach($items as $c)
        @php
            $labels = ['pending' => 'در صف', 'downloading' => 'در حال دانلود', 'downloaded' => 'در حال ارسال', 'sent' => 'ارسال شد', 'failed' => 'ناموفق', 'expired' => 'منقضی'];
        @endphp
        <tr>
            <td>{{ $c->id }}</td>
            <td>{{ $c->source->type }}{{ $c->is_short ? ' (Shorts)' : '' }}</td>
            <td><small>{{ $qualitySettings->contentLabel($c) }}</small></td>
            <td>
                @forelse($c->downloadRequests as $req)
                    <small>{{ $req->member?->displayName() ?? ($req->via === 'panel' ? 'پنل مدیر' : $req->chat_id) }}</small><br>
                @empty
                    <small>—</small>
                @endforelse
            </td>
            <td><a href="{{ $c->canonical_url }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit($c->title ?: $c->body ?: $c->canonical_url, 80) }}</a>
                @if($c->status === 'failed' && $c->error_message)<br><small style="color:#b91c1c">{{ \Illuminate\Support\Str::limit($c->error_message, 220) }}</small>@endif</td>
            <td><span class="badge s-{{ $c->status }}">{{ $labels[$c->status] ?? $c->status }}</span></td>
            <td>
                @forelse($c->files as $f)
                    @if($f->isAvailable())
                        <a href="{{ $f->downloadUrl() }}">⬇️ {{ $f->kind }} {{ $f->sizeMb() }}MB</a>
                        <small>{{ $f->delivery === 'link' ? '(در بله فقط لینک)' : ($f->delivery ? '(فایل + لینک در بله)' : '') }}</small>
                        @if($f->kind === 'audio')
                            <br><audio controls preload="none" src="{{ $f->downloadUrl() }}" style="max-width:220px;margin-top:4px"></audio>
                        @endif
                    @else
                        <small>{{ $f->kind }} (منقضی)</small>
                    @endif
                    <br>
                @empty
                    <small>—</small>
                @endforelse
            </td>
            <td><small>{{ $c->updated_at?->timezone(config('rmm.timezone'))->format('Y-m-d H:i') }}</small></td>
            <td><form method="post" action="/contents/{{ $c->id }}/send" class="inline">@csrf <button class="gray">دوباره</button></form></td>
        </tr>
        @endforeach
    </table>
    </div>
    {{ $items->links() }}
</div>
<script>
(function () {
    var urlInput = document.getElementById('manual-url');
    var qualityBox = document.getElementById('manual-youtube-quality');
    function isYoutube(url) {
        return /(?:youtube\.com|youtu\.be)/i.test(url || '');
    }
    function syncQualityVisibility() {
        qualityBox.style.display = isYoutube(urlInput.value) ? '' : 'none';
    }
    urlInput.addEventListener('input', syncQualityVisibility);
    urlInput.addEventListener('change', syncQualityVisibility);
    syncQualityVisibility();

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
})();
</script>
@endsection
