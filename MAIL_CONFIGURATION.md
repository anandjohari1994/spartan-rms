# Mail accounts

The application uses three independent mailers. Sender selection is based on the email template's round, not the subject or candidate's latest status.

| Email | Mailer | Environment prefix | Default sender |
| --- | --- | --- | --- |
| Round 1 templates (invitation and cleared) | `invitation` | `INVITATION_MAIL_` | invitation@spartaninfosoft.com |
| Round 2, Round 3, custom candidate messages, and other application emails | `careers` | `MAIL_` | careers@spartaninfosoft.com |
| Offer letters | `hr` | `HR_MAIL_` | hr@spartaninfosoft.com |

Each profile has its own `MAILER`, `SCHEME`, `HOST`, `PORT`, `USERNAME`, `PASSWORD`, `FROM_ADDRESS`, and `FROM_NAME`. See `.env.example` for all keys. `MAIL_MAILER` controls the careers transport; Laravel's default mailer is `careers`. It must contain a transport such as `smtp` or `log`, not the name `careers`.

For recruitment emails initiated by an **HR Executive**, the sending user's saved email address replaces both the SMTP username and From address. Round 1 retains `INVITATION_MAIL_PASSWORD`; Round 2/3 and custom candidate messages retain `MAIL_PASSWORD`; offer letters retain `HR_MAIL_PASSWORD`. Each profile retains its host, port, scheme, timeout and sender display name. HR sending requires SMTP and a valid user email. The mailbox must exist at that SMTP provider and accept the corresponding configured password; the RMS login password is never used. This does not provision or change mailbox passwords.

**Super Admin** sends and resends retain the profile's configured username and From address, including users holding both roles. The sender is the user performing the action, not the candidate's assigned HR. Each HR send builds a separate mailer without changing shared configuration or cached admin mailers. Candidate From/To previews and new activity entries reflect the selected sender. Background/general application email outside these recruitment actions continues to use the existing careers default.

Enter the SMTP host, port, username and password for each mailbox, then set its `MAILER` to `smtp`. Use `SCHEME=smtps` for implicit TLS (typically port 465); `SCHEME=smtp` or `null` uses SMTP with automatic STARTTLS when offered (typically port 587). Credentials are independent: invitation and HR do not fall back to the careers username or password. Keep passwords only in the untracked `.env` or deployment secret store.

The local environment's existing HR SMTP settings were moved to `HR_MAIL_*`. Careers and Invitation start in `log` mode with empty passwords until their accounts are configured. The application blocks candidate and offer sending through `log` or `array` transports, so these cannot be reported as delivered.

`MAIL_TO_ADDRESS` remains an optional company To mailbox for candidate BCC emails. When blank, To uses the selected sender. The admin preview shows both From and To. Candidate recipients stay in BCC; offer letters are addressed individually to each candidate.

For new candidate email submissions, Administration → Activity logs records each candidate's name and email address, From and company To addresses, rendered subject and message source, body format, sending admin, submission time, and batch reference. Filter Activity type to Candidate email submitted and use Details to read the content. Search by candidate name, email, or subject. These are snapshots, so later candidate or template edits do not change them. Submission means the provider accepted the message, not confirmed inbox delivery. The email audit persists even if subsequent interview scheduling fails. Older activity entries retain their original recorded fields. No extra To/CC recipient is needed for tracking, and candidate addresses remain private in BCC.

After environment changes, run `php artisan config:clear` for local development, or rebuild the production configuration with `php artisan config:cache`. Restart long-running queue workers if used. No database migration is required. Verify delivery only after all selected accounts are configured.

Tests use in-memory transports and do not send real email:

`php vendor/phpunit/phpunit/phpunit --filter="RecruitmentMailerTest|CandidateOutreachTest|EmailTemplateTest|OfferLetterTest" --no-progress`

## Incoming emails

