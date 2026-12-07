<?php

namespace Tests\Feature;

use App\Exceptions\MailboxException;
use App\Filament\Pages\Emails;
use App\Models\User;
use App\Services\HostingerInbox;
use App\Services\MailboxService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MailboxTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->hr = User::factory()->create(['is_active' => true, 'email' => 'first@example.test']);
        $this->hr->assignRole('HR Executive');
        $this->other = User::factory()->create(['is_active' => true, 'email' => 'second@example.test']);
        $this->other->assignRole('HR Executive');
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('Super Admin');
    }

    private function listing(): array
    {
        return ['messages' => [['uid' => 71, 'subject' => 'Re: Interview', 'from' => 'Candidate <candidate@example.test>', 'date' => '04 Dec 2026, 10:00 AM', 'unread' => true]], 'total' => 26, 'last_page' => 2, 'validity' => 123];
    }

    public function test_default_dates_custom_ranges_quick_filters_and_paging_keep_date_scope(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 00:15:00', config('app.timezone')));
        $inbox = Mockery::mock(HostingerInbox::class);
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, '2026-12-03', '2026-12-04', false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, '2026-11-01', '2026-11-30', false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 2, '2026-11-01', '2026-11-30', false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, '2026-12-03', '2026-12-03', false)->once()->andReturn($this->listing());
        $this->app->instance(HostingerInbox::class, $inbox);
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->assertSet('fromDate', '2026-12-03')->assertSet('untilDate', '2026-12-04')
            ->call('loadInbox')->set('fromDate', '2026-11-01')->set('untilDate', '2026-11-30')
            ->call('refreshInbox')->call('nextPage')->assertSet('pageNumber', 2)
            ->call('recentEmails', 'yesterday')->assertSet('pageNumber', 1)->assertSet('untilDate', '2026-12-03');
    }

    public function test_invalid_or_reversed_dates_never_connect_to_the_mailbox(): void
    {
        $this->app->instance(HostingerInbox::class, Mockery::mock(HostingerInbox::class));
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->set('fromDate', '')->call('refreshInbox')->assertHasErrors(['fromDate']);
        Livewire::test(Emails::class)->set('fromDate', '2026-12-05')->set('untilDate', '2026-12-04')
            ->call('refreshInbox')->assertHasErrors(['untilDate']);
        $this->expectException(ValidationException::class);
        app(MailboxService::class)->listing($this->hr, $this->hr->id, '', 1, '2026-02-30', '2026-12-04');
    }

    private function email(): array
    {
        return $this->listing()['messages'][0] + ['to' => $this->hr->email, 'cc' => '', 'body' => 'I accept. <script>alert(1)</script>', 'attachments' => [['index' => 0, 'name' => 'resume.pdf', 'size' => 12]]];
    }

    public function test_hr_can_read_search_page_and_download_only_their_mailbox(): void
    {
        $inbox = Mockery::mock(HostingerInbox::class);
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, today()->subDay()->toDateString(), today()->toDateString(), false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 2, today()->subDay()->toDateString(), today()->toDateString(), false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('listing')->with($this->hr->email, 'candidate@example.test', 1, today()->subDay()->toDateString(), today()->toDateString(), false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('message')->with($this->hr->email, 71, 123)->once()->andReturn($this->email());
        $inbox->shouldReceive('attachment')->with($this->hr->email, 71, 123, 0)->once()->andReturn(['name' => 'resume.pdf', 'content' => 'fake resume']);
        $this->app->instance(HostingerInbox::class, $inbox);
        $this->actingAs($this->hr);
        $this->get('/admin/emails')->assertOk()->assertSee('Your mailbox')->assertDontSee('HR mailbox');
        $page = Livewire::test(Emails::class)->assertSet('mailboxId', (string) $this->hr->id)
            ->assertDontSee($this->other->email)->call('loadInbox')->assertSee('Re: Interview')
            ->call('openMessage', 71)->assertSee('I accept.')
            ->assertDontSeeHtml('<script>alert(1)</script>')->assertSeeHtml('&lt;script&gt;')
            ->call('downloadAttachment', 0)->assertFileDownloaded('resume.pdf', 'fake resume')
            ->call('nextPage')->assertSet('pageNumber', 2)->assertSet('message', null)
            ->set('search', 'candidate@example.test')->call('refreshInbox')->assertSet('pageNumber', 1);
        $page->set('mailboxId', (string) $this->other->id)->assertForbidden();
    }

    public function test_admin_selects_active_hr_and_switching_clears_previous_email(): void
    {
        $inbox = Mockery::mock(HostingerInbox::class);
        $inbox->shouldReceive('listing')->with($this->hr->email, '', 1, today()->subDay()->toDateString(), today()->toDateString(), false)->once()->andReturn($this->listing());
        $inbox->shouldReceive('message')->with($this->hr->email, 71, 123)->once()->andReturn($this->email());
        $inbox->shouldReceive('listing')->with($this->other->email, '', 1, today()->subDay()->toDateString(), today()->toDateString(), false)->once()->andReturn(['messages' => [], 'total' => 0, 'last_page' => 1, 'validity' => 456]);
        $this->app->instance(HostingerInbox::class, $inbox);
        $this->actingAs($this->admin);
        Livewire::test(Emails::class)->assertSee('HR mailbox')->call('loadInbox')->assertSet('loaded', false)
            ->set('mailboxId', (string) $this->hr->id)->call('openMessage', 71)->assertSee('I accept.')
            ->set('mailboxId', (string) $this->other->id)->assertSet('message', null)->assertDontSee('I accept.')
            ->assertSet('loadedEmail', $this->other->email)->assertSee('No emails found.')
            ->set('mailboxId', '')->assertSet('loadedOwnerId', null)->assertSet('messages', []);
    }

    public function test_all_service_operations_reject_cross_hr_and_inactive_access_before_connecting(): void
    {
        $this->app->instance(HostingerInbox::class, Mockery::mock(HostingerInbox::class));
        $service = app(MailboxService::class);
        foreach ([
            fn () => $service->listing($this->hr, $this->other->id),
            fn () => $service->message($this->hr, $this->other->id, 71, 123),
            fn () => $service->attachment($this->hr, $this->other->id, 71, 123, 0),
            fn () => $service->listing($this->admin, $this->admin->id),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Unauthorized mailbox access succeeded.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->other->update(['is_active' => false]);
        try {
            $service->listing($this->admin, $this->other->id);
            $this->fail('Inactive mailbox allowed.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->hr->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        $service->listing($this->hr, $this->hr->id);
    }

    public function test_page_rechecks_access_after_role_revocation_and_blocks_unknown_uids(): void
    {
        $inbox = Mockery::mock(HostingerInbox::class);
        $inbox->shouldReceive('listing')->twice()->andReturn($this->listing());
        $this->app->instance(HostingerInbox::class, $inbox);
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->call('loadInbox')->call('openMessage', 999)->assertNotFound();
        $page = Livewire::test(Emails::class)->call('loadInbox');
        $this->hr->removeRole('HR Executive');
        $page->call('openMessage', 71)->assertForbidden();
    }

    public function test_failure_is_visible_and_does_not_leave_stale_content(): void
    {
        $inbox = Mockery::mock(HostingerInbox::class);
        $inbox->shouldReceive('listing')->once()->andReturn($this->listing());
        $inbox->shouldReceive('message')->once()->andReturn($this->email());
        $inbox->shouldReceive('listing')->once()->andThrow(new MailboxException('Unable to open this mailbox.'));
        $this->app->instance(HostingerInbox::class, $inbox);
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->call('loadInbox')->call('openMessage', 71)->call('refreshInbox')
            ->assertSee('Unable to open this mailbox.')->assertSet('messages', [])->assertSet('message', null)->assertSet('loaded', false);
    }

    public function test_other_roles_guests_and_inactive_users_cannot_view_inbox(): void
    {
        $this->get('/admin/emails')->assertRedirect('/admin/login');
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get('/admin/emails')->assertForbidden();
        $this->hr->update(['is_active' => false]);
        $this->actingAs($this->hr)->get('/admin/emails')->assertForbidden();
    }

    public function test_control_characters_in_search_are_rejected_without_connection(): void
    {
        $this->app->instance(HostingerInbox::class, Mockery::mock(HostingerInbox::class));
        $this->actingAs($this->hr);
        Livewire::test(Emails::class)->set('search', "test\r\nLOGOUT")->call('refreshInbox')->assertHasErrors(['search']);
    }
}
