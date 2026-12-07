<?php

namespace Tests\Feature;

use App\Exceptions\MailboxException;
use App\Mail\InboxProtocol;
use Tests\TestCase;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\Response;

class MailboxProtocolTest extends TestCase
{
    public function test_buffered_reads_preserve_crlf_and_binary_literal_boundaries_without_noop(): void
    {
        $protocol = new InboxProtocol(Config::make([]));
        $protocol->stream = fopen('php://temp', 'r+');
        $literal = "A\0B\r\nSecond line\r\n";
        fwrite($protocol->stream, '* 1 FETCH (UID 71 BODY[] {'.strlen($literal)."}\r\n".$literal.")\r\nA1 OK done\r\n");
        rewind($protocol->stream);
        $protocol->startDeadline(2);
        $this->assertTrue($protocol->connected());
        $this->assertSame(0, ftell($protocol->stream), 'Connection check must not send NOOP.');
        $response = Response::empty();
        $tokens = [];
        $this->assertFalse($protocol->readLine($response, $tokens, 'A1'));
        $this->assertSame($literal, $tokens[2][3]);
        $this->assertTrue($protocol->readLine($response, $tokens, 'A1'));
        fclose($protocol->stream);
    }

    public function test_expired_deadline_stops_reads_before_php_execution_limit(): void
    {
        $protocol = new InboxProtocol(Config::make([]));
        $protocol->stream = fopen('php://temp', 'r+');
        $protocol->startDeadline(-1);
        try {
            $protocol->nextLine(Response::empty());
            $this->fail('Expired request deadline was ignored.');
        } catch (MailboxException $exception) {
            $this->assertStringContainsString('too long', $exception->getMessage());
        } finally {
            fclose($protocol->stream);
        }
    }

    public function test_stalled_socket_returns_a_handled_timeout(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $socket = stream_socket_client('tcp://'.stream_socket_get_name($server, false));
        $peer = stream_socket_accept($server, 1);
        $protocol = new InboxProtocol(Config::make([]));
        $protocol->stream = $socket;
        $protocol->startDeadline(0.1);
        $started = microtime(true);
        try {
            $protocol->nextLine(Response::empty());
            $this->fail('Stalled socket was not interrupted.');
        } catch (MailboxException $exception) {
            $this->assertStringContainsString('too long', $exception->getMessage());
            $this->assertLessThan(1, microtime(true) - $started);
        } finally {
            fclose($socket);
            fclose($peer);
            fclose($server);
        }
    }
}
