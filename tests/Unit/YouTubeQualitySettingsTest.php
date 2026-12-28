<?php

namespace Tests\Unit;

use App\Models\Content;
use App\Models\Source;
use App\Services\YouTubeQualitySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class YouTubeQualitySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_audio_overrides_saved_global_qualities(): void
    {
        $settings = app(YouTubeQualitySettings::class);
        $settings->saveGlobal([1080, 720, 480]);
        $source = Source::create([
            'type' => 'youtube',
            'name' => 'A',
            'url' => 'https://www.youtube.com/@a',
            'media_settings' => ['download_mode' => 'audio'],
        ]);

        $this->assertSame('audio', $settings->forSource($source)['mode']);
        $this->assertSame('page', $settings->forSource($source)['origin']);
    }

    public function test_normalize_qualities_drops_empty_invalid_and_duplicate_values(): void
    {
        $settings = app(YouTubeQualitySettings::class);

        $this->assertSame([1080, 480], $settings->qualitiesFromInput(1080, '', 480));
        $this->assertSame([720], $settings->normalizeQualities([720, 720, 999, null]));
    }

    public function test_manual_content_custom_quality_overrides_the_global_default(): void
    {
        $settings = app(YouTubeQualitySettings::class);
        $settings->saveGlobal([1080, 720]);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id,
            'external_id' => 'abc12345678',
            'canonical_url' => 'https://www.youtube.com/watch?v=abc12345678',
            'status' => 'pending',
            'metadata' => ['youtube_quality' => ['mode' => 'custom', 'qualities' => [360]]],
        ]);

        $this->assertSame(
            ['mode' => 'qualities', 'qualities' => [360], 'origin' => 'manual'],
            $settings->forContent($content->fresh('source'))
        );
        $this->assertSame('360p', $settings->contentLabel($content->fresh('source')));
    }

    public function test_manual_content_without_a_stored_preference_uses_the_global_default(): void
    {
        $settings = app(YouTubeQualitySettings::class);
        $settings->saveGlobal([720]);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id,
            'external_id' => 'abc12345678',
            'canonical_url' => 'https://www.youtube.com/watch?v=abc12345678',
            'status' => 'pending',
        ]);

        $this->assertSame(
            ['mode' => 'qualities', 'qualities' => [720], 'origin' => 'global'],
            $settings->forContent($content->fresh('source'))
        );
        $this->assertSame('پیش‌فرض', $settings->contentLabel($content->fresh('source')));
    }
}
