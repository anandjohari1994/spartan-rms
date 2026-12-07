<?php

namespace App\Services;

use App\Exceptions\MailboxException;
use App\Mail\InboxClientFactory;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Throwable;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Message;

class HostingerInbox
{
    public function __construct(private InboxClientFactory $clients) {}

    public function listing(string $email, string $search, int $page, string $fromDate, string $untilDate, bool $unreadOnly = false): array
    {
        return $this->connected($email, function (Client $client, Folder $folder) use ($search, $page, $fromDate, $untilDate, $unreadOnly) {
            $validity = $this->validity($folder);
            $query = $folder->query()->leaveUnread()->setFetchBody(false)->setFetchOrderDesc()->whereUndeleted();
            // IMAP SINCE includes the start; BEFORE excludes the following day.
            $query->whereSince(CarbonImmutable::parse($fromDate)->format('d-M-Y'))
                ->whereBefore(CarbonImmutable::parse($untilDate)->addDay()->format('d-M-Y'));
            if ($search !== '') {
                $query->whereText(addcslashes($search, '\\"'));
            }
            // Build a separate query: the library stores conditions in a mutable collection.
            $unreadQuery = $folder->query()->whereUndeleted()->whereUnseen()
                ->whereSince(CarbonImmutable::parse($fromDate)->format('d-M-Y'))
                ->whereBefore(CarbonImmutable::parse($untilDate)->addDay()->format('d-M-Y'));
            if ($search !== '') {
                $unreadQuery->whereText(addcslashes($search, '\\"'));
            }
            $unreadCount = $unreadQuery->count();
            if ($unreadOnly) {
                $query->whereUnseen();
            }
            $messages = $query->paginate(25, $page);
            $items = $messages->items();
            // FETCH response order is chosen by the server, independently of the
            // descending UID selection used for pagination. Restore arrival order.
            usort($items, fn (Message $a, Message $b) => (int) $b->uid <=> (int) $a->uid);

            return [
                'messages' => array_map(fn (Message $message) => $this->summary($message), $items),
                'total' => $messages->total(),
                'last_page' => max(1, $messages->lastPage()),
                'validity' => $validity,
                'unread_count' => $unreadCount,
            ];
        });
    }

    public function markRead(string $email, int $uid, int $validity, bool $read): void
    {
        $this->connected($email, function (Client $client, Folder $folder) use ($uid, $validity, $read) {
            if ($this->validity($folder) !== $validity) {
                throw new MailboxException('The mailbox has changed. Refresh before changing read status.');
            }
            $message = $folder->query()->leaveUnread()->setFetchBody(false)->getMessageByUid($uid);
            $success = $read ? $message->setFlag('Seen') : $message->unsetFlag('Seen');
            if (! $success) {
                throw new MailboxException('Read status could not be updated. Please refresh and try again.');
            }
        });
    }

    public function conversation(string $email, int $uid, int $validity): array
    {
        return $this->connected($email, function (Client $client, Folder $folder) use ($uid, $validity) {
            if ($this->validity($folder) !== $validity) {
                throw new MailboxException('The mailbox has changed. Refresh before opening the conversation.');
            }
            $original = $folder->query()->leaveUnread()->setFetchBody(false)->getMessageByUid($uid);
            $anchor = $this->summary($original);
            $root = $anchor['thread_root'];
            if (! $root) {
                return ['anchor' => $anchor, 'messages' => [$anchor], 'truncated' => false];
            }
            $query = $folder->query()->leaveUnread()->setFetchBody(false)->setFetchOrderDesc()->whereUndeleted();
            $needle = '"<'.$root.'>"';
            $query->orWhere(fn ($q) => $q->whereMessageId($needle)->orWhere(fn ($q) => $q->whereInReplyTo($needle)->whereHeader('References', $needle)));
            $results = $query->paginate(20, 1);
            $items = [];
            foreach ($results->items() as $message) {
                $item = $this->summary($message);
                if ($item['thread_root'] === $root || in_array($root, $item['references'], true) || $item['message_id'] === $root) {
                    $items[$item['uid']] = $item;
                }
            }
            $items[$uid] = $anchor;

            return ['anchor' => $anchor, 'messages' => array_values($items), 'truncated' => $results->total() > 20];
        });
    }

    public function message(string $email, int $uid, int $validity): array
    {
        return $this->connected($email, function (Client $client, Folder $folder) use ($uid, $validity) {
            $message = $this->fetchMessage($client, $folder, $uid, $validity);
            $attachments = [];
            foreach ($message->getAttachments()->values() as $index => $attachment) {
                $attachments[] = ['index' => $index, 'name' => $this->filename($attachment->name), 'size' => (int) $attachment->size];
            }

            return $this->summary($message) + [
                'to' => $this->decodeHeader((string) $message->to),
                'cc' => $this->decodeHeader((string) $message->cc),
                'body' => $message->getTextBody() ?: $this->plainText($message->getHTMLBody() ?? ''),
                'attachments' => $attachments,
            ];
        });
    }

    public function attachment(string $email, int $uid, int $validity, int $index): array
    {
        return $this->connected($email, function (Client $client, Folder $folder) use ($uid, $validity, $index) {
            $message = $this->fetchMessage($client, $folder, $uid, $validity);
            $attachment = $message->getAttachments()->values()->get($index);
            if (! $attachment) {
                throw new MailboxException('This attachment is no longer available. Refresh the inbox.');
            }

            return ['name' => $this->filename($attachment->name), 'content' => (string) $attachment->content];
        });
    }

