<?php

namespace App\Http\Controllers;

use App\Models\Content;
use App\Models\Source;
use App\Services\ManualDownloads;
use App\Services\YouTubeQualitySettings;
use App\Support\MediaLink;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ManualDownloadController extends Controller
{
    public function __construct(
        protected YouTubeQualitySettings $qualities,
        protected ManualDownloads $manual,
    ) {}

    public function index()
    {
        $items = Content::with(['source', 'files', 'downloadRequests.member'])
            ->whereHas('source', fn ($q) => $q->where('url', 'like', Source::MANUAL_URL_PREFIX.'%'))
            ->latest('updated_at')->paginate(30);
        $busy = $items->getCollection()->contains(fn ($c) => in_array($c->status, ['pending', 'downloading', 'downloaded']));

        return view('manual', [
            'items' => $items,
            'busy' => $busy,
            'qualitySummary' => $this->qualities->manualSummary(),
            'qualityChoices' => $this->qualities->allowedQualities(),
            'qualitySettings' => $this->qualities,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'url' => 'required|string|max:500',
            'download_mode' => ['nullable', Rule::in(['default', 'custom', 'audio'])],
            'quality_1' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_2' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
            'quality_3' => ['nullable', 'integer', Rule::in($this->qualities->allowedQualities())],
        ]);
        $link = MediaLink::parse($request->input('url'));
        if (! $link) {
            return back()->withInput()->withErrors(['url' => 'لینک معتبر نیست. فقط لینک ویدیو/شورت یوتیوب (youtube.com / youtu.be) یا پست/ریلز اینستاگرام (instagram.com) پذیرفته می‌شود.']);
        }

        $youtubeQuality = null;
        if ($link->platform === 'youtube') {
            try {
                $youtubeQuality = $this->youtubePreferenceFromRequest($request);
            } catch (\InvalidArgumentException $e) {
                return back()->withInput()->withErrors(['quality_1' => $e->getMessage()]);
            }
        }

        [$content, $busy] = $this->manual->queue($link, 'panel', $youtubeQuality);
        if ($busy) {
            return redirect('/manual')->with('status', "این لینک هم‌اکنون در صف/در حال پردازش است (#{$content->id}).");
        }

        return redirect('/manual')->with('status', "لینک در صف دانلود قرار گرفت (#{$content->id}).");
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

        return $this->qualities->normalizePreference($mode, $qualities);
    }
}
