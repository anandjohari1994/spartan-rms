<?php

namespace App\Mail;

use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;

class InboxClientFactory
{
    public function make(array $settings): Client
    {
        return new InboxClient((new ClientManager)->make($settings)->getConfig());
    }
}
