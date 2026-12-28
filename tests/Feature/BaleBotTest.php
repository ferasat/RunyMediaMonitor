<?php

namespace Tests\Feature;

use App\Jobs\DeliverContentJob;
use App\Models\BaleMember;
use App\Models\Content;
use App\Models\ContentFile;
use App\Models\DownloadRequest;
use App\Models\Source;
use App\Services\BaleBotHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BaleBotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rmm.bale.token' => 'T', 'rmm.bale.token_file' => null, 'rmm.bale.chat_id' => '69089008', 'cache.default' => 'array']);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        Queue::fake();
    }

    protected function msg(string $text, string $chat = '69089008'): array
    {
        return ['update_id' => 1, 'message' => ['message_id' => 5, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat, 'first_name' => 'کاربر'], 'text' => $text]];
    }

    public function test_new_link_flow(): void
    {
        $h = app(BaleBotHandler::class);
        $this->assertSame('asked', $h->handle($this->msg('/new_link')));
        Http::assertSent(fn ($r) => ($r['text'] ?? '') === BaleBotHandler::ASK);
        $this->assertSame('no-link', $h->handle($this->msg('سلام')));
        $this->assertSame('queued', $h->handle($this->msg('https://www.instagram.com/reel/Df3Rp0bKNdr/?igsh=x')));
        Queue::assertPushedOn('manual', DeliverContentJob::class);
        $this->assertSame('bale', Content::first()->metadata['via']);
        $this->assertSame('busy', $h->handle($this->msg('https://www.instagram.com/reel/Df3Rp0bKNdr/')));
        $this->assertSame('queued', $h->handle($this->msg('https://youtu.be/QM5vh0ZKvZo'))); // plain link, no command
        $this->assertSame('invalid', $h->handle($this->msg('/new_link https://example.com/x')));
    }

    public function test_guest_sees_membership_guide_and_cannot_download(): void
    {
        $h = app(BaleBotHandler::class);
        $this->assertSame('guest-guide', $h->handle($this->msg('/start', '123')));
        Http::assertSent(fn ($r) => str_contains($r['text'] ?? '', 'عضویت فقط از همین ربات بله')
            && str_contains($r['text'] ?? '', '/join'));
        $this->assertSame('guest-guide', $h->handle($this->msg('https://youtu.be/QM5vh0ZKvZo', '123')));
        Http::assertSent(fn ($r) => str_contains($r['text'] ?? '', 'برای دانلود باید اول عضو شوید'));
        Queue::assertNothingPushed();
        $this->assertSame(0, Content::count());
        $this->assertSame(0, DownloadRequest::count());
    }

    public function test_join_request_waits_for_owner_approval(): void
    {
        $h = app(BaleBotHandler::class);
        $this->assertSame('requested', $h->handle($this->msg('/join', '123')));
        $member = BaleMember::where('chat_id', '123')->first();
        $this->assertSame(BaleMember::STATUS_PENDING, $member->status);
        $this->assertNotNull($member->requested_at);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '69089008' && str_contains($r['text'] ?? '', 'درخواست عضویت جدید'));

        $this->assertSame('pending-guide', $h->handle($this->msg('https://youtu.be/QM5vh0ZKvZo', '123')));
        Queue::assertNothingPushed();

        $this->assertSame('approved', $h->handle($this->msg('/approve '.$member->id)));
        $this->assertSame(BaleMember::STATUS_APPROVED, $member->fresh()->status);
        $this->assertSame('queued', $h->handle($this->msg('https://youtu.be/QM5vh0ZKvZo', '123')));
        Queue::assertPushed(DeliverContentJob::class);
        $this->assertSame('123', DownloadRequest::first()->chat_id);
    }

    public function test_member_history_hides_other_members_links(): void
    {
        $alice = BaleMember::factory()->approved()->create(['chat_id' => '111', 'first_name' => 'آلیس']);
        $bob = BaleMember::factory()->approved()->create(['chat_id' => '222', 'first_name' => 'باب']);
        $source = Source::manualFor('youtube');
        $aliceContent = Content::create(['source_id' => $source->id, 'external_id' => 'AAAAAAAAAAA', 'canonical_url' => 'https://www.youtube.com/watch?v=AAAAAAAAAAA', 'status' => 'sent']);
        $bobContent = Content::create(['source_id' => $source->id, 'external_id' => 'BBBBBBBBBBB', 'canonical_url' => 'https://www.youtube.com/watch?v=BBBBBBBBBBB', 'status' => 'sent']);
        DownloadRequest::factory()->create([
            'bale_member_id' => $alice->id, 'content_id' => $aliceContent->id, 'chat_id' => '111',
            'requested_url' => 'https://youtu.be/AAAAAAAAAAA', 'status' => DownloadRequest::STATUS_SENT,
        ]);
        DownloadRequest::factory()->create([
            'bale_member_id' => $bob->id, 'content_id' => $bobContent->id, 'chat_id' => '222',
            'requested_url' => 'https://youtu.be/BBBBBBBBBBB', 'status' => DownloadRequest::STATUS_SENT,
        ]);

        $this->assertSame('history', app(BaleBotHandler::class)->handle($this->msg('/my', '111')));
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '111'
            && str_contains($r['text'] ?? '', 'https://youtu.be/AAAAAAAAAAA')
            && ! str_contains($r['text'] ?? '', 'https://youtu.be/BBBBBBBBBBB')
            && ! str_contains($r['text'] ?? '', 'BBBBBBBBBBB'));
    }

    public function test_unexpired_cached_file_is_offered_for_immediate_download(): void
    {
        $root = sys_get_temp_dir().'/rmm-cache-'.uniqid();
        mkdir($root.'/1', 0777, true);
        config(['rmm.media_root' => $root]);
        BaleMember::factory()->approved()->create(['chat_id' => '333']);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id, 'external_id' => 'QM5vh0ZKvZo',
            'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo', 'status' => 'sent',
        ]);
        file_put_contents($root.'/1/clip.mp4', 'video');
        ContentFile::create([
            'content_id' => $content->id, 'token' => Str::random(32), 'path' => '1/clip.mp4',
            'name' => 'clip.mp4', 'kind' => 'video', 'size' => 5_000_000, 'height' => 720,
            'expires_at' => now()->addDays(3),
        ]);

        $this->assertSame('reused', app(BaleBotHandler::class)->handle($this->msg('https://youtu.be/QM5vh0ZKvZo', '333')));
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '333'
            && str_contains($r['text'] ?? '', 'همین الان سریع دانلود کنید')
            && str_contains($r['text'] ?? '', '720p')
            && str_contains($r['text'] ?? '', 'قبلاً دانلود شده'));
        Queue::assertPushed(DeliverContentJob::class);
        $this->assertTrue(DownloadRequest::first()->reused_cache);
    }

    public function test_expired_cached_file_is_downloaded_again(): void
    {
        $root = sys_get_temp_dir().'/rmm-expired-'.uniqid();
        mkdir($root.'/1', 0777, true);
        config(['rmm.media_root' => $root]);
        BaleMember::factory()->approved()->create(['chat_id' => '444']);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id, 'external_id' => 'QM5vh0ZKvZo',
            'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo', 'status' => 'expired',
        ]);
        file_put_contents($root.'/1/clip.mp4', 'video');
        ContentFile::create([
            'content_id' => $content->id, 'token' => Str::random(32), 'path' => '1/clip.mp4',
            'name' => 'clip.mp4', 'kind' => 'video', 'size' => 1000, 'height' => 720,
            'expires_at' => now()->subMinute(),
        ]);

        $this->assertSame('queued', app(BaleBotHandler::class)->handle($this->msg('https://youtu.be/QM5vh0ZKvZo', '444')));
        Http::assertSent(fn ($r) => str_contains($r['text'] ?? '', 'در صف دانلود قرار گرفت'));
        $this->assertFalse((bool) DownloadRequest::first()->reused_cache);
    }
}
