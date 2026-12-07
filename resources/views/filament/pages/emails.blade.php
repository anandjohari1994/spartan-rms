<x-filament-panels::page>
    <div wire:init="loadInbox" class="rms-mail">
        <div class="rms-mail-topbar">
            <div class="rms-mail-title"><x-filament::icon icon="heroicon-o-envelope" class="h-6 w-6" /><span>Mail</span></div>
            <form wire:submit="refreshInbox" class="rms-mail-search">
                <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-5 w-5" />
                <input aria-label="Search emails" type="search" wire:model="search" maxlength="200" placeholder="Search mail" />
                <button type="submit" wire:loading.attr="disabled">Search</button>
            </form>
            <div class="rms-mail-account">
                @if($isAdmin)
                    <label for="hr-mailbox">HR mailbox</label>
                    <select id="hr-mailbox" wire:model.live="mailboxId" wire:loading.attr="disabled">
                        <option value="">Select an HR user</option>
                        @foreach($mailboxUsers as $user)<option value="{{ $user->id }}">{{ $user->name }} — {{ $user->email }}</option>@endforeach
                    </select>
                @else
                    <span>Your mailbox</span><strong>{{ $ownEmail }}</strong>
                @endif
            </div>
        </div>

        <form wire:submit="refreshInbox" class="rms-mail-filters">
            <div><label for="mail-from">From date</label><input id="mail-from" type="date" wire:model="fromDate" required /></div>
            <div><label for="mail-until">To date</label><input id="mail-until" type="date" wire:model="untilDate" required /></div>
            <x-filament::button type="submit" wire:loading.attr="disabled">Apply dates</x-filament::button>
            <div class="rms-mail-shortcuts" aria-label="Quick date filters">
                <button type="button" wire:click="recentEmails('today')" wire:loading.attr="disabled">Today</button>
                <button type="button" wire:click="recentEmails('yesterday')" wire:loading.attr="disabled">Yesterday</button>
                <button type="button" wire:click="recentEmails('recent')" wire:loading.attr="disabled">Last 2 days</button>
            </div>
            <span class="rms-mail-hint">Both dates included</span>
        </form>
        @foreach(['search', 'fromDate', 'untilDate'] as $field)
            @if($errors->has($field))<p role="alert" class="rms-mail-error">{{ $errors->first($field) }}</p>@endif
        @endforeach
        @if($error)<p role="alert" class="rms-mail-error">{{ $error }}</p>@endif
        @if($notice)<p role="status" class="rms-mail-notice">{{ $notice }}</p>@endif
        <div wire:loading class="rms-mail-loading" role="status">Loading your emails…</div>

        <div class="rms-mail-surface" wire:loading.class="rms-mail-busy">
            <div class="rms-mail-toolbar">
                <div class="rms-mail-toolbar-left">
                    @if($message)
                        <button type="button" class="rms-mail-icon" wire:click="closeMessage" aria-label="Back to inbox" title="Back to inbox"><x-filament::icon icon="heroicon-o-arrow-left" class="h-5 w-5" /></button>
                        <span>Inbox</span>
                    @else
                        <span class="rms-mail-inbox"><x-filament::icon icon="heroicon-o-inbox" class="h-5 w-5" />Inbox</span>
                    @endif
                    <button type="button" class="rms-mail-icon" wire:click="loadInbox" wire:loading.attr="disabled" aria-label="Refresh inbox" title="Refresh inbox"><x-filament::icon icon="heroicon-o-arrow-path" class="h-5 w-5" /></button>
                    <label class="rms-mail-unread-filter"><input type="checkbox" wire:model.live="unreadOnly" wire:loading.attr="disabled" /> Unread @if($loaded)<span>({{ $unreadCount }})</span>@endif</label>
                </div>
                @if($loaded)
                    <div class="rms-mail-pagination">
                        <span>{{ $total ? (($pageNumber - 1) * 25 + 1) : 0 }}–{{ min($pageNumber * 25, $total) }} of {{ number_format($total) }}</span>
                        <button type="button" class="rms-mail-icon" wire:click="previousPage" @disabled($pageNumber <= 1) wire:loading.attr="disabled" aria-label="Previous page"><x-filament::icon icon="heroicon-o-chevron-left" class="h-4 w-4" /></button>
                        <button type="button" class="rms-mail-icon" wire:click="nextPage" @disabled($pageNumber >= $lastPage) wire:loading.attr="disabled" aria-label="Next page"><x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4" /></button>
                    </div>
                @endif
            </div>

            @if($message)
                <article class="rms-mail-reader">
                    <h2>{{ $message['subject'] }}</h2>
                    <div class="rms-mail-sender">
                        <span class="rms-mail-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($message['from'], 0, 1)) }}</span>
                        <div><strong>{{ $message['from'] }}</strong><p>To: {{ $message['to'] }}</p>@if($message['cc'])<p>Cc: {{ $message['cc'] }}</p>@endif</div>
                        <time>{{ $message['date'] }}</time>
                    </div>
                    <div class="rms-mail-body">{{ $message['body'] ?: '(No text content)' }}</div>
                    @if($profiles = $candidateLinks[strtolower($message['from_email'] ?? '')] ?? [])
                        <div class="rms-mail-reader-actions">
                            @foreach($profiles as $candidate)
                                <a class="rms-mail-profile" href="{{ \App\Filament\Resources\CandidateResource::getUrl('view', ['record' => $candidate['id']]) }}" target="_blank" rel="noopener">View candidate: {{ $candidate['full_name'] }} · {{ $candidate['candidate_code'] }}</a>
                            @endforeach
                        </div>
                    @endif
                    @if(count($message['attachments']))
                        <div class="rms-mail-attachments">
                            <h3>{{ count($message['attachments']) }} {{ count($message['attachments']) === 1 ? 'attachment' : 'attachments' }}</h3>
                            <div>
                                @foreach($message['attachments'] as $attachment)
                                    <button type="button" wire:click="downloadAttachment({{ $attachment['index'] }})" wire:loading.attr="disabled"><x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-5 w-5" /><span>{{ $attachment['name'] }}<small>{{ number_format($attachment['size'] / 1024, 1) }} KB</small></span></button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    <div class="rms-mail-reader-actions">
                        <x-filament::button color="gray" wire:click="markMessageRead({{ $message['unread'] ? 'true' : 'false' }})" wire:loading.attr="disabled">{{ $message['unread'] ? 'Mark as read' : 'Mark as unread' }}</x-filament::button>
                        <x-filament::button color="gray" wire:click="loadConversation" wire:loading.attr="disabled">{{ $conversationLoaded ? 'Refresh conversation' : 'View conversation' }}</x-filament::button>
                        @if($canReply)<x-filament::button wire:click="startReply" wire:loading.attr="disabled" :disabled="in_array($replyStatus, ['sending', 'uncertain'])" icon="heroicon-o-arrow-uturn-left">Reply</x-filament::button>@endif
                    </div>
                    @if($replyOpen)
                        <form wire:submit="sendReply" wire:confirm="Send this reply from the selected mailbox?" class="rms-mail-reply">
                            <h3>Reply</h3>
                            <p><strong>From:</strong> {{ $loadedEmail }}</p>
                            <p><strong>To:</strong> {{ $message['reply_to'] ?? '' }}</p>
                            <label for="mail-reply-body">Your message</label>
                            <textarea id="mail-reply-body" wire:model="replyBody" rows="7" maxlength="20000" required @disabled(in_array($replyStatus, ['sending', 'uncertain']))></textarea>
                            @if($errors->has('replyBody'))<p class="rms-mail-error">{{ $errors->first('replyBody') }}</p>@endif
                            <div class="rms-mail-reader-actions"><x-filament::button type="submit" wire:loading.attr="disabled" :disabled="in_array($replyStatus, ['sending', 'uncertain'])">Send reply</x-filament::button><x-filament::button color="gray" wire:click="cancelReply" wire:loading.attr="disabled">Cancel</x-filament::button></div>
                        </form>
                    @endif
                    @if($conversationLoaded)
                        <section class="rms-mail-conversation" aria-label="Conversation history">
                            <h3>Conversation history</h3>
                            <p class="rms-mail-hint">Inbox replies and messages sent through RMS · oldest first</p>
                            @if($conversationTruncated)<p class="rms-mail-hint">Showing recent messages in this conversation. Older messages may be available in Hostinger.</p>@endif
                            @foreach($conversation as $item)
                                <details wire:key="thread-{{ $item['key'] }}" class="rms-mail-thread-item">
                                    <summary><span>{{ $item['direction'] === 'sent' ? 'Sent' : 'Received' }} · {{ $item['from'] }}</span><span>{{ $item['subject'] }}</span><time>{{ $item['date'] }}</time></summary>
                                    @if($item['direction'] === 'sent')
                                        <p class="rms-mail-hint">To: {{ $item['to'] }} · {{ $item['status'] === 'submitted' ? 'Submitted to provider' : 'Delivery unconfirmed — check provider' }}</p>
                                        <div class="rms-mail-body">{{ $item['body'] }}</div>
                                    @elseif($item['uid'] === $message['uid'])
                                        <div class="rms-mail-body">{{ $message['body'] }}</div>
                                    @else
                                        <x-filament::button color="gray" wire:click="openMessage({{ $item['uid'] }})" wire:loading.attr="disabled">Open email</x-filament::button>
                                    @endif
                                </details>
                            @endforeach
                        </section>
                    @endif
                    <p class="rms-mail-hint">Safe text view · external images are not loaded · opening an email does not change its read status</p>
                </article>
            @elseif($loaded)
                <div class="rms-mail-range">{{ \Carbon\Carbon::parse($appliedFilters[1])->format('d M Y') }} – {{ \Carbon\Carbon::parse($appliedFilters[2])->format('d M Y') }}<span>{{ $loadedEmail }}</span></div>
                <div class="rms-mail-list" aria-label="Inbox messages">
                    @forelse($messages as $email)
                        <button type="button" wire:key="mail-{{ $loadedOwnerId }}-{{ $validity }}-{{ $email['uid'] }}" wire:click="openMessage({{ $email['uid'] }})" wire:loading.attr="disabled" @class(['rms-mail-row', 'is-unread' => $email['unread']])>
                            <span class="rms-mail-dot" aria-label="{{ $email['unread'] ? 'Unread' : 'Read' }}"></span>
                            <span class="rms-mail-from" title="{{ $email['from'] }}">{{ $email['from'] }}</span>
                            <span class="rms-mail-subject">{{ $email['subject'] }}</span>
                            <time>{{ $email['date'] }}</time>
                        </button>
                    @empty
                        <div class="rms-mail-empty"><x-filament::icon icon="heroicon-o-inbox" class="h-12 w-12" /><h3>No emails found.</h3><p>Try a different date range or search term.</p></div>
                    @endforelse
                </div>
                <div class="rms-mail-footer"><span>Page {{ $pageNumber }} of {{ $lastPage }} · {{ config('app.timezone') }}</span><span>Open an email to reply or update read status</span></div>
            @else
                <div class="rms-mail-empty"><x-filament::icon icon="heroicon-o-envelope" class="h-12 w-12" /><h3>{{ $mailboxId === '' ? 'Your team’s mail, in one place' : 'Your inbox' }}</h3><p>{{ $mailboxId === '' ? 'Select an HR user to view their inbox.' : 'Use Refresh to load emails for the selected dates.' }}</p><p>Yesterday and today are selected by default.</p></div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
