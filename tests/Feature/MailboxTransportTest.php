<?php

namespace Tests\Feature;

use App\Exceptions\MailboxException;
use App\Mail\InboxClientFactory;
use App\Services\HostingerInbox;
use Illuminate\Pagination\LengthAwarePaginator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;

class MailboxTransportTest extends TestCase
{
    private function connection(): array
    {
        config(['mailbox.password' => 'test-only-secret']);
        $manager = Mockery::mock(InboxClientFactory::class);
        $client = Mockery::mock(Client::class);
        $folder = Mockery::mock(Folder::class);
        $manager->shouldReceive('make')->once()->withArgs(fn ($config) => $config['username'] === 'hr@example.test'
            && $config['password'] === 'test-only-secret' && $config['host'] === 'imap.hostinger.com'
            && $config['port'] === 993 && $config['validate_cert'] === true)->andReturn($client);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('getFolderByPath')->with('INBOX')->once()->andReturn($folder);
        $client->shouldReceive('disconnect')->once();

        return [new HostingerInbox($manager), $client, $folder];
    }

    private function message(): Message
    {
        $message = Message::fromString("From: Candidate <candidate@example.test>\r\nTo: HR <hr@example.test>\r\nSubject: =?UTF-8?B?UmU6IEludGVydmlldw==?=\r\nDate: Fri, 04 Dec 2026 09:00:00 +0530\r\nMessage-ID: <incoming@example.test>\r\nIn-Reply-To: <parent@example.test>\r\nReferences: <root@example.test> <parent@example.test>\r\nReply-To: Candidate <reply@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=parts\r\n\r\n--parts\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<p>I accept.</p><script>alert(1)</script><img src=\"https://tracker.example.test/pixel\"><p>Thank you.</p>\r\n--parts\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"../../resume.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\ncmVzdW1l\r\n--parts--\r\n");
        $message->setUid(71);

        return $message;
    }

    public static function unreadFilters(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('unreadFilters')]
    public function test_listing_fetches_only_headers_newest_first_and_preserves_flags(bool $unreadOnly): void
    {
        [$inbox, $client, $folder] = $this->connection();
        $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 123]);
        $query = Mockery::mock(WhereQuery::class);
        $folder->shouldReceive('query')->twice()->andReturn($query);
        $query->shouldReceive('leaveUnread')->once()->andReturnSelf();
        $query->shouldReceive('setFetchBody')->with(false)->once()->andReturnSelf();
        $query->shouldReceive('setFetchOrderDesc')->once()->andReturnSelf();
        $query->shouldReceive('whereUndeleted')->twice()->andReturnSelf();
        $query->shouldReceive('whereSince')->with('03-Dec-2026')->twice()->andReturnSelf();
        $query->shouldReceive('whereBefore')->with('05-Dec-2026')->twice()->andReturnSelf();
        $query->shouldReceive('whereText')->with('candidate \\"reply\\"')->twice()->andReturnSelf();
        $query->shouldReceive('whereUnseen')->times($unreadOnly ? 2 : 1)->andReturnSelf();
        $query->shouldReceive('count')->once()->andReturn(12);
        // IMAP FETCH responses may arrive in ascending or arbitrary UID order,
        // even though the query selected the newest page in descending order.
        $query->shouldReceive('paginate')->with(25, 2)->once()->andReturn(new LengthAwarePaginator([
            $this->message()->setUid(71), $this->message()->setUid(73), $this->message()->setUid(72),
        ], 28, 25, 2));
        $result = $inbox->listing('hr@example.test', 'candidate "reply"', 2, '2026-12-03', '2026-12-04', $unreadOnly);
        $this->assertSame(28, $result['total']);
        $this->assertSame(12, $result['unread_count']);
        $this->assertSame(2, $result['last_page']);
        $this->assertSame([73, 72, 71], array_column($result['messages'], 'uid'));
        $this->assertSame('Re: Interview', $result['messages'][0]['subject']);
        $this->assertStringContainsString('candidate@example.test', $result['messages'][0]['from']);
        $this->assertArrayNotHasKey('body', $result['messages'][0]);
        $this->assertSame('incoming@example.test', $result['messages'][0]['message_id']);
        $this->assertSame('root@example.test', $result['messages'][0]['thread_root']);
        $this->assertSame('reply@example.test', $result['messages'][0]['reply_to']);
        $this->assertSame('candidate@example.test', $result['messages'][0]['from_email']);
    }

    public function test_read_and_unread_flags_use_header_only_fetches_and_validate_mailbox_identity(): void
    {
        foreach ([true, false] as $read) {
            [$inbox, $client, $folder] = $this->connection();
            $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 123]);
            $query = Mockery::mock(WhereQuery::class);
            $folder->shouldReceive('query')->once()->andReturn($query);
            $query->shouldReceive('leaveUnread')->once()->andReturnSelf();
            $query->shouldReceive('setFetchBody')->with(false)->once()->andReturnSelf();
            $message = Mockery::mock(Message::class);
            $query->shouldReceive('getMessageByUid')->with(71)->once()->andReturn($message);
            $message->shouldReceive($read ? 'setFlag' : 'unsetFlag')->with('Seen')->once()->andReturn(true);
            $inbox->markRead('hr@example.test', 71, 123, $read);
        }
        [$inbox, $client, $folder] = $this->connection();
        $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 999]);
        $this->expectException(MailboxException::class);
        $inbox->markRead('hr@example.test', 71, 123, true);
    }

    public function test_conversation_search_groups_message_ids_without_subject_matching(): void
    {
        [$inbox, $client, $folder] = $this->connection();
        $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 123]);
        $query = Mockery::mock(WhereQuery::class);
        $folder->shouldReceive('query')->twice()->andReturn($query);
        $query->shouldReceive('leaveUnread')->twice()->andReturnSelf();
        $query->shouldReceive('setFetchBody')->with(false)->twice()->andReturnSelf();
        $query->shouldReceive('getMessageByUid')->with(71)->once()->andReturn($this->message());
        $query->shouldReceive('setFetchOrderDesc')->once()->andReturnSelf();
        $query->shouldReceive('whereUndeleted')->once()->andReturnSelf();
        $query->shouldReceive('orWhere')->twice()->andReturnUsing(function ($callback) use ($query) {
            $callback($query);

            return $query;
        });
        $query->shouldReceive('whereMessageId')->with('"<root@example.test>"')->once()->andReturnSelf();
        $query->shouldReceive('whereInReplyTo')->with('"<root@example.test>"')->once()->andReturnSelf();
        $query->shouldReceive('whereHeader')->with('References', '"<root@example.test>"')->once()->andReturnSelf();
        $query->shouldReceive('paginate')->with(20, 1)->once()->andReturn(new LengthAwarePaginator([$this->message()->setUid(72)], 1, 20, 1));
        $result = $inbox->conversation('hr@example.test', 71, 123);
        $this->assertCount(2, $result['messages']);
        $this->assertFalse($result['truncated']);
    }

    public function test_message_and_download_parse_real_mime_safely(): void
    {
        foreach (['message', 'attachment'] as $operation) {
            [$inbox, $client, $folder] = $this->connection();
            $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 123]);
            $client->shouldReceive('openFolder')->with('INBOX')->once();
            $protocol = Mockery::mock(ProtocolInterface::class);
            $client->shouldReceive('getConnection')->once()->andReturn($protocol);
            $protocol->shouldReceive('sizes')->with([71])->once()->andReturn(Response::empty()->setResult(1000));
            $query = Mockery::mock(WhereQuery::class);
            $folder->shouldReceive('query')->once()->andReturn($query);
            $query->shouldReceive('leaveUnread')->once()->andReturnSelf();
            $query->shouldReceive('getMessageByUid')->with(71)->once()->andReturn($this->message());
            if ($operation === 'message') {
                $result = $inbox->message('hr@example.test', 71, 123);
                $this->assertStringContainsString("I accept.\n", $result['body']);
                $this->assertStringContainsString('Thank you.', $result['body']);
                $this->assertStringNotContainsString('alert', $result['body']);
                $this->assertStringNotContainsString('tracker', $result['body']);
                $this->assertSame('resume.pdf', $result['attachments'][0]['name']);
            } else {
                $this->assertSame(['name' => 'resume.pdf', 'content' => 'resume'], $inbox->attachment('hr@example.test', 71, 123, 0));
            }
        }
    }

    public function test_uid_validity_changes_prevent_reading_the_wrong_message(): void
    {
        [$inbox, $client, $folder] = $this->connection();
        $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 456]);
        $this->expectException(MailboxException::class);
        $this->expectExceptionMessage('The mailbox has changed');
        $inbox->message('hr@example.test', 71, 123);
    }

    public function test_oversized_email_is_rejected_before_fetching_body(): void
    {
        [$inbox, $client, $folder] = $this->connection();
        $folder->shouldReceive('status')->once()->andReturn(['uidvalidity' => 123]);
        $client->shouldReceive('openFolder')->once();
        $protocol = Mockery::mock(ProtocolInterface::class);
        $client->shouldReceive('getConnection')->once()->andReturn($protocol);
        $protocol->shouldReceive('sizes')->once()->andReturn(Response::empty()->setResult([71 => 20 * 1024 * 1024]));
        $this->expectException(MailboxException::class);
        $this->expectExceptionMessage('larger than 15 MB');
        $inbox->message('hr@example.test', 71, 123);
    }

    public function test_provider_errors_never_expose_password_or_raw_exception(): void
    {
        config(['mailbox.password' => 'test-only-secret']);
        $manager = Mockery::mock(InboxClientFactory::class);
        $manager->shouldReceive('make')->andThrow(new \RuntimeException('LOGIN hr@example.test test-only-secret'));
        try {
            (new HostingerInbox($manager))->listing('hr@example.test', '', 1, '2026-12-03', '2026-12-04');
            $this->fail('Connection error was not handled.');
        } catch (MailboxException $e) {
            $this->assertStringNotContainsString('test-only-secret', $e->getMessage());
            $this->assertStringNotContainsString('LOGIN', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }
}
