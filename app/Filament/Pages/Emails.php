<?php

namespace App\Filament\Pages;

use App\Exceptions\MailboxException;
use App\Models\User;
use App\Services\MailboxReplyService;
use App\Services\MailboxService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class Emails extends Page
{
    protected string $view = 'filament.pages.emails';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static string|\UnitEnum|null $navigationGroup = 'Recruitment';

    public string $mailboxId = '';

    public string $search = '';

    public string $fromDate = '';

    public string $untilDate = '';

    public bool $unreadOnly = false;

    public string $replyBody = '';

    #[Locked]
    public int $unreadCount = 0;

    #[Locked]
    public array $conversation = [];

    #[Locked]
    public bool $conversationLoaded = false;

    #[Locked]
    public bool $conversationTruncated = false;

    #[Locked]
    public bool $replyOpen = false;

    #[Locked]
    public string $replyToken = '';

    #[Locked]
    public string $replyStatus = '';

    #[Locked]
    public string $notice = '';

    #[Locked]
    public array $appliedFilters = [];

    #[Locked]
    public array $messages = [];

    #[Locked]
    public ?array $message = null;

    #[Locked]
    public int $pageNumber = 1;

    #[Locked]
    public int $lastPage = 1;

    #[Locked]
    public int $total = 0;

    #[Locked]
    public int $validity = 0;

    #[Locked]
    public ?int $loadedOwnerId = null;

    #[Locked]
    public string $loadedEmail = '';

    #[Locked]
    public string $error = '';

    #[Locked]
    public bool $loaded = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user?->is_active && $user->hasAnyRole(['Super Admin', 'HR Executive']);
    }

    public function mount(): void
    {
        $this->fromDate = today()->subDay()->toDateString();
        $this->untilDate = today()->toDateString();
        $actor = app(MailboxService::class)->actor(auth()->user());
        if (! $actor->isAdmin()) {
            $this->mailboxId = (string) $actor->id;
        }
    }

    public function hydrate(): void
    {
        app(MailboxService::class)->actor(auth()->user());
        // Recheck persisted access before processing another Livewire action.
        if ($this->loadedOwnerId !== null) {
            $owner = app(MailboxService::class)->owner(auth()->user(), $this->loadedOwnerId);
            abort_unless($owner->email === $this->loadedEmail, 409, 'Mailbox changed. Reload this page.');
        }
    }

    public function updatedMailboxId(): void
    {
        $this->search = '';
        $this->refreshInbox();
    }

    public function updatedUnreadOnly(): void
    {
        $this->refreshInbox();
    }

    public function refreshInbox(): void
    {
        $this->pageNumber = 1;
        $this->loadInbox();
    }

    public function recentEmails(string $period = 'recent'): void
    {
        abort_unless(in_array($period, ['today', 'yesterday', 'recent'], true), 422);
        $this->fromDate = $period === 'today' ? today()->toDateString() : today()->subDay()->toDateString();
        $this->untilDate = $period === 'yesterday' ? today()->subDay()->toDateString() : today()->toDateString();
        $this->refreshInbox();
    }

    public function loadInbox(): void
    {
        $this->reset('messages', 'message', 'error', 'total', 'lastPage', 'validity', 'loadedOwnerId', 'loadedEmail', 'loaded');
        $this->resetReader();
        $this->unreadCount = 0;
        $service = app(MailboxService::class);
        $actor = $service->actor(auth()->user());
        if ($this->mailboxId === '' && $actor->isAdmin()) {
            return;
        }
        $owner = $service->owner($actor, (int) $this->mailboxId);
        $this->validate([
            'search' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
            'fromDate' => ['required', 'date_format:Y-m-d'],
            'untilDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:fromDate'],
        ]);
        $filters = [$this->search, $this->fromDate, $this->untilDate, $this->unreadOnly];
        if ($filters !== $this->appliedFilters) {
            $this->pageNumber = 1;
        }
        $this->appliedFilters = $filters;
        $this->loadedOwnerId = $owner->id;
        $this->loadedEmail = $owner->email;
        $this->perform(function () use ($service, $actor, $owner) {
            $result = $service->listing($actor, $owner->id, $this->search, $this->pageNumber, $this->fromDate, $this->untilDate, $this->unreadOnly);
            $this->messages = array_values($result['messages']);
            $this->total = $result['total'];
            $this->lastPage = $result['last_page'];
            $this->validity = $result['validity'];
            $this->unreadCount = $result['unread_count'] ?? 0;
            $this->loaded = true;
        });
    }

    public function previousPage(): void
    {
        $this->pageNumber = max(1, $this->pageNumber - 1);
        $this->loadInbox();
    }

    public function nextPage(): void
    {
        $this->pageNumber = min($this->lastPage, $this->pageNumber + 1);
        $this->loadInbox();
    }

    public function openMessage(int $uid): void
    {
        $this->assertMailboxContext();
        $threadIds = array_column(array_filter($this->conversation, fn ($item) => $item['direction'] === 'received'), 'uid');
        abort_unless(in_array($uid, array_merge(array_column($this->messages, 'uid'), $threadIds), true), 404);
        $this->message = null;
        $this->resetReader();
        $this->perform(function () use ($uid) {
            $this->message = app(MailboxService::class)->message(auth()->user(), $this->loadedOwnerId, $uid, $this->validity);
        });
    }

    public function closeMessage(): void
    {
        $this->message = null;
        $this->resetReader();
    }

    private function resetReader(): void
    {
        $this->reset('conversation', 'conversationLoaded', 'conversationTruncated', 'replyOpen', 'replyToken', 'replyBody', 'replyStatus', 'notice');
        $this->resetValidation();
    }

    public function markMessageRead(bool $read): void
    {
        $this->assertMailboxContext();
        abort_unless($this->message, 404);
        $this->perform(function () use ($read) {
            $uid = $this->message['uid'];
            app(MailboxService::class)->markRead(auth()->user(), $this->loadedOwnerId, $uid, $this->validity, $read);
            $this->message['unread'] = ! $read;
            // Recount on the provider, including status changes made in another client.
            // Keep the open message/reply draft while refreshing its list behind the reader.
            [$search, $from, $until, $unread] = $this->appliedFilters;
            if ($unread) {
                $this->pageNumber = 1;
            }
            $result = app(MailboxService::class)->listing(auth()->user(), $this->loadedOwnerId, $search, $this->pageNumber, $from, $until, $unread);
            $this->messages = array_values($result['messages']);
            $this->unreadCount = $result['unread_count'];
            $this->total = $result['total'];
            $this->lastPage = $result['last_page'];
            $this->notice = $read ? 'Marked as read in Hostinger.' : 'Marked as unread in Hostinger.';
        });
    }

    public function loadConversation(): void
    {
        $this->assertMailboxContext();
        abort_unless($this->message, 404);
        $this->perform(function () {
            $result = app(MailboxService::class)->conversation(auth()->user(), $this->loadedOwnerId, $this->message['uid'], $this->validity);
            $this->conversation = $result['messages'];
            $this->conversationTruncated = $result['truncated'];
            $this->conversationLoaded = true;
        });
    }

    public function startReply(): void
    {
        $this->assertMailboxContext();
        abort_unless(auth()->user()->canEmailCandidates() && $this->message, 403);
        if ($this->replyStatus === 'uncertain' || $this->replyStatus === 'sending') {
            $this->error = 'Check the mail provider before creating another reply. The previous submission is unconfirmed.';

            return;
        }
        if (! filter_var($this->message['reply_to'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $this->error = 'This message has no valid reply address.';

            return;
        }
        if (! $this->replyOpen) {
            $this->replyToken = (string) Str::uuid();
            $this->replyBody = '';
        }
        $this->replyOpen = true;
    }

    public function cancelReply(): void
    {
        $this->replyOpen = false;
        $this->replyBody = '';
    }

    public function sendReply(): void
    {
        $this->assertMailboxContext();
        abort_unless($this->message && $this->replyOpen && $this->replyToken, 403);
        $this->validate(['replyBody' => 'required|string|max:20000']);
        $this->perform(function () {
            $reply = app(MailboxReplyService::class)->send(auth()->user(), $this->loadedOwnerId, $this->message['uid'], $this->validity, $this->loadedEmail, $this->replyToken, $this->replyBody);
            $this->replyStatus = $reply->status;
            if ($reply->status === 'submitted') {
                $this->notice = 'Reply submitted to the mail provider and saved in conversation history.';
                $this->replyOpen = false;
                $this->replyBody = '';
                $this->conversationLoaded = false;
                $this->conversation = [];
            } else {
                $this->error = 'Reply delivery is unconfirmed. Check the mail provider before trying again; automatic resend is blocked.';
            }
        });
    }

    public function downloadAttachment(int $index): mixed
    {
        $this->assertMailboxContext();
        abort_unless($this->message && in_array($index, array_column($this->message['attachments'], 'index'), true), 404);

        return $this->perform(function () use ($index) {
            $file = app(MailboxService::class)->attachment(auth()->user(), $this->loadedOwnerId, $this->message['uid'], $this->validity, $index);

            return response()->streamDownload(fn () => print ($file['content']), $file['name'], [
                'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    private function assertMailboxContext(): void
    {
        abort_unless($this->loadedOwnerId && (int) $this->mailboxId === $this->loadedOwnerId && $this->validity > 0, 403);
        $owner = app(MailboxService::class)->owner(auth()->user(), $this->loadedOwnerId);
        abort_unless($owner->email === $this->loadedEmail, 409);
    }

    private function perform(callable $callback): mixed
    {
        $this->error = '';
        $key = 'mailbox:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, 60)) {
            $this->error = 'Please wait a minute before refreshing the mailbox again.';

            return null;
        }
        RateLimiter::hit($key, 60);
        try {
            return $callback();
        } catch (MailboxException $exception) {
            $this->error = $exception->getMessage();

            return null;
        } catch (ValidationException $exception) {
            $this->error = collect($exception->errors())->flatten()->first() ?? 'Please check the reply details.';

            return null;
        }
    }

    protected function getViewData(): array
    {
        $actor = app(MailboxService::class)->actor(auth()->user());
        $emails = array_column($this->messages, 'from_email');
        $emails[] = $this->message['from_email'] ?? '';

        return [
            'candidateLinks' => app(MailboxService::class)->candidates($actor, $emails),
            'canReply' => $actor->canEmailCandidates(),
            'isAdmin' => $actor->isAdmin(),
            'ownEmail' => $actor->email,
            'mailboxUsers' => $actor->isAdmin() ? User::role('HR Executive')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']) : collect(),
        ];
    }
}
