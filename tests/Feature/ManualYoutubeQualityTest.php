<?php

namespace Tests\Feature;

use App\Jobs\DeliverContentJob;
use App\Models\Content;
use App\Models\ContentFile;
use App\Models\Source;
use App\Models\User;
use App\Services\ContentDelivery;
use App\Services\MediaWorker;
use App\Services\YouTubeQualitySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ManualYoutubeQualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_page_includes_youtube_quality_controls(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/manual')->assertOk()
            ->assertSee('کیفیت دانلود یوتیوب')
            ->assertSee('کیفیت سفارشی این دانلود')
            ->assertSee('فقط صدا')
            ->assertSee('manual-youtube-quality', false);
    }

    public function test_youtube_manual_download_stores_the_selected_custom_quality(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/manual', [
            'url' => 'https://youtu.be/QM5vh0ZKvZo',
            'download_mode' => 'custom',
            'quality_1' => 360,
            'quality_2' => 240,
        ])->assertRedirect('/manual');

        $content = Content::first();
        $this->assertSame(
            ['mode' => 'custom', 'qualities' => [360, 240]],
            $content->metadata['youtube_quality']
        );
        $this->assertSame(
            ['mode' => 'qualities', 'qualities' => [360, 240], 'origin' => 'manual'],
            app(YouTubeQualitySettings::class)->forContent($content->fresh('source'))
        );
        Queue::assertPushedOn('manual', DeliverContentJob::class);
        $this->get('/manual')->assertOk()->assertSee('360p ← 240p');
    }

    public function test_youtube_manual_download_can_request_audio_only(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/manual', [
            'url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo',
            'download_mode' => 'audio',
        ])->assertRedirect('/manual');

        $content = Content::first();
        $this->assertSame(['mode' => 'audio', 'qualities' => []], $content->metadata['youtube_quality']);
        $this->assertSame('audio', app(YouTubeQualitySettings::class)->forContent($content->fresh('source'))['mode']);
        $this->get('/manual')->assertOk()->assertSee('فقط صدا');
    }

    public function test_youtube_manual_download_without_quality_keeps_the_global_default(): void
    {
        Queue::fake();
        app(YouTubeQualitySettings::class)->saveGlobal([720, 480]);
        $this->actingAs(User::factory()->create());

        $this->post('/manual', ['url' => 'https://youtu.be/QM5vh0ZKvZo'])->assertRedirect('/manual');

        $content = Content::first()->fresh('source');
        $this->assertSame(['mode' => 'default', 'qualities' => []], $content->metadata['youtube_quality']);
        $this->assertSame(
            ['mode' => 'qualities', 'qualities' => [720, 480], 'origin' => 'global'],
            app(YouTubeQualitySettings::class)->forContent($content)
        );
    }

    public function test_custom_youtube_quality_requires_the_first_preference(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->from('/manual')->post('/manual', [
            'url' => 'https://youtu.be/QM5vh0ZKvZo',
            'download_mode' => 'custom',
        ])->assertRedirect('/manual')->assertSessionHasErrors('quality_1');

        $this->assertSame(0, Content::count());
        Queue::assertNothingPushed();
    }

    public function test_instagram_manual_download_ignores_youtube_quality_fields(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        $this->post('/manual', [
            'url' => 'https://www.instagram.com/reel/Df3Rp0bKNdr/',
            'download_mode' => 'custom',
            'quality_1' => 360,
        ])->assertRedirect('/manual');

        $content = Content::first();
        $this->assertArrayNotHasKey('youtube_quality', $content->metadata ?? []);
        Queue::assertPushedOn('manual', DeliverContentJob::class);
    }

    public function test_manual_redownload_with_a_different_quality_does_not_reuse_cached_files(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $this->post('/manual', [
            'url' => 'https://youtu.be/QM5vh0ZKvZo',
            'download_mode' => 'custom',
            'quality_1' => 720,
        ])->assertRedirect('/manual');

        $content = Content::first();
        $root = sys_get_temp_dir().'/rmm-manual-q-'.uniqid();
        mkdir($root, 0777, true);
        config(['rmm.media_root' => $root]);
        $relative = $content->source_id.'/'.$content->id.'-cached';
        mkdir($root.'/'.$content->source_id, 0777, true);
        file_put_contents($root.'/'.$relative, 'old-video');
        ContentFile::create([
            'content_id' => $content->id,
            'token' => Str::random(32),
            'path' => $relative,
            'name' => 'cached.mp4',
            'kind' => 'video',
            'size' => 9,
            'expires_at' => now()->addDay(),
        ]);
        $content->update(['status' => 'sent']);
        $content->downloadRequests()->update(['status' => 'sent']);

        $this->post('/manual', [
            'url' => 'https://youtu.be/QM5vh0ZKvZo',
            'download_mode' => 'custom',
            'quality_1' => 360,
        ])->assertRedirect('/manual');

        $content->refresh();
        $this->assertSame('pending', $content->status);
        $this->assertSame([360], $content->metadata['youtube_quality']['qualities']);
        $this->assertSame(0, $content->files()->count());
        $this->assertFileDoesNotExist($root.'/'.$relative);
        Queue::assertPushed(DeliverContentJob::class, 2);
    }

    public function test_manual_custom_quality_is_passed_to_the_worker(): void
    {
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
        $root = sys_get_temp_dir().'/rmm-manual-worker-'.uniqid();
        mkdir($root, 0777, true);
        config(['rmm.media_root' => $root, 'rmm.min_free_gb' => 0, 'rmm.bale.token' => 'T', 'rmm.bale.token_file' => null, 'rmm.bale.chat_id' => '1']);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id,
            'external_id' => 'QM5vh0ZKvZo',
            'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo',
            'status' => 'pending',
            'metadata' => ['manual' => true, 'youtube_quality' => ['mode' => 'custom', 'qualities' => [360]]],
        ]);

        app(ContentDelivery::class)->deliver($content->fresh('source'));

        $this->assertCount(1, $seen);
        $this->assertSame('qualities', $seen[0]['mode']);
        $this->assertSame([360], $seen[0]['qualities']);
        $this->assertSame('manual', $seen[0]['origin']);
    }
}
