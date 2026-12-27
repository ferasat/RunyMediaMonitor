<?php

namespace App\Http\Controllers;

use App\Services\CookieFileException;
use App\Services\CookieJarParser;
use App\Services\PlatformCookieStore;
use App\Services\YouTubeQualitySettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(
        protected PlatformCookieStore $cookies,
        protected YouTubeQualitySettings $qualities,
    ) {}

    public function index()
    {
        return view('settings', [
            'cookies' => $this->cookies->statuses(),
            'qualityChoices' => $this->qualities->allowedQualities(),
            'globalQualities' => $this->qualities->globalQualities(),
            'qualitySummary' => $this->qualities->globalSummary(),
            'usesLegacyQuality' => $this->qualities->usesLegacyGlobal(),
        ]);
    }

    public function storeYoutubeQuality(Request $request)
    {
        $allowed = $this->qualities->allowedQualities();
        $data = $request->validate([
            'quality_1' => ['required', 'integer', Rule::in($allowed)],
            'quality_2' => ['nullable', 'integer', Rule::in($allowed), 'different:quality_1'],
            'quality_3' => ['nullable', 'integer', Rule::in($allowed), 'different:quality_1', 'different:quality_2'],
        ], [
            'quality_1.required' => 'کیفیت اول را انتخاب کنید.',
            'quality_1.in' => 'کیفیت اول معتبر نیست.',
            'quality_2.in' => 'کیفیت دوم معتبر نیست.',
            'quality_3.in' => 'کیفیت سوم معتبر نیست.',
            'quality_2.different' => 'کیفیت‌ها نباید تکراری باشند.',
            'quality_3.different' => 'کیفیت‌ها نباید تکراری باشند.',
        ]);
        $this->qualities->saveGlobal($this->qualities->qualitiesFromInput(
            $data['quality_1'] ?? null,
            $data['quality_2'] ?? null,
            $data['quality_3'] ?? null,
        ));

        return redirect()->route('settings')->with('status', 'کیفیت پیش‌فرض دانلود یوتیوب ذخیره شد و از دانلود بعدی استفاده می‌شود.');
    }

    public function destroyYoutubeQuality()
    {
        $this->qualities->clearGlobal();

        return redirect()->route('settings')->with('status', 'کیفیت پیش‌فرض پاک شد و رفتار قبلی دانلود دوباره استفاده می‌شود.');
    }

    public function storeCookies(Request $request, string $platform)
    {
        if (! $this->cookies->isPlatform($platform)) {
            abort(404);
        }
        $request->validate([
            'cookies_file' => 'nullable|file|max:1536',
            'cookies_text' => 'nullable|string|max:'.CookieJarParser::MAX_BYTES,
        ]);
        $raw = '';
        $filename = null;
        if ($request->hasFile('cookies_file')) {
            $file = $request->file('cookies_file');
            $raw = (string) file_get_contents($file->getRealPath());
            $filename = $file->getClientOriginalName();
        } else {
            $raw = (string) $request->input('cookies_text', '');
        }
        try {
            $this->cookies->save($platform, $raw, $filename);
        } catch (CookieFileException $e) {
            return back()->withErrors(['cookies' => $e->getMessage()]);
        }
        $label = $platform === 'instagram' ? 'اینستاگرام' : 'یوتیوب';

        return redirect()->route('settings')->with('status', "کوکی {$label} ذخیره شد و از دانلود بعدی استفاده می‌شود.");
    }

    public function destroyCookies(string $platform)
    {
        if (! $this->cookies->isPlatform($platform)) {
            abort(404);
        }
        $this->cookies->remove($platform);
        $label = $platform === 'instagram' ? 'اینستاگرام' : 'یوتیوب';
        $fallback = $this->cookies->status($platform)['source'] === 'env'
            ? ' فایل تنظیم‌شده روی سرور دوباره به‌عنوان پشتیبان استفاده می‌شود.'
            : '';

        return redirect()->route('settings')->with('status', "کوکی ذخیره‌شده {$label} حذف شد.".$fallback);
    }
}
