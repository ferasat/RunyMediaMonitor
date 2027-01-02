<?php

namespace Tests\Feature;

use App\Jobs\SendMemberMessageJob;
use App\Models\BaleMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

    public function test_guest_cannot_send_member_messages(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555']);

        $this->post(route('members.message', $member), ['text' => 'سلام'])->assertRedirect('/login');
        $this->post(route('members.messages'), ['text' => 'سلام'])->assertRedirect('/login');

        Http::assertNothingSent();
        $this->assertSame(BaleMember::STATUS_PENDING, $member->fresh()->status);
    }

    public function test_single_message_reaches_a_pending_member(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555', 'first_name' => 'سارا']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.message', $member), ['text' => 'پیام آزمایشی'])
            ->assertRedirect('/members');

        $this->assertSame(BaleMember::STATUS_PENDING, $member->fresh()->status);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '555' && ($r['text'] ?? '') === 'پیام آزمایشی');
    }

    public function test_bulk_send_reaches_pending_rejected_approved_and_owner_members(): void
    {
        $pending = BaleMember::factory()->create(['chat_id' => '101']);
        $rejected = BaleMember::factory()->rejected()->create(['chat_id' => '102']);
        $approved = BaleMember::factory()->approved()->create(['chat_id' => '103']);
        $owner = BaleMember::factory()->owner()->create(['chat_id' => '69089008']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.messages'), ['text' => 'اطلاعیه'])
            ->assertRedirect('/members');

        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '101' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '102' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '103' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '69089008' && ($r['text'] ?? '') === 'اطلاعیه');

        $this->assertSame(BaleMember::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(BaleMember::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame(BaleMember::STATUS_APPROVED, $approved->fresh()->status);
        $this->assertTrue($owner->fresh()->is_owner);
    }

    public function test_empty_message_text_is_rejected(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.message', $member), ['text' => ''])
            ->assertRedirect('/members')
            ->assertSessionHasErrors(['text' => 'The text field is required.']);

        $this->from('/members')
            ->followingRedirects()
            ->post(route('members.messages'), ['text' => ''])
            ->assertOk()
            ->assertSee('The text field is required.');

        Http::assertNothingSent();
        $this->assertSame(BaleMember::STATUS_PENDING, $member->fresh()->status);
    }

    public function test_bale_error_for_one_bulk_recipient_does_not_stop_the_others(): void
    {
        Http::fake(function ($request) {
            if (($request['chat_id'] ?? '') === '102') {
                return Http::response(['ok' => false, 'description' => 'blocked'], 400);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $pending = BaleMember::factory()->create(['chat_id' => '101']);
        $rejected = BaleMember::factory()->rejected()->create(['chat_id' => '102']);
        $approved = BaleMember::factory()->approved()->create(['chat_id' => '103']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.messages'), ['text' => 'اطلاعیه'])
            ->assertRedirect('/members');

        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '101' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '102');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '103' && ($r['text'] ?? '') === 'اطلاعیه');

        $this->assertSame(BaleMember::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(BaleMember::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame(BaleMember::STATUS_APPROVED, $approved->fresh()->status);
    }

    public function test_bulk_send_queues_jobs_rather_than_sending_inline(): void
    {
        Queue::fake([SendMemberMessageJob::class]);
        $pending = BaleMember::factory()->create(['chat_id' => '101']);
        $rejected = BaleMember::factory()->rejected()->create(['chat_id' => '102']);
        $approved = BaleMember::factory()->approved()->create(['chat_id' => '103']);
        $owner = BaleMember::factory()->owner()->create(['chat_id' => '69089008']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.messages'), ['text' => 'اطلاعیه'])
            ->assertRedirect('/members');

        Queue::assertPushed(SendMemberMessageJob::class, 4);
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($pending) && $job->text === 'اطلاعیه');
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($rejected) && $job->text === 'اطلاعیه');
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($approved) && $job->text === 'اطلاعیه');
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($owner) && $job->text === 'اطلاعیه');
        Http::assertNothingSent();
    }
}
