<?php

namespace Tests\Feature;

use App\Jobs\SendMemberMessageJob;
use App\Models\BaleMember;
use App\Models\User;
use App\Services\MemberMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MemberMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rmm.bale.token' => 'T', 'rmm.bale.token_file' => null, 'rmm.bale.chat_id' => '69089008']);
    }

    protected function fakeBaleOk(): void
    {
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    public function test_guest_cannot_send_member_messages(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555']);

        $this->post(route('members.message', $member), ['text' => 'سلام'])->assertRedirect('/login');
        $this->post(route('members.messages'), ['text' => 'سلام'])->assertRedirect('/login');
        Http::assertNothingSent();
    }

    public function test_admin_can_send_a_single_message_to_a_pending_member(): void
    {
        $this->fakeBaleOk();
        Log::spy();
        $member = BaleMember::factory()->create(['chat_id' => '555', 'first_name' => 'سارا']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.message', $member), ['text' => 'پیام آزمایشی'])
            ->assertRedirect('/members');

        $this->assertSame(BaleMember::STATUS_PENDING, $member->fresh()->status);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '555' && ($r['text'] ?? '') === 'پیام آزمایشی');
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === 'member message sent'
            && ($context['chat_id'] ?? null) === '555'
            && ($context['ok'] ?? null) === true);
    }

    public function test_single_send_shows_an_error_and_keeps_membership_when_bale_fails(): void
    {
        Http::fake(['tapi.bale.ai/*' => Http::response(['ok' => false, 'description' => 'blocked'], 400)]);
        Log::spy();
        $member = BaleMember::factory()->approved()->create(['chat_id' => '777']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.message', $member), ['text' => 'سلام'])
            ->assertRedirect('/members')
            ->assertSessionHasErrors('message');

        $this->assertSame(BaleMember::STATUS_APPROVED, $member->fresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'member message failed'
            && ($context['chat_id'] ?? null) === '777'
            && ($context['ok'] ?? null) === false);
    }

    public function test_empty_or_too_long_text_is_rejected(): void
    {
        $member = BaleMember::factory()->create(['chat_id' => '555']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.message', $member), ['text' => ''])
            ->assertRedirect('/members')
            ->assertSessionHasErrors('text');

        $this->from('/members')
            ->post(route('members.messages'), ['text' => str_repeat('ا', MemberMessenger::MAX_TEXT_LENGTH + 1)])
            ->assertRedirect('/members')
            ->assertSessionHasErrors('text');

        Http::assertNothingSent();
    }

    public function test_bulk_send_queues_one_job_per_member_who_started_the_bot(): void
    {
        Queue::fake();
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
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($rejected));
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($approved));
        Queue::assertPushed(fn (SendMemberMessageJob $job) => $job->member->is($owner));
        Http::assertNothingSent();
    }

    public function test_bulk_send_reaches_every_status_and_one_failure_does_not_stop_the_others(): void
    {
        Http::fake(function ($request) {
            if (($request['chat_id'] ?? '') === '102') {
                return Http::response(['ok' => false, 'description' => 'blocked'], 400);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });
        Log::spy();

        $pending = BaleMember::factory()->create(['chat_id' => '101']);
        $rejected = BaleMember::factory()->rejected()->create(['chat_id' => '102']);
        $approved = BaleMember::factory()->approved()->create(['chat_id' => '103']);
        $owner = BaleMember::factory()->owner()->create(['chat_id' => '69089008']);
        $this->actingAs(User::factory()->create());

        $this->from('/members')
            ->post(route('members.messages'), ['text' => 'اطلاعیه'])
            ->assertRedirect('/members');

        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '101' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '102');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '103' && ($r['text'] ?? '') === 'اطلاعیه');
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? '') == '69089008' && ($r['text'] ?? '') === 'اطلاعیه');

        $this->assertSame(BaleMember::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(BaleMember::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame(BaleMember::STATUS_APPROVED, $approved->fresh()->status);
        $this->assertTrue($owner->fresh()->is_owner);

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'member message failed'
            && ($context['chat_id'] ?? null) === '102');
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === 'member message sent'
            && ($context['chat_id'] ?? null) === '101');
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === 'member message sent'
            && ($context['chat_id'] ?? null) === '103');
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === 'member message sent'
            && ($context['chat_id'] ?? null) === '69089008');
    }

    public function test_existing_approve_and_reject_behavior_is_unchanged(): void
    {
        $this->fakeBaleOk();
        $member = BaleMember::factory()->create(['chat_id' => '555', 'first_name' => 'سارا', 'requested_at' => now()]);
        $this->actingAs(User::factory()->create());

        $this->post(route('members.approve', $member))->assertRedirect();
        $this->assertSame(BaleMember::STATUS_APPROVED, $member->fresh()->status);

        $this->post(route('members.reject', $member))->assertRedirect();
        $this->assertSame(BaleMember::STATUS_REJECTED, $member->fresh()->status);
    }
}
