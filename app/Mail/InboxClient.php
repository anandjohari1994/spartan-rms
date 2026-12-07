<?php

namespace App\Mail;

use App\Exceptions\MailboxException;
use Webklex\PHPIMAP\Client;

class InboxClient extends Client
{
    public function connect(): Client
    {
        $this->disconnect();
        $this->connection = new InboxProtocol($this->config, true, $this->encryption);
        $this->connection->startDeadline((float) config('mailbox.request_timeout', 20));
        $this->connection->setConnectionTimeout(min(8, $this->timeout));
        $this->connection->connect($this->host, $this->port);
        $this->authenticate();

        return $this;
    }

    public function checkConnection(): bool
    {
        // One connection per request: never silently reconnect and restart its time budget.
        if (! $this->isConnected()) {
            throw new MailboxException('The mailbox connection closed. Please refresh and try again.');
        }

        return false;
    }

    public function disconnect(): Client
    {
        // Closing a read-only connection needs no extra NOOP/LOGOUT round trips.
        if ($this->connection && is_resource($this->connection->stream)) {
            fclose($this->connection->stream);
            $this->connection->stream = false;
        }
        $this->active_folder = null;

        return $this;
    }
}