    protected function connected(string $email, callable $callback): mixed
    {
        if (! config('mailbox.password')) {
            throw new MailboxException('Inbox password is not configured. Set MAILBOX_PASSWORD or INVITATION_MAIL_PASSWORD in the server environment.');
        }
        $client = null;
        $originalLimit = (int) ini_get('max_execution_time');
        // Windows includes network waits in PHP's execution limit. The socket deadline
        // below ends the operation first; this margin permits cleanup and a safe response.
        if ($originalLimit > 0) {
            set_time_limit(max($originalLimit, 60));
        }
        try {
            $client = $this->clients->make([
                'host' => config('mailbox.host'), 'port' => config('mailbox.port'),
                'protocol' => 'imap', 'encryption' => config('mailbox.encryption'),
                'validate_cert' => true, 'username' => $email, 'password' => config('mailbox.password'),
                'authentication' => null, 'timeout' => config('mailbox.timeout', 15),
            ]);
            $client->connect();
            $folder = $client->getFolderByPath('INBOX');

            return $callback($client, $folder);
        } catch (MailboxException $exception) {
            throw $exception;
        } catch (Throwable) {
            // Provider exceptions can contain account details. Do not expose or log them.
            throw new MailboxException('Unable to open this mailbox. Check that the HR email exists in Hostinger, its mailbox password matches the server configuration, and IMAP is reachable.');
        } finally {
            try {
                $client?->disconnect();
            } catch (Throwable) {
                // A failed disconnect must not replace a successful read or a safe error.
            }
            if ($originalLimit > 0) {
                set_time_limit($originalLimit);
            }
        }
    }

    protected function validity(Folder $folder): int
    {
        $validity = (int) ($folder->status()['uidvalidity'] ?? 0);
        if ($validity <= 0) {
            throw new MailboxException('Unable to identify the inbox. Please refresh and try again.');
        }

        return $validity;
    }

    protected function fetchMessage(Client $client, Folder $folder, int $uid, int $validity): Message
    {
        if ($this->validity($folder) !== $validity) {
            throw new MailboxException('The mailbox has changed. Refresh the inbox before opening this email.');
        }
        $client->openFolder('INBOX');
        $sizes = $client->getConnection()->sizes([$uid])->validatedData();
        $size = is_array($sizes) ? (int) ($sizes[$uid] ?? 0) : (int) $sizes;
        if ($size <= 0) {
            throw new MailboxException('This email is no longer available. Refresh the inbox.');
        }
        if ($size > config('mailbox.max_message_bytes')) {
            throw new MailboxException('This email is larger than 15 MB. Please open it in Hostinger Webmail.');
        }

        return $folder->query()->leaveUnread()->getMessageByUid($uid);
    }

    protected function summary(Message $message): array
    {
        $date = $message->date->first();
        $references = $this->messageIds((string) $message->references);
        $id = $this->messageIds((string) $message->message_id)[0] ?? null;
        $parent = $this->messageIds((string) $message->in_reply_to)[0] ?? null;
        $from = $message->from->first();
        $replyTo = $message->reply_to->first();

        return [
            'uid' => (int) $message->uid,
            'subject' => $this->decodeHeader((string) $message->subject) ?: '(No subject)',
            'from' => $this->decodeHeader((string) $message->from),
            'date' => $date instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone(config('app.timezone')))->format('d M Y, h:i A') : '',
            'unread' => ! $message->hasFlag('seen'),
            'from_email' => $from instanceof Address ? $from->mail : '',
            'reply_to' => $replyTo instanceof Address ? $replyTo->mail : ($from instanceof Address ? $from->mail : ''),
            'message_id' => $id, 'in_reply_to' => $parent, 'references' => $references,
            'thread_root' => $references[0] ?? $parent ?? $id,
            'timestamp' => $date instanceof \DateTimeInterface ? $date->getTimestamp() : 0,
        ];
    }

    public function messageIds(string $value): array
    {
        $ids = preg_split('/[\s<>,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);

        return array_slice(array_values(array_unique(array_filter($ids, fn ($id) => strlen($id) <= 240 && preg_match('/^[^\s<>"\\\\]+@[^\s<>"\\\\]+$/D', $id)))), -30);
    }

    public function plainText(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            foreach ($xpath->query('//script|//style|//iframe|//object|//head') as $node) {
                $node->parentNode?->removeChild($node);
            }
            foreach ($xpath->query('//br|//p|//div|//li|//tr|//h1|//h2|//h3') as $node) {
                $node->appendChild($document->createTextNode("\n"));
            }

            return trim($document->textContent);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    protected function filename(?string $name): string
    {
        $name = basename(str_replace('\\', '/', $this->decodeHeader($name ?? '')));
        $name = preg_replace('/[^a-zA-Z0-9._ -]/', '_', $name);

        return substr(trim($name, '. '), 0, 180) ?: 'attachment';
    }

    protected function decodeHeader(string $value): string
    {
        // The library's default UTF-8 decoder can leave MIME words encoded without ext-imap.
        return str_contains($value, '=?') ? (iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $value) : $value;
    }
}
