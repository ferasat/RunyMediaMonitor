<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverContentJob;
use App\Jobs\SourceCheckJob;
use App\Models\Content;
use App\Models\Source;
use App\Services\YouTubeQualitySettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    public function __construct(protected YouTubeQualitySettings $qualities) {}

    public function index()
    {
        return view('dashboard', [
            'sources' => Source::monitored()->withCount('contents')->latest()->get(),
            'contents' => Content::with(['source', 'files'])->whereNot('status', 'seen')
                ->whereHas('source', fn ($q) => $q->monitored())->latest()->limit(100)->get(),
            'seenCount' => Content::where('status', 'seen')->count(),
            'qualityChoices' => $this->qualities->allowedQualities(),
            'qualitySettings' => $this->qualities,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'url' => 'required|url|max:500',
            'name' => 'nullable|string|max:255',
            'send_latest' => 'nullable|integer|min:0|max:5',
            'download_mode' => ['nullable', Rule::in(['default', 'custom', 'audio'])],
            'quality_1' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_2' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_3' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
        ]);
        $d = Source::detect($data['url']);
        if (! in_array($d['type'], ['youtube', 'instagram'])) {
            return back()->withErrors(['url' => 'فقط لینک کانال یوتیوب یا صفحه اینستاگرام پشتیبانی می‌شود.']);
        }
        $youtubePreference = null;
        if ($d['type'] === 'youtube') {
            try {
                $youtubePreference = $this->youtubePreferenceFromRequest($request);
            } catch (\InvalidArgumentException $e) {
                return back()->withInput()->withErrors(['quality_1' => $e->getMessage()]);
            }
        }
        $source = Source::firstOrCreate(['url' => $data['url']], array_merge($d, [
            'name' => ($data['name'] ?? null) ?: $d['name'],
            'is_active' => true,
            'check_interval_minutes' => 720,
        ]));
        if ($youtubePreference !== null && ($source->wasRecentlyCreated || $youtubePreference['mode'] !== 'default')) {
            $this->qualities->savePage($source, $youtubePreference['mode'], $youtubePreference['qualities']);
        }
        SourceCheckJob::dispatch($source, (int) ($data['send_latest'] ?? 0));

        return redirect('/')->with('status', "منبع «{$source->name}» اضافه شد؛ اسکن اولیه (baseline) در صف است.");
    }

    public function updateQuality(Request $request, Source $source)
    {
        if ($source->type !== 'youtube' || $source->isManual()) {
            abort(404);
        }
        $request->validate([
            'download_mode' => ['required', Rule::in(['default', 'custom', 'audio'])],
            'quality_1' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_2' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_3' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
        ]);
        try {
            $this->saveYoutubePreference($source, $request);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['quality_1' => $e->getMessage()]);
        }

        return back()->with('status', "کیفیت دانلود «{$source->name}» ذخیره شد و از دانلود بعدی همین صفحه استفاده می‌شود.");
    }

    public function check(Source $source)
    {
        SourceCheckJob::dispatch($source);

        return back()->with('status', "بررسی «{$source->name}» در صف قرار گرفت.");
    }

    public function toggle(Source $source)
    {
        $source->update(['is_active' => ! $source->is_active]);

        return back();
    }

    public function destroy(Source $source)
    {
        $source->delete();

        return back()->with('status', 'منبع حذف شد.');
    }

    public function send(Content $content)
    {
        $content->update(['status' => 'pending', 'attempts' => 0]);
        DeliverContentJob::dispatch($content);

        return back()->with('status', 'ارسال مجدد در صف قرار گرفت.');
    }

    protected function saveYoutubePreference(Source $source, Request $request): void
    {
        $preference = $this->youtubePreferenceFromRequest($request);
        $this->qualities->savePage($source, $preference['mode'], $preference['qualities']);
    }

    /** @return array{mode: string, qualities: list<int>} */
    protected function youtubePreferenceFromRequest(Request $request): array
    {
        $mode = (string) $request->input('download_mode', 'default');
        $mode = $mode !== '' ? $mode : 'default';
        $qualities = $this->qualities->qualitiesFromInput(
            $request->input('quality_1'),
            $request->input('quality_2'),
            $request->input('quality_3'),
        );
        if ($mode === 'custom' && $qualities === []) {
            throw new \InvalidArgumentException('برای کیفیت سفارشی حداقل کیفیت اول را انتخاب کنید.');
        }

        return ['mode' => $mode, 'qualities' => $qualities];
    }
}
