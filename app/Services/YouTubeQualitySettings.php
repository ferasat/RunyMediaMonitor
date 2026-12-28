<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Content;
use App\Models\Source;

/**
 * Global and per-page YouTube download preferences.
 *
 * Until a global preference is saved, downloads keep the legacy max-resolution
 * behavior from config('rmm.max_resolution'). A monitored page can follow that
 * default, set its own ordered qualities, or request audio only.
 */
class YouTubeQualitySettings
{
    public const QUALITIES = [2160, 1440, 1080, 720, 480, 360, 240, 144];

    public const GLOBAL_KEY = 'youtube_download_quality';

    public const MODE_DEFAULT = 'default';

    public const MODE_CUSTOM = 'custom';

    public const MODE_AUDIO = 'audio';

    /** @return list<int> */
    public function allowedQualities(): array
    {
        return self::QUALITIES;
    }

    public function isAllowedQuality(mixed $quality): bool
    {
        return in_array((int) $quality, self::QUALITIES, true);
    }

    /**
     * Saved global ordered qualities, or null when the legacy behavior is still in use.
     *
     * @return list<int>|null
     */
    public function globalQualities(): ?array
    {
        $raw = AppSetting::getValue(self::GLOBAL_KEY);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }
        $qualities = $this->normalizeQualities($decoded['qualities'] ?? $decoded);

