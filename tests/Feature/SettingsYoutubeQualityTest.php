<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\YouTubeQualitySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsYoutubeQualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_shows_legacy_quality_until_a_preference_is_saved(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/settings')->assertOk()
            ->assertSee('کیفیت پیش‌فرض دانلود یوتیوب')
            ->assertSee('رفتار فعلی در حال استفاده است')
            ->assertSee('کوکی اینستاگرام')
            ->assertSee('کوکی یوتیوب');
        $this->assertNull(app(YouTubeQualitySettings::class)->globalQualities());
    }

    public function test_saving_ordered_youtube_qualities_persists_and_is_shown(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/settings/youtube-quality', [
            'quality_1' => 1080,
            'quality_2' => 720,
            'quality_3' => 480,
        ])->assertRedirect('/settings');

        $this->assertSame([1080, 720, 480], app(YouTubeQualitySettings::class)->globalQualities());
        $this->assertDatabaseHas('app_settings', ['key' => YouTubeQualitySettings::GLOBAL_KEY]);
        $this->get('/settings')->assertOk()
            ->assertSee('ذخیره شده')
            ->assertSee('1080p')
            ->assertSee('720p')
            ->assertSee('480p')
            ->assertDontSee('هنوز اولویتی ذخیره نشده است');
    }

    public function test_second_and_third_qualities_may_be_left_empty(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/settings/youtube-quality', [
            'quality_1' => 360,
            'quality_2' => '',
            'quality_3' => '',
        ])->assertRedirect('/settings');

        $this->assertSame([360], app(YouTubeQualitySettings::class)->globalQualities());
    }

    public function test_invalid_or_missing_first_quality_is_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        $this->from('/settings')->post('/settings/youtube-quality', [
            'quality_1' => '',
            'quality_2' => 720,
        ])->assertRedirect('/settings')->assertSessionHasErrors('quality_1');
        $this->assertNull(AppSetting::getValue(YouTubeQualitySettings::GLOBAL_KEY));

        $this->from('/settings')->followingRedirects()->post('/settings/youtube-quality', [
            'quality_1' => 999,
        ])->assertOk()->assertSee('کیفیت اول معتبر نیست');
        $this->assertNull(app(YouTubeQualitySettings::class)->globalQualities());
    }

    public function test_duplicate_qualities_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        $this->from('/settings')->followingRedirects()->post('/settings/youtube-quality', [
            'quality_1' => 720,
            'quality_2' => 720,
        ])->assertOk()->assertSee('کیفیت‌ها نباید تکراری باشند');
        $this->assertNull(app(YouTubeQualitySettings::class)->globalQualities());
    }

    public function test_clearing_saved_quality_restores_legacy_behavior(): void
    {
        $this->actingAs(User::factory()->create());
        app(YouTubeQualitySettings::class)->saveGlobal([1080, 720]);

        $this->delete('/settings/youtube-quality')->assertRedirect('/settings');

        $this->assertNull(app(YouTubeQualitySettings::class)->globalQualities());
        $this->get('/settings')->assertOk()->assertSee('رفتار فعلی در حال استفاده است');
    }

    public function test_saving_quality_requires_login(): void
    {
        $this->post('/settings/youtube-quality', ['quality_1' => 720])->assertRedirect('/login');
        $this->assertNull(app(YouTubeQualitySettings::class)->globalQualities());
    }
}