Recruitment → **Emails** (`/admin/emails`) reads the selected HR mailbox's INBOX directly over IMAP. HR Executives can only access their own saved email address. Super Admins can select any active HR Executive; mailbox access is checked on the server for listing, reading and attachment downloads. Inactive users and other roles cannot access the page. An account with both roles follows the admin selection rules.

Hostinger settings: `MAILBOX_HOST=imap.hostinger.com`, `MAILBOX_PORT=993`, `MAILBOX_ENCRYPTION=ssl`. TLS certificate validation is always enabled. `MAILBOX_PASSWORD` is optional and falls back to `INVITATION_MAIL_PASSWORD` when blank. Every HR mailbox must exist in Hostinger and accept this shared mailbox password, matching the existing HR SMTP credential model. The system does not create mailboxes or change provider passwords. SMTP and RMS login passwords are otherwise unaffected. Hostinger configuration reference: https://www.hostinger.com/support/1575756-how-to-get-email-account-configuration-details-for-hostinger-email/

The inbox uses a compact mail layout with a separate message reader, search, newest-first paging (25 messages), and attachment downloads. It initially searches yesterday and today using the application timezone. From/To dates are inclusive; quick filters select Today, Yesterday or Last 2 days. Date filtering is sent to Hostinger with IMAP SINCE/BEFORE before fetching page headers; dates refer to the provider's received-date calendar. Search includes headers and message text. Changing filters resets pagination.

Inbox connections use buffered response reads and avoid repeated NOOP connection probes. Socket operations have an eight-second wait limit and a twenty-second request deadline. PHP's execution allowance is temporarily given cleanup margin on Windows, then restored; stalled connections return a safe retry message rather than waiting for a fatal execution timeout. No vendor files are modified.

Opening emails leaves read/unread flags unchanged. The Unread checkbox filters the current date/search range and shows its unread count. Explicit Mark as read / Mark as unread buttons update Hostinger and refresh the count. Matching candidate profile links appear in the message reader only for candidates the logged-in actor may view; duplicate email matches remain separate links.

Reply sends a plain-text response to the original Reply-To (or sender) address shown in the composer. It uses Invitation SMTP host/port/encryption, the selected mailbox's email as username and From, and the inbox password (`MAILBOX_PASSWORD` or its invitation fallback). This applies to admins replying on an HR mailbox's behalf too; other recruitment sender rules are unchanged. The actor must have candidate email permissions. Each reply has a unique persistent submission token, preventing double-clicks or retries from sending duplicates. Unconfirmed SMTP attempts are retained and blocked from automatic resend. Reply body, recipient, sender, threading headers and delivery status are stored in `mailbox_replies`; Activity logs has reply submission and unconfirmed-delivery filters. Provider acceptance does not prove inbox delivery.

View conversation combines up to 20 related INBOX message headers, 50 RMS mailbox replies, and matching RMS recruitment audit entries. It matches Message-ID / In-Reply-To / References, not subject alone. Messages are shown oldest-first; inbox bodies are fetched only when opened. Outgoing history is restricted to the selected mailbox and participant. New recruitment emails now record their Message-ID. Older audit entries without message IDs and messages sent outside RMS cannot always be linked and are not included. Replies are recorded in RMS history; this feature does not append a second copy into Hostinger's Sent folder.

Incoming message bodies are not persisted. Messages above 15 MB must be opened in Hostinger Webmail. HTML is shown as escaped text; external images and active content are not loaded. Attachments are downloaded as files, never executed or saved under server-supplied paths. Mailbox connection failures are displayed without provider exception details or credentials.

Replies appear in the mailbox they were addressed to. Emails originally sent by a Super Admin using invitation/careers/hr shared accounts will receive replies in those shared accounts, not automatically in an HR user's inbox. This menu selects HR user mailboxes only. Outgoing email audit snapshots remain in Activity logs.

Deploy the `2026_12_07_120000_create_mailbox_replies_table` migration, Composer dependencies and compiled frontend assets, then clear/rebuild the configuration cache. No PHP IMAP extension is required. Inbox tests use fake IMAP connections and SMTP transports: `php artisan test --filter=Mailbox`.
