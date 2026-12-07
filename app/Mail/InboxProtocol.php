<?php

namespace App\Mail;

use App\Exceptions\MailboxException;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;

class InboxProtocol extends ImapProtocol
{
    private float $deadline = 0;

    public function __destruct()
    {
        // Never start another network exchange during shutdown, especially after timeout.
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = false;
    }

    public function startDeadline(float $seconds): void
    {
        $this->deadline = microtime(true) + $seconds;
    }

    public function connected(): bool
    {
        return is_resource($this->stream) && ! feof($this->stream);
    }

    private function prepareIo(): void
    {
        $remaining = $this->deadline - microtime(true);
        if ($remaining <= 0 || ! is_resource($this->stream)) {
            throw new MailboxException('The mailbox took too long to respond. Try again or select a smaller date range.');
        }
        $seconds = min($remaining, (float) $this->getConnectionTimeout());
        stream_set_timeout($this->stream, (int) $seconds, max(1, (int) (($seconds - (int) $seconds) * 1000000)));
    }

    public function nextLine(Response $response): string
    {
        $this->prepareIo();
        // Buffered line reads avoid the upstream byte-by-byte reader on Windows.
        $line = fgets($this->stream);
        if ($line === false || (stream_get_meta_data($this->stream)['timed_out'] ?? false) || ! str_ends_with($line, "\n")) {
            throw new MailboxException('The mailbox took too long to respond or closed the connection. Please try again.');
        }
        $response->addResponse($line);

        return $line;
    }

    public function write(Response $response, string $data): void
    {
        $this->prepareIo();
        parent::write($response, $data);
    }
}
