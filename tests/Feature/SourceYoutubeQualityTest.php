<?php

namespace Tests\Feature;

use App\Models\Content;
use App\Models\Source;
use App\Models\User;
use App\Services\ContentDelivery;
use App\Services\MediaWorker;
use App\Services\YouTubeQualitySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SourceYoutubeQualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_youtube_page_defaults_to_global_quality_and_lists_it(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/sources', [
            'url' => 'https://www.youtube.com/@TED',
            'download_mode' => 'default',
        ])->assertRedirect('/');

        $source = Source::where('url', 'https://www.youtube.com/@TED')->first();
        $this->assertNotNull($source);
        $this->assertSame('default', app(YouTubeQualitySettings::class)->pagePreference($source)['mode']);
        $this->get('/')->assertOk()->assertSee('پیش‌فرض تنظیمات');
    }

    public function test_custom_page_quality_overrides_global_default_including_retries(): void
    {
        Queue::fake();
        app(YouTubeQualitySettings::class)->saveGlobal([1080, 720]);
        $this->actingAs(User::factory()->create());
        $this->post('/sources', [
            'url' => 'https://www.youtube.com/@low',
            'download_mode' => 'custom',
            'quality_1' => 360,
        ])->assertRedirect('/');
        $source = Source::where('url', 'https://www.youtube.com/@low')->first();

        $this->assertSame([360], app(YouTubeQualitySettings::class)->pagePreference($source)['qualities']);
        $this->assertSame(
            ['mode' => 'qualities', 'qualities' => [360], 'origin' => 'page'],
            app(YouTubeQualitySettings::class)->forSource($source)
        );
        $this->get('/')->assertOk()->assertSee('سفارشی: 360p');

        $seen = [];
        $this->app->instance(MediaWorker::class, new class($seen) extends MediaWorker
        {
            public function __construct(public array &$seen) {}

            public function download(string $platform, string $url, string $outDir, ?array $youtube = null): array
            {
                $this->seen[] = $youtube;
                $path = $outDir.'/v.mp4';
                file_put_contents($path, 'video');

                return ['ok' => true, 'title' => 'V', 'files' => [[
                    'path' => $path, 'name' => 'v.mp4', 'size' => 5, 'kind' => 'video',
                ]]];
            }
        });
        $root = sys_get_temp_dir().'/rmm-pageq-'.uniqid();
        mkdir($root, 0777, true);
        config(['rmm.media_root' => $root, 'rmm.min_free_gb' => 0, 'rmm.bale.token' => 'T', 'rmm.bale.token_file' => null, 'rmm.bale.chat_id' => '1']);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $content = Content::create([
            'source_id' => $source->id,
            'external_id' => 'v1',
            'canonical_url' => 'https://www.youtube.com/watch?v=v1',
            'status' => 'failed',
            'attempts' => 1,
        ]);

        app(ContentDelivery::class)->deliver($content->fresh('source'));
        $content->refresh();
        $content->files()->delete();
        $content->update(['status' => 'failed']);
        app(ContentDelivery::class)->deliver($content->fresh('source'));

        $this->assertCount(2, $seen);
        $this->assertSame([360], $seen[0]['qualities']);
        $this->assertSame('page', $seen[0]['origin']);
        $this->assertSame([360], $seen[1]['qualities']);
    }

    public function test_existing_page_without_media_settings_keeps_working_on_the_global_default(): void
    {
        $source = Source::create(['type' => 'youtube', 'name' => 'Old', 'url' => 'https://www.youtube.com/@old']);

        $this->assertNull($source->media_settings);
        $this->assertSame(
            ['mode' => 'legacy', 'qualities' => [], 'origin' => 'legacy'],
            app(YouTubeQualitySettings::class)->forSource($source)
        );
    }

    public function test_page_quality_can_be_edited_to_audio_only(): void
    {
        $this->actingAs(User::factory()->create());
        $source = Source::create(['type' => 'youtube', 'name' => 'Chan', 'url' => 'https://www.youtube.com/@chan']);

        $this->post('/sources/'.$source->id.'/quality', [
            'download_mode' => 'audio',
        ])->assertRedirect();

        $source->refresh();
        $this->assertSame('audio', app(YouTubeQualitySettings::class)->pagePreference($source)['mode']);
        $this->assertSame(
            ['mode' => 'audio', 'qualities' => [], 'origin' => 'page'],
            app(YouTubeQualitySettings::class)->forSource($source)
        );
        $this->get('/')->assertOk()->assertSee('فقط صدا');
    }

    public function test_invalid_custom_quality_creates_no_source(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->from('/')->post('/sources', [
            'url' => 'https://www.youtube.com/@nquality',
            'download_mode' => 'custom',
        ])->assertRedirect('/')->assertSessionHasErrors('quality_1');

        $this->assertSame(0, Source::count());
        Queue::assertNothingPushed();
    }

    public function test_resubmitting_existing_source_with_default_keeps_custom_preference(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $source = Source::create([
            'type' => 'youtube',
            'name' => 'Low',
            'url' => 'https://www.youtube.com/@low',
            'media_settings' => ['download_mode' => 'custom', 'qualities' => [360]],
        ]);

        $this->post('/sources', [
            'url' => 'https://www.youtube.com/@low',
            'download_mode' => 'default',
        ])->assertRedirect('/');

        $this->assertSame(
            ['mode' => 'custom', 'qualities' => [360]],
            app(YouTubeQualitySettings::class)->pagePreference($source->fresh())
        );
        $this->assertSame(1, Source::count());
    }

    public function test_custom_page_quality_requires_the_first_preference(): void
    {
        $this->actingAs(User::factory()->create());
        $source = Source::create(['type' => 'youtube', 'name' => 'Chan', 'url' => 'https://www.youtube.com/@chan']);

        $this->from('/')->post('/sources/'.$source->id.'/quality', [
            'download_mode' => 'custom',
        ])->assertRedirect('/')->assertSessionHasErrors('quality_1');
        $this->assertNull($source->fresh()->media_settings);
    }

    public function test_instagram_page_ignores_youtube_quality_fields(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/sources', [
            'url' => 'https://www.instagram.com/nasa/',
            'download_mode' => 'audio',
        ])->assertRedirect('/');

        $source = Source::where('url', 'https://www.instagram.com/nasa/')->first();
        $this->assertNull($source->media_settings);
        $this->post('/sources/'.$source->id.'/quality', ['download_mode' => 'audio'])->assertNotFound();
    }
}
