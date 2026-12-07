<?php

return [
    'host' => env('MAILBOX_HOST', 'imap.hostinger.com'),
    'port' => (int) env('MAILBOX_PORT', 993),
    'encryption' => env('MAILBOX_ENCRYPTION', 'ssl'),
    'validate_cert' => true,
    // Each selected HR user's email is the username. Never use the RMS login password.
    'password' => env('MAILBOX_PASSWORD') ?: env('INVITATION_MAIL_PASSWORD'),
    'timeout' => 8,
    'request_timeout' => 20,
    'max_message_bytes' => 15 * 1024 * 1024,
];
