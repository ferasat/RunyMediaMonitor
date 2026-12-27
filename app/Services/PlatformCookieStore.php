<?php

namespace App\Services;

use App\Models\PlatformCookie;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\File;

/**
 * UI-managed platform cookies, encrypted at rest, with env file paths as fallback.
 * Cookie values are never returned to callers that render HTML or logs.
 */
class PlatformCookieStore
{
    public const PLATFORMS = ['instagram', 'youtube'];

    public function __construct(protected CookieJarParser $parser) {}

    public function isPlatform(string $platform): bool
    {
        return in_array($platform, self::PLATFORMS, true);
    }

    /** @return array<string, array<string, mixed>> */
    public function statuses(): array
    {
        $out = [];
        foreach (self::PLATFORMS as $platform) {
            $out[$platform] = $this->status($platform);
        }

        return $out;
    }

    /** @return array{platform: string, configured: bool, source: ?string, updated_at: ?CarbonInterface, expires_at: ?CarbonInterface, expired: bool, cookie_count: ?int, env_configured: bool, ui_configured: bool} */
    public function status(string $platform): array
    {
        $this->assertPlatform($platform);
        $row = PlatformCookie::query()->where('platform', $platform)->first();
        $envPath = $this->envPath($platform);
        $envConfigured = $envPath && is_file($envPath) && filesize($envPath) > 0;

        if ($row) {
            $expires = $row->expires_at;

            return [
                'platform' => $platform,
                'configured' => true,
                'source' => 'ui',
                'updated_at' => $row->updated_at,
                'expires_at' => $expires,
                'expired' => $expires ? $expires->isPast() : false,
                'cookie_count' => $row->cookie_count,
                'env_configured' => $envConfigured,
                'ui_configured' => true,
            ];
        }

        $expires = null;
        $count = null;
        $updated = null;
        if ($envConfigured) {
            $inspected = $this->parser->inspectFile($envPath, $platform);
            $expires = $inspected['expires_at'] ?? null;
            $count = $inspected['cookie_count'] ?? null;
            $mtime = @filemtime($envPath);
            $updated = $mtime ? Carbon::createFromTimestamp($mtime) : null;
        }

        return [
            'platform' => $platform,
            'configured' => (bool) $envConfigured,
            'source' => $envConfigured ? 'env' : null,
            'updated_at' => $updated,
            'expires_at' => $expires,
            'expired' => $expires ? $expires->isPast() : false,
            'cookie_count' => $count,
            'env_configured' => $envConfigured,
            'ui_configured' => false,
        ];
    }

    public function save(string $platform, string $raw, ?string $filename = null): PlatformCookie
    {
        $this->assertPlatform($platform);
        $parsed = $this->parser->normalize($raw, $platform);
        $row = PlatformCookie::query()->updateOrCreate(
            ['platform' => $platform],
            [
                'payload' => $parsed['netscape'],
                'cookie_count' => $parsed['cookie_count'],
                'expires_at' => $parsed['expires_at'],
                'original_filename' => $filename ? mb_substr($filename, 0, 180) : null,
            ]
        );
        $this->writeRuntimeFile($platform, $parsed['netscape']);

        return $row;
    }

    public function remove(string $platform): void
    {
        $this->assertPlatform($platform);
        PlatformCookie::query()->where('platform', $platform)->delete();
        $path = $this->runtimePath($platform);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Path the download worker should use: UI cookies if saved, otherwise the env file. */
    public function workerPath(string $platform): ?string
    {
        $this->assertPlatform($platform);
        $row = PlatformCookie::query()->where('platform', $platform)->first();
        if ($row) {
            $path = $this->runtimePath($platform);
            if (! is_file($path) || filesize($path) === 0) {
                $this->writeRuntimeFile($platform, (string) $row->payload);
            }

            return $path;
        }

        return $this->envPath($platform);
    }

    /** @return array<string, string> */
    public function workerEnv(): array
    {
        $env = array_filter(config('rmm.worker.env') ?? [], fn ($v) => $v !== null && $v !== '');
        foreach (['instagram' => 'RMM_IG_COOKIES', 'youtube' => 'RMM_YT_COOKIES'] as $platform => $key) {
            $path = $this->workerPath($platform);
            if ($path) {
                $env[$key] = $path;
            } else {
                unset($env[$key]);
            }
        }

        return $env;
    }

    public function runtimeDir(): string
    {
        return rtrim((string) config('rmm.cookies_dir'), '/');
    }

    public function runtimePath(string $platform): string
    {
        return $this->runtimeDir().'/'.$platform.'.runtime.txt';
    }

    protected function envPath(string $platform): ?string
    {
        $key = $platform === 'instagram' ? 'RMM_IG_COOKIES' : 'RMM_YT_COOKIES';
        $path = config('rmm.worker.env.'.$key);

        return is_string($path) && $path !== '' ? $path : null;
    }

    protected function writeRuntimeFile(string $platform, #[\SensitiveParameter] string $netscape): void
    {
        $dir = $this->runtimeDir();
        File::ensureDirectoryExists($dir, 0700);
        @chmod($dir, 0700);
        $path = $this->runtimePath($platform);
        $tmp = $path.'.tmp';
        $old = umask(0077);
        try {
            if (file_put_contents($tmp, $netscape, LOCK_EX) === false) {
                throw new CookieFileException('نوشتن فایل کوکی روی سرور ممکن نشد.');
            }
            @chmod($tmp, 0600);
            if (! rename($tmp, $path)) {
                @unlink($tmp);
                throw new CookieFileException('ذخیره فایل کوکی روی سرور ممکن نشد.');
            }
            @chmod($path, 0600);
        } finally {
            umask($old);
        }
    }

    protected function assertPlatform(string $platform): void
    {
        if (! $this->isPlatform($platform)) {
            throw new CookieFileException('پلتفرم پشتیبانی نمی‌شود.');
        }
    }
}
