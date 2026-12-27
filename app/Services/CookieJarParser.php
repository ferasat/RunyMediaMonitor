<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/** Parse, validate and normalise browser cookie exports. Never logs cookie values. */
class CookieJarParser
{
    public const MAX_BYTES = 1_500_000;

    private const PLATFORM_DOMAINS = [
        'instagram' => ['instagram.com'],
        'youtube' => ['youtube.com', 'google.com', 'youtube-nocookie.com'],
    ];

    private const AUTH_COOKIES = [
        'instagram' => ['sessionid', 'ds_user_id'],
        'youtube' => ['SID', 'HSID', 'SSID', 'APISID', 'SAPISID', '__Secure-1PSID', '__Secure-3PSID', 'LOGIN_INFO'],
    ];

    /**
     * @return array{netscape: string, cookie_count: int, expires_at: ?CarbonInterface}
     */
    public function normalize(string $raw, string $platform): array
    {
        $raw = $this->sanitize($raw);
        $cookies = $this->parse($raw);
        if ($cookies === []) {
            throw new CookieFileException('هیچ کوکی معتبری در فایل پیدا نشد. خروجی Netscape cookies.txt یا JSON افزونه مرورگر را بفرستید.');
        }
        $relevant = array_values(array_filter($cookies, fn (array $c) => $this->domainMatches($c['domain'], $platform)));
        if ($relevant === []) {
            $need = $platform === 'instagram' ? 'instagram.com' : 'youtube.com یا google.com';
            throw new CookieFileException("این فایل کوکی مربوط به این پلتفرم نیست. باید حداقل یک کوکی برای دامنه {$need} داشته باشد.");
        }

        return [
            'netscape' => $this->toNetscape($cookies),
            'cookie_count' => count($relevant),
            'expires_at' => $this->expiry($relevant, $platform),
        ];
    }