        return $qualities === [] ? null : $qualities;
    }

    public function usesLegacyGlobal(): bool
    {
        return $this->globalQualities() === null;
    }

    /** @param  list<int|string|null>  $qualities */
    public function saveGlobal(array $qualities): void
    {
        $normalized = $this->normalizeQualities($qualities);
        if ($normalized === []) {
            throw new \InvalidArgumentException('حداقل کیفیت اول باید انتخاب شود.');
        }
        AppSetting::putValue(self::GLOBAL_KEY, json_encode(['qualities' => $normalized], JSON_UNESCAPED_UNICODE));
    }

    public function clearGlobal(): void
    {
        AppSetting::forgetKey(self::GLOBAL_KEY);
    }

    /**
     * Effective download instruction for a source (monitored page or manual bucket).
     *
     * @return array{mode: 'legacy'|'qualities'|'audio', qualities: list<int>, origin: 'legacy'|'global'|'page'}
     */
    public function forSource(?Source $source): array
    {
        if ($source && $source->type === 'youtube' && ! $source->isManual()) {
            $page = $this->pagePreference($source);
            if ($page['mode'] === self::MODE_AUDIO) {
                return ['mode' => 'audio', 'qualities' => [], 'origin' => 'page'];
            }
            if ($page['mode'] === self::MODE_CUSTOM && $page['qualities'] !== []) {
                return ['mode' => 'qualities', 'qualities' => $page['qualities'], 'origin' => 'page'];
            }
        }

        $global = $this->globalQualities();
        if ($global !== null) {
            return ['mode' => 'qualities', 'qualities' => $global, 'origin' => 'global'];
        }

        return ['mode' => 'legacy', 'qualities' => [], 'origin' => 'legacy'];
    }

    /**
     * Effective download instruction for a content row, including a per-request
     * manual YouTube preference stored on the content metadata.
     *
     * @return array{mode: 'legacy'|'qualities'|'audio', qualities: list<int>, origin: 'legacy'|'global'|'page'|'manual'}
     */
    public function forContent(Content $content): array
    {
        $source = $content->source;
        if ($source && $source->type === 'youtube' && $source->isManual()) {
            $preference = $this->contentPreference($content);
            if ($preference['mode'] === self::MODE_AUDIO) {
                return ['mode' => 'audio', 'qualities' => [], 'origin' => 'manual'];
            }
            if ($preference['mode'] === self::MODE_CUSTOM && $preference['qualities'] !== []) {
                return ['mode' => 'qualities', 'qualities' => $preference['qualities'], 'origin' => 'manual'];
            }
        }

        return $this->forSource($source);
    }

    /**
     * Stored per-download preference for a manual YouTube item.
     *
     * @return array{mode: string, qualities: list<int>}
     */
    public function contentPreference(?Content $content): array
    {
        $settings = is_array($content?->metadata['youtube_quality'] ?? null)
            ? $content->metadata['youtube_quality']
            : [];

        return $this->normalizePreference($settings['mode'] ?? self::MODE_DEFAULT, $settings['qualities'] ?? []);
    }

    /**
     * @param  array{mode?: mixed, qualities?: mixed}|null  $preference
     * @return array{mode: string, qualities: list<int>}
     */
    public function normalizePreference(mixed $mode, mixed $qualities = []): array
    {
        $mode = is_string($mode) && $mode !== '' ? $mode : self::MODE_DEFAULT;
        if (! in_array($mode, [self::MODE_DEFAULT, self::MODE_CUSTOM, self::MODE_AUDIO], true)) {
            $mode = self::MODE_DEFAULT;
        }
        $normalized = $this->normalizeQualities($qualities);
        if ($mode === self::MODE_CUSTOM && $normalized === []) {
            $mode = self::MODE_DEFAULT;
        }
        if ($mode !== self::MODE_CUSTOM) {
            $normalized = [];
        }

        return ['mode' => $mode, 'qualities' => $normalized];
    }

    /**
     * @param  array{mode?: mixed, qualities?: mixed}  $left
     * @param  array{mode?: mixed, qualities?: mixed}  $right
     */
    public function preferencesMatch(array $left, array $right): bool
    {
        $a = $this->normalizePreference($left['mode'] ?? self::MODE_DEFAULT, $left['qualities'] ?? []);
        $b = $this->normalizePreference($right['mode'] ?? self::MODE_DEFAULT, $right['qualities'] ?? []);

        return $a['mode'] === $b['mode'] && $a['qualities'] === $b['qualities'];
    }

    public function contentLabel(Content $content): string
    {
        if ($content->source?->type !== 'youtube') {
            return '—';
        }
        $preference = $this->contentPreference($content);
        if ($preference['mode'] === self::MODE_AUDIO) {
            return 'فقط صدا';
        }
        if ($preference['mode'] === self::MODE_CUSTOM) {
            return $this->formatQualities($preference['qualities']);
        }

        return 'پیش‌فرض';
    }

    /**
     * @return array{mode: string, qualities: list<int>}
     */
    public function pagePreference(Source $source): array
    {
        $settings = is_array($source->media_settings) ? $source->media_settings : [];
        $mode = (string) ($settings['download_mode'] ?? self::MODE_DEFAULT);
        if (! in_array($mode, [self::MODE_DEFAULT, self::MODE_CUSTOM, self::MODE_AUDIO], true)) {
            $mode = self::MODE_DEFAULT;
        }
        $qualities = $this->normalizeQualities($settings['qualities'] ?? []);
        if ($mode === self::MODE_CUSTOM && $qualities === []) {
            $mode = self::MODE_DEFAULT;
        }

        return ['mode' => $mode, 'qualities' => $qualities];
    }

    /** @param  list<int|string|null>  $qualities */
    public function savePage(Source $source, string $mode, array $qualities = []): void
    {
        if ($source->type !== 'youtube' || $source->isManual()) {
            return;
        }
        if (! in_array($mode, [self::MODE_DEFAULT, self::MODE_CUSTOM, self::MODE_AUDIO], true)) {
            throw new \InvalidArgumentException('حالت کیفیت نامعتبر است.');
        }
        $normalized = $this->normalizeQualities($qualities);
        if ($mode === self::MODE_CUSTOM && $normalized === []) {
            throw new \InvalidArgumentException('برای کیفیت سفارشی حداقل کیفیت اول را انتخاب کنید.');
        }
        $settings = is_array($source->media_settings) ? $source->media_settings : [];
        if ($mode === self::MODE_DEFAULT) {
            unset($settings['download_mode'], $settings['qualities']);
        } else {
            $settings['download_mode'] = $mode;
            $settings['qualities'] = $mode === self::MODE_CUSTOM ? $normalized : [];
        }
        $source->update(['media_settings' => $settings === [] ? null : $settings]);
    }

    public function pageLabel(Source $source): string
    {
        if ($source->type !== 'youtube' || $source->isManual()) {
            return '—';
        }
        $page = $this->pagePreference($source);
        if ($page['mode'] === self::MODE_AUDIO) {
            return 'فقط صدا';
        }
        if ($page['mode'] === self::MODE_CUSTOM) {
            return 'سفارشی: '.$this->formatQualities($page['qualities']);
        }
        if ($this->usesLegacyGlobal()) {
            return 'پیش‌فرض تنظیمات (رفتار فعلی تا '.config('rmm.max_resolution').'p)';
        }

        return 'پیش‌فرض تنظیمات ('.$this->formatQualities($this->globalQualities() ?? []).')';
    }

    public function globalSummary(): string
    {
        if ($this->usesLegacyGlobal()) {
            $max = (int) config('rmm.max_resolution');

            return "رفتار فعلی در حال استفاده است: ترجیح کیفیت تا {$max}p، سپس کیفیت پایین‌تر، و در آخر بهترین فایل موجود.";
        }

        return 'اولویت ذخیره‌شده: '.$this->formatQualities($this->globalQualities() ?? []).'؛ اگر هیچ‌کدام نبود نزدیک‌ترین کیفیت پایین‌تر و بعد بالاتر.';
    }

    public function manualSummary(): string
    {
        $global = $this->globalQualities();
        if ($global === null) {
            $max = (int) config('rmm.max_resolution');

            return "کیفیت: {$max} ← پایین‌تر تا بهترین موجود.";
        }

        return 'کیفیت پیش‌فرض: '.$this->formatQualities($global).' ← نزدیک‌ترین پایین‌تر ← بالاتر.';
    }

    /** @param  list<int>  $qualities */
    public function formatQualities(array $qualities): string
    {
        return implode(' ← ', array_map(fn (int $q) => $q.'p', $qualities));
    }

    /**
     * @return list<int>
     */
    public function normalizeQualities(mixed $qualities): array
    {
        if (! is_array($qualities)) {
            return [];
        }
        $out = [];
        foreach ($qualities as $quality) {
            if ($quality === null || $quality === '') {
                continue;
            }
            $value = (int) $quality;
            if (! $this->isAllowedQuality($value) || in_array($value, $out, true)) {
                continue;
            }
            $out[] = $value;
        }

        return array_values($out);
    }

    /**
     * Parse the three form fields into an ordered list. Empty later slots are allowed.
     *
     * @return list<int>
     */
    public function qualitiesFromInput(mixed $first, mixed $second, mixed $third): array
    {
        return $this->normalizeQualities([$first, $second, $third]);
    }
}
