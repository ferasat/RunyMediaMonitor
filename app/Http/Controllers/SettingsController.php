<?php

namespace App\Http\Controllers;

use App\Services\CookieFileException;
use App\Services\CookieJarParser;
use App\Services\PlatformCookieStore;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function __construct(protected PlatformCookieStore $cookies) {}

    public function index()
    {
        return view('settings', [
            'cookies' => $this->cookies->statuses(),
        ]);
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
