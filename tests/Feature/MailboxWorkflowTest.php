<?php

namespace Tests\Feature;

use App\Filament\Pages\Emails;
use App\Models\ActivityLog;
use App\Models\JobPosition;
use App\Models\MailboxReply;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CandidateService;
use App\Services\EmailActivityDetails;
use App\Services\HostingerInbox;
use App\Services\MailboxReplyService;
use App\Services\MailboxService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class MailboxWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $other;

    private User $admin;

    private ArrayTransport $transport;

    private array $smtp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->hr = User::factory()->create(['email' => 'hr@example.test', 'is_active' => true]);
        $this->hr->assignRole('HR Executive');
        $this->other = User::factory()->create(['email' => 'other@example.test', 'is_active' => true]);
        $this->other->assignRole('HR Executive');
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('Super Admin');
        $this->transport = new ArrayTransport;
        config(['mail.mailers.invitation.transport' => 'smtp', 'mailbox.password' => 'test-mailbox-secret']);
        Mail::extend('smtp', function ($settings) {
            $this->smtp[] = $settings;

            return $this->transport;
        });
    }

    private function message(): array
    {
        return ['uid' => 71, 'subject' => 'Re: Interview', 'from' => 'Candidate <candidate@example.test>', 'from_email' => 'candidate@example.test',
            'reply_to' => 'reply@example.test', 'to' => $this->hr->email, 'cc' => '', 'body' => 'I am available.', 'attachments' => [],
            'date' => '07 Dec 2026, 10:00 AM', 'timestamp' => now()->timestamp, 'unread' => true,
            'message_id' => 'incoming@example.test', 'in_reply_to' => 'root@example.test', 'references' => ['root@example.test'], 'thread_root' => 'root@example.test'];
    }

    private function inbox(): MockInterface
    {
        $inbox = Mockery::mock(HostingerInbox::class);
        $this->app->instance(HostingerInbox::class, $inbox);

        return $inbox;
    }

    public function test_hr_and_admin_replies_use_selected_mailbox_and_thread_headers_and_are_idempotent(): void
    {
        $inbox = $this->inbox();
        $inbox->shouldReceive('message')->with($this->hr->email, 71, 123)->twice()->andReturn($this->message());
        foreach ([$this->hr, $this->admin] as $actor) {
            $token = (string) Str::uuid();
            $service = app(MailboxReplyService::class);
            $reply = $service->send($actor, $this->hr->id, 71, 123, $this->hr->email, $token, 'Thank you. See you then.');
            $this->assertSame('submitted', $reply->status);
            $again = $service->send($actor, $this->hr->id, 71, 123, $this->hr->email, $token, 'Repeated click');
            $this->assertSame($reply->id, $again->id);
            $mail = $this->transport->messages()->last()->getOriginalMessage();
            $this->assertSame($this->hr->email, $mail->getFrom()[0]->getAddress());
            $this->assertSame('reply@example.test', $mail->getTo()[0]->getAddress());
            $this->assertSame([], $mail->getCc());
            $this->assertSame([], $mail->getBcc());
            $this->assertSame(['incoming@example.test'], $mail->getHeaders()->get('In-Reply-To')->getBody());
            $this->assertStringContainsString('root@example.test', $mail->getHeaders()->get('References')->getBodyAsString());
            $this->assertSame([$reply->message_id], $mail->getHeaders()->get('Message-ID')->getBody());
        }
        $this->assertCount(2, $this->transport->messages());
        foreach ($this->smtp as $settings) {
            $this->assertSame($this->hr->email, $settings['username']);
            $this->assertSame('test-mailbox-secret', $settings['password']);
        }
        $log = ActivityLog::where('event', 'mailbox.reply_submitted')->latest('id')->firstOrFail();
        $details = app(EmailActivityDetails::class)->forRecord($log);
        $this->assertSame('reply@example.test', $details['to']);
        $this->assertSame('Thank you. See you then.', $details['body']);
        $this->assertStringNotContainsString('test-mailbox-secret', json_encode($details));
    }

    public function test_reply_errors_are_recorded_as_uncertain_and_never_automatically_resent(): void
    {
        $this->inbox()->shouldReceive('message')->once()->andReturn($this->message());
        Mail::extend('smtp', fn () => new class extends ArrayTransport
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new \RuntimeException('SMTP rejected test-mailbox-secret');
            }
        });
        $token = (string) Str::uuid();
        $service = app(MailboxReplyService::class);
        $reply = $service->send($this->hr, $this->hr->id, 71, 123, $this->hr->email, $token, 'Hello');
        $this->assertSame('uncertain', $reply->status);
        $this->assertSame($reply->id, $service->send($this->hr, $this->hr->id, 71, 123, $this->hr->email, $token, 'Hello again')->id);
        $this->assertSame(1, MailboxReply::count());
        $this->assertSame(1, ActivityLog::where('event', 'mailbox.reply_uncertain')->count());
    }

    public function test_hr_cannot_reply_mark_or_read_conversations_for_another_mailbox(): void
    {
        $this->inbox();
        foreach ([
            fn () => app(MailboxService::class)->markRead($this->hr, $this->other->id, 71, 123, true),
            fn () => app(MailboxService::class)->conversation($this->hr, $this->other->id, 71, 123),
            fn () => app(MailboxReplyService::class)->send($this->hr, $this->other->id, 71, 123, $this->other->email, (string) Str::uuid(), 'Hello'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Cross-mailbox access succeeded.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertCount(0, $this->transport->messages());
    }

    public function test_candidate_links_only_include_candidates_visible_to_the_actor(): void
    {
        $base = app(CandidateService::class)->create($this->hr, [
            'entry_date' => today()->toDateString(), 'full_name' => 'Test Candidate',
            'mobile' => '9876500011', 'email' => 'candidate@example.test',
            'job_position_id' => JobPosition::first()->id, 'interest_status' => 'Interested',
        ]);
        $hidden = $base->replicate();
        $hidden->forceFill(['candidate_code' => 'MAIL-OTHER', 'mobile' => '9876500012', 'mobile_normalized' => '9876500012', 'assigned_hr_id' => $this->other->id]);
        $hidden->save();
        $service = app(MailboxService::class);
        $own = $service->candidates($this->hr, ['candidate@example.test']);
        $this->assertCount(1, $own['candidate@example.test']);
        $this->assertSame($base->id, $own['candidate@example.test'][0]['id']);
        $this->assertCount(2, $service->candidates($this->admin, ['candidate@example.test'])['candidate@example.test']);
        $inbox = $this->inbox();
        $inbox->shouldReceive('listing')->once()->andReturn(['messages' => [$this->message()], 'total' => 1, 'last_page' => 1, 'validity' => 123, 'unread_count' => 1]);
        $inbox->shouldReceive('message')->once()->andReturn($this->message());
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->call('loadInbox')->call('openMessage', 71)
            ->assertSee('View candidate: Test Candidate')->assertSee($base->candidate_code)->assertDontSee($hidden->candidate_code);
    }

    public function test_unread_filter_marking_and_reply_composer_work_through_livewire(): void
    {
        $inbox = $this->inbox();
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, today()->subDay()->toDateString(), today()->toDateString(), true)->once()
            ->andReturn(['messages' => [$this->message()], 'total' => 1, 'last_page' => 1, 'validity' => 123, 'unread_count' => 1]);
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, today()->subDay()->toDateString(), today()->toDateString(), true)->once()
            ->andReturn(['messages' => [], 'total' => 0, 'last_page' => 1, 'validity' => 123, 'unread_count' => 0]);
        $inbox->shouldReceive('message')->with($this->hr->email, 71, 123)->twice()->andReturn($this->message());
        $inbox->shouldReceive('markRead')->with($this->hr->email, 71, 123, true)->once();
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->set('unreadOnly', true)->assertSet('unreadCount', 1)
            ->call('openMessage', 71)->call('markMessageRead', true)->assertSet('unreadCount', 0)
            ->assertSet('messages', [])->assertSet('message.unread', false)
            ->call('startReply')->assertSee('reply@example.test')->set('replyBody', 'Thank you for confirming.')
            ->call('sendReply')->assertSet('replyStatus', 'submitted')->assertSet('replyOpen', false)
            ->assertSee('Reply submitted to the mail provider');
        $this->assertCount(1, $this->transport->messages());
    }

    public function test_history_includes_original_audit_and_rms_replies_but_not_other_mailboxes(): void
    {
        $inbox = $this->inbox();
        $inbox->shouldReceive('message')->once()->andReturn($this->message());
        $inbox->shouldReceive('conversation')->with($this->hr->email, 71, 123)->once()->andReturn(['anchor' => $this->message(), 'messages' => [$this->message()], 'truncated' => false]);
        $values = ['from' => $this->hr->email, 'candidate_email' => 'candidate@example.test', 'message_id' => 'root@example.test', 'subject' => 'Interview', 'body' => 'Original invitation', 'body_format' => 'plain'];
        app(AuditService::class)->record($this->hr, $this->hr, 'candidate.email_submitted', [], $values);
        app(AuditService::class)->record($this->other, $this->other, 'candidate.email_submitted', [], [...$values, 'from' => $this->other->email, 'body' => 'Other mailbox private message']);
        app(AuditService::class)->record($this->hr, $this->hr, 'candidate.email_submitted', [], [...$values, 'candidate_email' => 'stranger@example.test', 'body' => 'Other candidate private message']);
        app(MailboxReplyService::class)->send($this->hr, $this->hr->id, 71, 123, $this->hr->email, (string) Str::uuid(), 'Our reply');
        $thread = app(MailboxService::class)->conversation($this->hr, $this->hr->id, 71, 123);
        $this->assertCount(3, $thread['messages']);
        $this->assertStringContainsString('Original invitation', json_encode($thread));
        $this->assertStringContainsString('Our reply', json_encode($thread));
        $this->assertStringNotContainsString('private message', json_encode($thread));
    }

    public function test_changed_mailbox_and_revoked_sending_permission_cannot_send(): void
    {
        $this->inbox();
        try {
            app(MailboxReplyService::class)->send($this->hr, $this->hr->id, 71, 123, 'old@example.test', (string) Str::uuid(), 'Hello');
            $this->fail('A changed mailbox was allowed.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->hr->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        app(MailboxReplyService::class)->send($this->hr, $this->hr->id, 71, 123, $this->hr->email, (string) Str::uuid(), 'Hello');
    }
}
