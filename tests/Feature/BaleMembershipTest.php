<?php

namespace Tests\Feature;

use App\Models\BaleMember;
use App\Models\Content;
use App\Models\ContentFile;
use App\Models\DownloadGrant;
use App\Models\DownloadRequest;
use App\Models\Source;
use App\Services\ContentDelivery;
use App\Services\MediaWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BaleMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/rmm-member-'.uniqid();
        mkdir($this->root, 0777, true);
        config([
            'rmm.media_root' => $this->root,
            'rmm.bale.token' => 'T',
            'rmm.bale.token_file' => null,
            'rmm.bale.chat_id' => '69089008',
            'rmm.min_free_gb' => 0,
            'cache.default' => 'array',
        ]);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    public function test_each_member_receives_a_private_download_link(): void
    {
        $this->fakeWorker();
        $alice = BaleMember::factory()->approved()->create(['chat_id' => '111']);
        $bob = BaleMember::factory()->approved()->create(['chat_id' => '222']);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id, 'external_id' => 'QM5vh0ZKvZo',
            'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo', 'status' => 'pending',
        ]);
        $aliceRequest = DownloadRequest::factory()->create([
            'bale_member_id' => $alice->id, 'content_id' => $content->id, 'chat_id' => '111',
            'requested_url' => 'https://youtu.be/QM5vh0ZKvZo',
        ]);
        $bobRequest = DownloadRequest::factory()->create([
            'bale_member_id' => $bob->id, 'content_id' => $content->id, 'chat_id' => '222',
            'requested_url' => 'https://youtu.be/QM5vh0ZKvZo', 'status' => DownloadRequest::STATUS_WAITING,
        ]);

        app(ContentDelivery::class)->fulfill($aliceRequest);

        $aliceGrant = DownloadGrant::where('download_request_id', $aliceRequest->id)->first();
        $bobGrant = DownloadGrant::where('download_request_id', $bobRequest->id)->first();
        $this->assertNotNull($aliceGrant);
        $this->assertNotNull($bobGrant);
        $this->assertNotSame($aliceGrant->token, $bobGrant->token);
        $this->assertSame(DownloadRequest::STATUS_SENT, $aliceRequest->fresh()->status);
        $this->assertSame(DownloadRequest::STATUS_SENT, $bobRequest->fresh()->status);

        Http::assertSent(fn ($r) => $this->balePayloadHas($r, '111', $aliceGrant->token));
        Http::assertSent(fn ($r) => $this->balePayloadHas($r, '222', $bobGrant->token));
        Http::assertNotSent(fn ($r) => $this->balePayloadHas($r, '111', $bobGrant->token));
        $this->get($aliceGrant->downloadUrl())->assertOk();
        $this->get($bobGrant->downloadUrl())->assertOk();
    }

    public function test_cached_delivery_sends_existing_file_without_downloading_again(): void
    {
        $member = BaleMember::factory()->approved()->create(['chat_id' => '333']);
        $source = Source::manualFor('youtube');
        $content = Content::create([
            'source_id' => $source->id, 'external_id' => 'QM5vh0ZKvZo',
            'canonical_url' => 'https://www.youtube.com/watch?v=QM5vh0ZKvZo', 'status' => 'sent',
        ]);
        mkdir($this->root.'/cached', 0777, true);
        file_put_contents($this->root.'/cached/clip.mp4', str_repeat('x', 2000));
        ContentFile::create([
            'content_id' => $content->id, 'token' => Str::random(32), 'path' => 'cached/clip.mp4',
            'name' => 'clip.mp4', 'kind' => 'video', 'size' => 2000, 'height' => 480,
            'expires_at' => now()->addDay(),
        ]);
        $request = DownloadRequest::factory()->create([
            'bale_member_id' => $member->id, 'content_id' => $content->id, 'chat_id' => '333',
            'requested_url' => 'https://youtu.be/QM5vh0ZKvZo', 'reused_cache' => true,
        ]);

        app(ContentDelivery::class)->fulfill($request);

        $this->assertSame(DownloadRequest::STATUS_SENT, $request->fresh()->status);
        $this->assertSame(1, ContentFile::count());
        Http::assertSent(fn ($r) => $this->balePayloadHas($r, '333'));
    }

    protected function balePayloadHas($request, string $chatId, ?string $needle = null): bool
    {
        $fields = [];
        foreach ($request->data() as $key => $value) {
            if (is_array($value) && isset($value['name'])) {
                $fields[$value['name']] = $value['contents'] ?? '';
            } else {
                $fields[$key] = $value;
            }
        }
        $chat = (string) ($fields['chat_id'] ?? '');
        $text = (string) ($fields['caption'] ?? $fields['text'] ?? '');
        if ($chat !== $chatId) {
            return false;
        }

        return $needle === null || str_contains($text, $needle) || str_contains($request->body(), $needle);
    }

    protected function fakeWorker(): void
    {
        $this->app->instance(MediaWorker::class, new class extends MediaWorker
        {
            public function download(string $platform, string $url, string $outDir, ?array $youtube = null): array
            {
                $path = $outDir.'/clip.mp4';
                file_put_contents($path, str_repeat('x', 1500));

                return ['ok' => true, 'title' => 'T', 'files' => [
                    ['path' => $path, 'name' => 'clip.mp4', 'size' => 1500, 'kind' => 'video', 'height' => 720],
                ]];
            }
        });
    }
}
