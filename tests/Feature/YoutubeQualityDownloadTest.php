<?php

namespace Tests\Feature;

use App\Models\Content;
use App\Models\Source;
use App\Services\ContentDelivery;
use App\Services\MediaWorker;
use App\Services\YouTubeQualitySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class YoutubeQualityDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_keeps_legacy_max_resolution_until_global_quality_is_saved(): void
    {
        config(['rmm.max_resolution' => 720, 'rmm.worker.python' => 'python3', 'rmm.worker.script' => base_path('worker/rmm_worker.py')]);
        Process::fake([
            '*' => Process::result(output: json_encode(['ok' => true, 'files' => []])."\n"),
        ]);

        app(MediaWorker::class)->download('youtube', 'https://www.youtube.com/watch?v=abc', sys_get_temp_dir());

        Process::assertRan(function ($process) {
            $command = implode(' ', $process->command);

            return str_contains($command, '--max-res 720')
                && ! str_contains($command, '--qualities')
                && ! str_contains($command, '--audio-only');
        });
    }

    public function test_saved_global_qualities_are_passed_to_the_worker_on_the_next_download(): void
    {
        config(['rmm.worker.python' => 'python3', 'rmm.worker.script' => base_path('worker/rmm_worker.py')]);
        app(YouTubeQualitySettings::class)->saveGlobal([1080, 720, 360]);
        Process::fake([
            '*' => Process::result(output: json_encode(['ok' => true, 'files' => []])."\n"),
        ]);

        app(MediaWorker::class)->download('youtube', 'https://www.youtube.com/watch?v=abc', sys_get_temp_dir());

        Process::assertRan(function ($process) {
            $command = implode(' ', $process->command);

            return str_contains($command, '--qualities 1080,720,360')
                && ! str_contains($command, '--max-res');
        });
    }

    public function test_python_fallback_order_prefers_exact_then_later_preferences(): void
    {
        $result = Process::run(['python3', base_path('tests/python/test_youtube_quality.py')]);

        $this->assertTrue($result->successful(), $result->errorOutput()."\n".$result->output());
        $this->assertStringContainsString('OK', $result->errorOutput().$result->output());
    }

    public function test_manual_and_monitored_downloads_share_the_saved_global_default(): void
    {
        app(YouTubeQualitySettings::class)->saveGlobal([720, 480]);
        $manual = Source::manualFor('youtube');
        $monitored = Source::create(['type' => 'youtube', 'name' => 'Chan', 'url' => 'https://www.youtube.com/@x']);
        $settings = app(YouTubeQualitySettings::class);

        $this->assertSame(['mode' => 'qualities', 'qualities' => [720, 480], 'origin' => 'global'], $settings->forSource($manual));
        $this->assertSame(['mode' => 'qualities', 'qualities' => [720, 480], 'origin' => 'global'], $settings->forSource($monitored));
    }

    public function test_audio_file_is_stored_listed_and_sent_as_audio(): void
    {
        $root = sys_get_temp_dir().'/rmm-audio-'.uniqid();
        mkdir($root, 0777, true);
        config([
            'rmm.media_root' => $root,
            'rmm.bale.token' => 'TEST',
            'rmm.bale.token_file' => null,
            'rmm.bale.chat_id' => '1',
            'rmm.min_free_gb' => 0,
        ]);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);
        $this->app->instance(MediaWorker::class, new class extends MediaWorker
        {
            public function download(string $platform, string $url, string $outDir, ?array $youtube = null): array
            {
                $path = $outDir.'/track.m4a';
                file_put_contents($path, str_repeat('a', 1200));

                return ['ok' => true, 'title' => 'Audio', 'files' => [[
                    'path' => $path, 'name' => 'track.m4a', 'size' => 1200, 'kind' => 'audio', 'duration' => 12,
                ]]];
            }
        });
        $source = Source::create([
            'type' => 'youtube',
            'name' => 'AudioChan',
            'url' => 'https://www.youtube.com/@audio',
            'media_settings' => ['download_mode' => 'audio', 'qualities' => []],
        ]);
        $content = Content::create([
            'source_id' => $source->id,
            'external_id' => 'a1',
            'canonical_url' => 'https://www.youtube.com/watch?v=a1',
            'status' => 'pending',
        ]);

        $delivered = app(ContentDelivery::class)->deliver($content);
        $file = $delivered->files()->first();

        $this->assertSame('sent', $delivered->status);
        $this->assertSame('audio', $file->kind);
        $this->assertSame('file+link', $file->delivery);
        $this->assertFileExists($file->absolutePath());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendAudio'));
        $this->get($file->downloadUrl())->assertOk();
    }
}
