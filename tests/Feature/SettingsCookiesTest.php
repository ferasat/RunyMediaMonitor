<?php

namespace Tests\Feature;

use App\Models\PlatformCookie;
use App\Models\User;
use App\Services\MediaWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class SettingsCookiesTest extends TestCase
{
    use RefreshDatabase;

    protected string $dir;

    protected string $secret = 'SUPER_SECRET_COOKIE_VALUE_9f3a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/rmm-cookies-'.uniqid();
        mkdir($this->dir, 0700, true);
        config([
            'rmm.cookies_dir' => $this->dir,
            'rmm.worker.env' => [
                'RMM_IG_COOKIES' => $this->dir.'/env-instagram.txt',
                'RMM_YT_COOKIES' => $this->dir.'/env-youtube.txt',
            ],
            'rmm.worker.python' => 'python3',
            'rmm.worker.script' => base_path('worker/rmm_worker.py'),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    protected function netscape(string $domain, string $name, string $value, ?int $expires = null): string
    {
        $expires ??= time() + 86400 * 30;

        return "# Netscape HTTP Cookie File\n.{$domain}\tTRUE\t/\tTRUE\t{$expires}\t{$name}\t{$value}\n";
    }

    public function test_settings_page_requires_login_and_is_in_navigation(): void
    {
        $this->get('/settings')->assertRedirect('/login');
        $this->actingAs(User::factory()->create());
        $this->get('/')->assertOk()->assertSee('تنظیمات');
        $this->get('/settings')->assertOk()
            ->assertSee('کوکی اینستاگرام')
            ->assertSee('کوکی یوتیوب')
            ->assertSee('تنظیم نشده');
    }

    public function test_save_paste_and_replace_instagram_cookies_without_echoing_values(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('instagram.com', 'sessionid', $this->secret),
        ])->assertRedirect('/settings');

        $this->assertSame(1, PlatformCookie::count());
        $raw = DB::table('platform_cookies')->value('payload');
        $this->assertNotSame($this->secret, $raw);
        $this->assertStringNotContainsString($this->secret, (string) $raw);

        $page = $this->get('/settings')->assertOk();
        $page->assertSee('ذخیره از پنل')->assertSee('تنظیم شده')->assertDontSee($this->secret);
        $page->assertDontSee('SUPER_SECRET');

        $replacement = 'REPLACED_SECRET_COOKIE_VALUE';
        $this->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('instagram.com', 'sessionid', $replacement),
        ])->assertRedirect('/settings');
        $this->assertSame(1, PlatformCookie::count());
        $this->get('/settings')->assertDontSee($replacement)->assertDontSee($this->secret);
        $this->assertSame($replacement, $this->runtimeValue('instagram'));
    }

    public function test_upload_youtube_cookies_file(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent(
            'youtube_cookies.txt',
            $this->netscape('youtube.com', 'LOGIN_INFO', $this->secret)
        );
        $this->post('/settings/cookies/youtube', ['cookies_file' => $file])->assertRedirect('/settings');
        $this->get('/settings')->assertSee('کوکی یوتیوب')->assertSee('ذخیره از پنل')->assertDontSee($this->secret);
        $this->assertFileExists($this->dir.'/youtube.runtime.txt');
        $this->assertSame(0600, fileperms($this->dir.'/youtube.runtime.txt') & 0777);
    }

    public function test_invalid_cookie_file_is_rejected_with_clear_message(): void
    {
        $this->actingAs(User::factory()->create());
        $this->from('/settings')->followingRedirects()->post('/settings/cookies/instagram', [
            'cookies_text' => '<html>not cookies</html>',
        ])->assertOk()->assertSee('صفحه HTML');
        $this->assertSame(0, PlatformCookie::count());

        $this->from('/settings')->followingRedirects()->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('youtube.com', 'SID', 'nope'),
        ])->assertOk()->assertSee('instagram.com');
        $this->assertSame(0, PlatformCookie::count());
    }

    public function test_remove_ui_cookies_falls_back_to_env_file(): void
    {
        $this->actingAs(User::factory()->create());
        file_put_contents($this->dir.'/env-instagram.txt', $this->netscape('instagram.com', 'sessionid', 'ENV_FALLBACK_SECRET'));
        $this->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('instagram.com', 'sessionid', $this->secret),
        ]);
        $this->delete('/settings/cookies/instagram')->assertRedirect('/settings');
        $this->assertSame(0, PlatformCookie::count());
        $this->assertFileDoesNotExist($this->dir.'/instagram.runtime.txt');
        $this->get('/settings')->assertSee('فایل تنظیم‌شده روی سرور')->assertDontSee('ENV_FALLBACK_SECRET')->assertDontSee($this->secret);
    }

    public function test_worker_receives_ui_cookies_then_env_fallback_after_removal(): void
    {
        file_put_contents($this->dir.'/env-instagram.txt', $this->netscape('instagram.com', 'sessionid', 'ENV_ONLY_SECRET'));
        $this->actingAs(User::factory()->create());
        $this->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('instagram.com', 'sessionid', $this->secret),
        ]);

        Process::fake([
            '*' => Process::result(output: json_encode(['ok' => true, 'files' => [], 'items' => []])."\n"),
        ]);

        app(MediaWorker::class)->download('instagram', 'https://www.instagram.com/p/abc/', $this->dir.'/out');
        $firstPath = null;
        Process::assertRan(function ($process) use (&$firstPath) {
            $firstPath = $process->environment['RMM_IG_COOKIES'] ?? '';

            return true;
        });
        $this->assertSame($this->dir.'/instagram.runtime.txt', $firstPath);
        $this->assertStringContainsString($this->secret, (string) file_get_contents($firstPath));
        $this->assertStringNotContainsString('ENV_ONLY_SECRET', (string) file_get_contents($firstPath));

        $this->delete('/settings/cookies/instagram')->assertRedirect('/settings');
        app(MediaWorker::class)->download('instagram', 'https://www.instagram.com/p/abc/', $this->dir.'/out');

        $paths = [];
        Process::assertRanTimes(function ($process) use (&$paths) {
            $paths[] = $process->environment['RMM_IG_COOKIES'] ?? '';

            return true;
        }, 2);
        $this->assertSame($this->dir.'/env-instagram.txt', $paths[1]);
        $this->assertStringContainsString('ENV_ONLY_SECRET', (string) file_get_contents($paths[1]));
    }

    public function test_saving_cookies_does_not_write_values_to_logs(): void
    {
        Log::spy();
        $this->actingAs(User::factory()->create());
        $this->post('/settings/cookies/instagram', [
            'cookies_text' => $this->netscape('instagram.com', 'sessionid', $this->secret),
        ]);
        Log::shouldNotHaveReceived('info', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $this->secret));
        Log::shouldNotHaveReceived('debug', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $this->secret));
        Log::shouldNotHaveReceived('warning', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $this->secret));
        Log::shouldNotHaveReceived('error', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $this->secret));
        $log = storage_path('logs/laravel.log');
        if (is_file($log)) {
            $this->assertStringNotContainsString($this->secret, (string) file_get_contents($log));
        }
    }

    protected function runtimeValue(string $platform): string
    {
        $raw = (string) file_get_contents($this->dir.'/'.$platform.'.runtime.txt');
        foreach (explode("\n", $raw) as $line) {
            if (str_contains($line, "\tsessionid\t")) {
                return explode("\t", $line)[6] ?? '';
            }
        }

        return '';
    }
}
