<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class RecruitmentMailer
{
    public function fromAddress(string $profile, ?User $actor = null): string
    {
        if ($actor && ! $actor->isAdmin() && $actor->hasRole('HR Executive')) {
            return trim((string) $actor->email);
        }

        return trim((string) config("mail.mailers.{$profile}.from.address"));
    }

    public function forUser(User $actor, string $profile): Mailer
    {
        abort_unless($actor->canEmailCandidates(), 403);
        if (! in_array($profile, ['invitation', 'careers', 'hr'], true)) {
            throw new \InvalidArgumentException('Unknown recruitment mail profile.');
        }
        // Administrators retain the configured account, even if they also have the HR role.
        if ($actor->isAdmin()) {
            return Mail::mailer($profile);
        }

        $address = $this->fromAddress($profile, $actor);
        if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['mail' => 'Your HR user profile must have a valid email address before sending.']);
        }
        $settings = config("mail.mailers.{$profile}");
        if (($settings['transport'] ?? null) !== 'smtp') {
            throw ValidationException::withMessages(['mail' => "Configure SMTP for the {$profile} account before sending from an HR user's mailbox."]);
        }
        // Build an uncached instance; never change shared configuration or reuse another user's SMTP session.
        $settings['username'] = $address;
        $settings['from']['address'] = $address;
        $mailer = Mail::build($settings);
        // MailManager::build() does not apply the configured From address itself.
        $mailer->alwaysFrom($address, $settings['from']['name'] ?? null);

        return $mailer;
    }
}