    public function inspectFile(string $path, string $platform): ?array
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) === 0) {
            return null;
        }
        try {
            return $this->normalize((string) file_get_contents($path), $platform);
        } catch (CookieFileException) {
            return ['netscape' => '', 'cookie_count' => 0, 'expires_at' => null];
        }
    }

    /** @return list<array{domain: string, include_subdomains: bool, path: string, secure: bool, expires: int, name: string, value: string, http_only: bool}> */
    public function parse(string $raw): array
    {
        $trim = ltrim($raw);
        if ($trim !== '' && ($trim[0] === '[' || $trim[0] === '{')) {
            return $this->parseJson($trim);
        }
        if (str_contains(strtolower(substr($trim, 0, 200)), '<html') || str_contains(strtolower(substr($trim, 0, 200)), '<!doctype')) {
            throw new CookieFileException('به‌جای فایل کوکی، یک صفحه HTML دریافت شد. فایل cookies.txt را دوباره خروجی بگیرید.');
        }

        return $this->parseNetscape($raw);
    }

    protected function sanitize(string $raw): string
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new CookieFileException('حجم فایل کوکی بیش از حد مجاز است (حداکثر حدود ۱٫۵ مگابایت).');
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (trim($raw) === '') {
            throw new CookieFileException('فایل یا متن کوکی خالی است.');
        }

        return $raw;
    }

    /** @return list<array{domain: string, include_subdomains: bool, path: string, secure: bool, expires: int, name: string, value: string, http_only: bool}> */
    protected function parseNetscape(string $raw): array
    {
        $cookies = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $httpOnly = false;
            if (str_starts_with($line, '#HttpOnly_')) {
                $httpOnly = true;
                $line = substr($line, strlen('#HttpOnly_'));
            } elseif (str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split("/\t+/", $line) ?: [];
            if (count($parts) < 7) {
                $parts = preg_split('/\s+/', $line, 7) ?: [];
            }
            if (count($parts) < 7) {
                continue;
            }
            [$domain, $flag, $path, $secure, $expires, $name, $value] = $parts;
            $domain = trim($domain);
            $name = trim($name);
            if ($domain === '' || $name === '' || ! preg_match('/^[A-Za-z0-9._-]+$/', ltrim($domain, '.'))) {
                continue;
            }
            $cookies[] = [
                'domain' => $domain,
                'include_subdomains' => strtoupper(trim($flag)) === 'TRUE' || str_starts_with($domain, '.'),
                'path' => trim($path) !== '' ? trim($path) : '/',
                'secure' => strtoupper(trim($secure)) === 'TRUE',
                'expires' => max(0, (int) $expires),
                'name' => $name,
                'value' => $value,
                'http_only' => $httpOnly,
            ];
        }

        return $cookies;
    }

    /** @return list<array{domain: string, include_subdomains: bool, path: string, secure: bool, expires: int, name: string, value: string, http_only: bool}> */
    protected function parseJson(string $raw): array
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new CookieFileException('متن JSON کوکی قابل خواندن نیست.');
        }
        if (isset($data['cookies']) && is_array($data['cookies'])) {
            $data = $data['cookies'];
        }
        if (! is_array($data) || $data === [] || ! array_is_list($data)) {
            throw new CookieFileException('ساختار JSON کوکی معتبر نیست. آرایه‌ای از کوکی‌های مرورگر لازم است.');
        }
        $cookies = [];
        foreach ($data as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $domain = trim((string) ($row['domain'] ?? ''));
            if ($name === '' || $domain === '') {
                continue;
            }
            $expires = $row['expirationDate'] ?? $row['expires'] ?? $row['expiry'] ?? 0;
            $session = (bool) ($row['session'] ?? false);
            $cookies[] = [
                'domain' => $domain,
                'include_subdomains' => ! ($row['hostOnly'] ?? false) || str_starts_with($domain, '.'),
                'path' => (string) ($row['path'] ?? '/'),
                'secure' => (bool) ($row['secure'] ?? false),
                'expires' => $session ? 0 : max(0, (int) $expires),
                'name' => $name,
                'value' => (string) ($row['value'] ?? ''),
                'http_only' => (bool) ($row['httpOnly'] ?? $row['httponly'] ?? false),
            ];
        }

        return $cookies;
    }

    /** @param list<array{domain: string, include_subdomains: bool, path: string, secure: bool, expires: int, name: string, value: string, http_only: bool}> $cookies */
    public function toNetscape(array $cookies): string
    {
        $lines = ['# Netscape HTTP Cookie File', '# This file was generated by RunyMediaMonitor. Do not share it.'];
        foreach ($cookies as $c) {
            $domain = $c['domain'];
            if ($c['include_subdomains'] && ! str_starts_with($domain, '.')) {
                $domain = '.'.$domain;
            }
            $line = implode("\t", [
                $domain,
                $c['include_subdomains'] ? 'TRUE' : 'FALSE',
                $c['path'] ?: '/',
                $c['secure'] ? 'TRUE' : 'FALSE',
                (string) (int) $c['expires'],
                $c['name'],
                $c['value'],
            ]);
            $lines[] = $c['http_only'] ? '#HttpOnly_'.$line : $line;
        }

        return implode("\n", $lines)."\n";
    }

    protected function domainMatches(string $domain, string $platform): bool
    {
        $host = strtolower(ltrim($domain, '.'));
        foreach (self::PLATFORM_DOMAINS[$platform] ?? [] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{name: string, expires: int}> $cookies */
    protected function expiry(array $cookies, string $platform): ?CarbonInterface
    {
        $auth = self::AUTH_COOKIES[$platform] ?? [];
        $authExpiries = [];
        $any = [];
        foreach ($cookies as $c) {
            if (($c['expires'] ?? 0) <= 0) {
                continue;
            }
            $any[] = (int) $c['expires'];
            if (in_array($c['name'], $auth, true)) {
                $authExpiries[] = (int) $c['expires'];
            }
        }
        $ts = $authExpiries !== [] ? min($authExpiries) : ($any !== [] ? min($any) : 0);

        return $ts > 0 ? Carbon::createFromTimestamp($ts) : null;
    }
}
