<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Candidate;
use App\Models\MailboxReply;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

class MailboxService
{
    public function __construct(private HostingerInbox $inbox) {}

    public function actor(User $actor): User
    {
        $actor = User::find($actor->getKey());
        abort_unless($actor?->is_active && $actor->hasAnyRole(['Super Admin', 'HR Executive']), 403);

        return $actor;
    }

    public function owner(User $actor, int $ownerId): User
    {
        $actor = $this->actor($actor);
        abort_unless($actor->isAdmin() || $ownerId === $actor->id, 403);
        $owner = User::role('HR Executive')->where('is_active', true)->find($ownerId);
        abort_unless($owner, 403);
        Validator::make(['email' => $owner->email], ['email' => ['required', 'email:rfc']])->validate();

        return $owner;
    }

    public function listing(User $actor, int $ownerId, string $search = '', int $page = 1, ?string $fromDate = null, ?string $untilDate = null, bool $unreadOnly = false): array
    {
        $owner = $this->owner($actor, $ownerId);
        $fromDate ??= today()->subDay()->toDateString();
        $untilDate ??= today()->toDateString();
        Validator::make(compact('search', 'page', 'fromDate', 'untilDate'), [
            'search' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
            'page' => ['integer', 'min:1', 'max:100000'],
            'fromDate' => ['required', 'date_format:Y-m-d'],
            'untilDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:fromDate'],
        ])->validate();

        return $this->inbox->listing($owner->email, trim($search), $page, $fromDate, $untilDate, $unreadOnly);
    }

    public function message(User $actor, int $ownerId, int $uid, int $validity): array
    {
        $owner = $this->owner($actor, $ownerId);
        abort_unless($uid > 0 && $validity > 0, 422);

        return $this->inbox->message($owner->email, $uid, $validity);
    }

    public function attachment(User $actor, int $ownerId, int $uid, int $validity, int $index): array
    {
        $owner = $this->owner($actor, $ownerId);
        abort_unless($uid > 0 && $validity > 0 && $index >= 0, 422);

        return $this->inbox->attachment($owner->email, $uid, $validity, $index);
    }

    public function markRead(User $actor, int $ownerId, int $uid, int $validity, bool $read): void
    {
        $owner = $this->owner($actor, $ownerId);
        abort_unless($uid > 0 && $validity > 0, 422);
        $this->inbox->markRead($owner->email, $uid, $validity, $read);
    }

    public function candidates(User $actor, array $emails): array
    {
        $actor = $this->actor($actor);
        $emails = array_values(array_unique(array_filter(array_map('strtolower', $emails))));
        if (! $emails) {
            return [];
        }

        return Candidate::visibleTo($actor)->whereIn(\DB::raw('LOWER(email)'), $emails)
            ->get(['id', 'full_name', 'candidate_code', 'email'])->groupBy(fn ($candidate) => strtolower($candidate->email))->toArray();
    }

    public function conversation(User $actor, int $ownerId, int $uid, int $validity): array
    {
        $owner = $this->owner($actor, $ownerId);
        abort_unless($uid > 0 && $validity > 0, 422);
        $thread = $this->inbox->conversation($owner->email, $uid, $validity);
        $anchor = $thread['anchor'];
        $root = $anchor['thread_root'] ?: "uid:{$validity}:{$uid}";
        $ids = array_values(array_filter(array_unique([...$anchor['references'], $anchor['message_id'], $anchor['in_reply_to']])));
        $items = array_map(fn ($item) => $item + ['direction' => 'received', 'key' => 'inbox-'.$item['uid']], $thread['messages']);
        $replies = MailboxReply::where('mailbox_user_id', $ownerId)->where('mailbox_email', $owner->email)
            ->where(function ($query) use ($root, $ids) {
                $query->where('thread_root', $root)->orWhereIn('message_id', $ids)->orWhereIn('in_reply_to', $ids);
            })->orderByDesc('id')->limit(51)->get();
        foreach ($replies->take(50) as $reply) {
            $items[] = [
                'key' => 'reply-'.$reply->id, 'direction' => 'sent', 'subject' => $reply->subject,
                'from' => $reply->mailbox_email, 'to' => $reply->recipient, 'body' => $reply->body,
                'date' => $reply->created_at->format('d M Y, h:i A'), 'timestamp' => $reply->created_at->timestamp,
                'status' => $reply->status, 'message_id' => $reply->message_id,
            ];
        }
        // Only show audited messages from this mailbox to this participant, never
        // another candidate's record just because a supplied header mentions its ID.
        $logs = ActivityLog::whereIn('event', ['candidate.email_submitted', 'offer.submitted'])
            ->where('new_values->from', $owner->email)->where('new_values->candidate_email', $anchor['from_email'])
            ->whereIn('new_values->message_id', array_merge($ids, array_map(fn ($id) => '<'.$id.'>', $ids)))
            ->orderByDesc('id')->limit(30)->get();
        foreach ($logs as $log) {
            $values = $log->new_values;
            $items[] = [
                'key' => 'audit-'.$log->id, 'direction' => 'sent', 'subject' => $values['subject'] ?? '',
                'from' => $values['from'], 'to' => $values['candidate_email'],
                'body' => ($values['body_format'] ?? 'plain') === 'html' ? $this->inbox->plainText($values['body'] ?? '') : ($values['body'] ?? ''),
                'date' => $log->created_at->format('d M Y, h:i A'), 'timestamp' => $log->created_at->timestamp,
                'status' => 'submitted', 'message_id' => $values['message_id'],
            ];
        }
        usort($items, fn ($a, $b) => [$a['timestamp'], $a['key']] <=> [$b['timestamp'], $b['key']]);

        return ['messages' => $items, 'truncated' => $thread['truncated'] || $replies->count() > 50];
    }
}
