<?php

namespace Tests\Feature;

use App\Models\BaleMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MemberPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rmm.bale.token' => 'T', 'rmm.bale.token_file' => null, 'rmm.bale.chat_id' => '69089008']);
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    public function test_guest_cannot_open_members_page(): void
    {
        $this->get('/members')->assertRedirect('/login');
    }

    public function test_admin_can_approve_a_pending_member(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555', 'first_name' => 'سارا', 'requested_at' => now()]);
        $this->actingAs(User::factory()->create());

        $this->get('/members')->assertOk()->assertSee('سارا')->assertSee('در انتظار');
        $this->post(route('members.approve', $member))->assertRedirect();

        $this->assertSame(BaleMember::STATUS_APPROVED, $member->fresh()->status);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '555' && str_contains($r['text'] ?? '', 'عضویت شما تأیید شد'));
    }
}
