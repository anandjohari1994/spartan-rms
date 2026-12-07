<?php

namespace App\Services;

use App\Exceptions\MailboxException;
use App\Models\MailboxReply;
use App\Models\User;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MailboxReplyService
{
    public function send(User $actor, int $ownerId, int $uid, int $validity, string $expectedEmail, string $token, string $body): MailboxReply
    {
        $mailboxes = app(MailboxService::class);
        $actor = $mailboxes->actor($actor);
        $owner = $mailboxes->owner($actor, $ownerId);
        abort_unless($actor->canEmailCandidates(), 403);
        abort_unless($owner->email === $expectedEmail, 409, 'Mailbox changed. Reload the page.');
        Validator::make(compact('token', 'body'), ['token' => 'required|uuid', 'body' => 'required|string|max:20000'])->validate();
        $existing = MailboxReply::where('token', $token)->first();
        if ($existing) {
            abort_unless($existing->actor_id === $actor->id && $existing->mailbox_user_id === $ownerId && $existing->mailbox_email === $owner->email, 403);

            return $existing;
        }
        // Refresh trusted headers; recipients and conversation IDs never come from form fields.
        $original = $mailboxes->message($actor, $ownerId, $uid, $validity);
        $recipient = $original['reply_to'] ?? '';
        Validator::make(['recipient' => $recipient], ['recipient' => ['required', 'email:rfc', 'max:255', 'not_regex:/[\r\n]/']])->validate();
        $settings = config('mail.mailers.invitation');
        if (($settings['transport'] ?? '') !== 'smtp' || ! config('mailbox.password')) {
            throw ValidationException::withMessages(['replyBody' => 'Configure Invitation SMTP and the mailbox password before replying.']);
        }
        $settings['username'] = $owner->email;
        $settings['password'] = config('mailbox.password');
        $settings['from'] = ['address' => $owner->email, 'name' => $owner->name];
        $settings['timeout'] = 15;
        unset($settings['url']);
        $mailer = Mail::build($settings);
        $mailer->alwaysFrom($owner->email, $owner->name);
        $subject = preg_replace('/[\r\n]+/', ' ', $original['subject']);
        $subject = mb_substr(preg_match('/^Re:/i', $subject) ? $subject : 'Re: '.$subject, 0, 240);
        $parent = $original['message_id'] ?? null;
        $references = array_values(array_unique(array_filter([...($original['references'] ?? []), $parent])));
        $messageId = Str::uuid().'@'.substr(strrchr($owner->email, '@'), 1);
        $values = [
            'token' => $token, 'actor_id' => $actor->id, 'mailbox_user_id' => $ownerId, 'mailbox_email' => $owner->email,
            'original_uid' => $uid, 'uid_validity' => $validity, 'recipient' => $recipient, 'subject' => $subject,
            'body' => trim($body), 'message_id' => $messageId, 'in_reply_to' => $parent,
            'thread_root' => $original['thread_root'] ?? "uid:{$validity}:{$uid}", 'references' => $references, 'status' => 'sending',
        ];
        // Persist the attempt before contacting SMTP. A repeated token cannot send twice.
        $reply = MailboxReply::firstOrCreate(['token' => $token], $values);
        if (! $reply->wasRecentlyCreated) {
            abort_unless($reply->actor_id === $actor->id && $reply->mailbox_user_id === $ownerId, 403);

            return $reply;
        }
        try {
            $sent = $mailer->raw($reply->body, function (Message $mail) use ($reply, $references, $parent) {
                $mail->to($reply->recipient)->subject($reply->subject);
                $headers = $mail->getSymfonyMessage()->getHeaders();
                $headers->addIdHeader('Message-ID', $reply->message_id);
                if ($parent) {
                    $headers->addIdHeader('In-Reply-To', $parent);
                }
                if ($references) {
                    $headers->addIdHeader('References', $references);
                }
            });
            if (! $sent) {
                throw new MailboxException('Email submission was cancelled.');
            }
        } catch (Throwable) {
            $reply->update(['status' => 'uncertain']);
            $this->audit($actor, $reply);

            return $reply;
        }
        // Do not wrap external SMTP delivery in a page/database transaction.
        $reply->update(['status' => 'submitted', 'submitted_at' => now()]);
        $this->audit($actor, $reply);

        return $reply;
    }

    private function audit(User $actor, MailboxReply $reply): void
    {
        app(AuditService::class)->record($actor, $reply, 'mailbox.reply_'.$reply->status, [], [
            'candidate_name' => 'Mailbox correspondent', 'candidate_email' => $reply->recipient,
            'from' => $reply->mailbox_email, 'to' => $reply->recipient, 'recipient_type' => 'To',
            'subject' => $reply->subject, 'body' => $reply->body, 'body_format' => 'plain',
            'status' => $reply->status, 'submitted_at' => $reply->submitted_at?->toIso8601String(),
            'message_id' => $reply->message_id, 'in_reply_to' => $reply->in_reply_to,
            'mailbox_user_id' => $reply->mailbox_user_id, 'reply_id' => $reply->id,
        ]);
    }
}
