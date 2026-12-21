<?php

use App\Models\AutomationConversation;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $workspaceId;

    #[Locked]
    public ?int $thread = null;

    public function boot(): void
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);
    }

    private function conversations()
    {
        return AutomationConversation::query()
            ->join('automation_channels', 'automation_channels.id', '=', 'automation_conversations.channel_id')
            ->where('automation_channels.workspace_id', $this->workspaceId);
    }

    public function openThread(int $id): void
    {
        abort_unless($this->conversations()->where('automation_conversations.id', $id)->exists(), 404);
        $this->thread = $id;
        $this->dispatch('automation-thread-opened');
    }

    #[On('echo-private:automation.conversations.{workspaceId},.conversation.changed')]
    public function refreshInbox(): void
    {
        // Livewire re-renders the inbox when a conversation changes.
    }

    public function togglePause(int $id): void
    {
        $current = $this->conversations()
            ->where('automation_conversations.id', $id)
            ->first(['automation_conversations.paused']);
        abort_unless($current, 404);

        if ($this->thread !== $id) {
            $this->openThread($id);
        }

        DB::table('automation_conversations')
            ->where('id', $id)
            ->update(['paused' => !$current->paused]);
    }

    public function with(): array
    {
        $conversationQuery = $this->conversations();
        $selected = $this->thread === null ? null : (clone $conversationQuery)
            ->where('automation_conversations.id', $this->thread)
            ->first(['automation_conversations.*', 'automation_channels.platform']);

        return [
            'conversationsByPlatform' => collect(['messenger', 'whatsapp'])->mapWithKeys(
                fn($platform) => [
                    $platform => (clone $conversationQuery)
                        ->where('automation_channels.platform', $platform)
                        ->with('latestMessage')
                        ->latest('automation_conversations.updated_at')
                        ->limit(100)
                        ->get(['automation_conversations.*', 'automation_channels.platform']),
                ],
            ),
            'messages' => $selected ? $selected->messages()->orderBy('id')->get() : collect(),
            'currentConversation' => $selected,
        ];
    }
};
?>

<section id="automation-conversations" x-cloak x-show="section === 'conversations'" class="space-y-6"
    x-data="{
        inboxPlatform: 'messenger',
        init() {
            if (new URLSearchParams(window.location.search).get('inbox') === 'whatsapp') {
                this.inboxPlatform = 'whatsapp';
            }
        },
        selectInbox(platform) {
            const url = new URL(window.location.href);
            url.searchParams.set('inbox', platform);
            window.history.replaceState(window.history.state, '', url);
            this.inboxPlatform = platform;
        },
        scrollToBottom() {
            this.$nextTick(() => requestAnimationFrame(() => {
                const chatBox = this.$refs.chatBox;
                if (chatBox) chatBox.scrollTop = chatBox.scrollHeight;
            }));
        },
    }" x-effect="if (section === 'conversations') scrollToBottom()"
    x-on:automation-thread-opened.window="scrollToBottom()">
    <div>
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">forum</span>
            Conversations
        </h2>
        <p class="mt-1 text-body-sm font-body-sm text-secondary">Review recent chats and pause or resume automated
            replies for a conversation.</p>
    </div>

    <div
        class="grid h-[calc(100dvh-22rem)] min-h-128 max-h-208 grid-rows-[minmax(12rem,14rem)_minmax(0,1fr)] gap-4 lg:grid-cols-[minmax(260px,320px)_minmax(0,1fr)] lg:grid-rows-1">
        <div class="flex min-h-0 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                <h3 class="font-label-md text-on-surface">Inbox</h3>
                @foreach ($conversationsByPlatform as $platform => $conversations)
                    <span x-show="inboxPlatform === '{{ $platform }}'"
                        class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">{{ $conversations->count() }}</span>
                @endforeach
            </div>
            <nav aria-label="Inbox channels" class="grid grid-cols-2 gap-1 border-b border-slate-100 p-2">
                @foreach (['messenger' => 'Messenger', 'whatsapp' => 'WhatsApp'] as $platform => $label)
                    <button type="button" x-on:click="selectInbox('{{ $platform }}')"
                        x-bind:aria-pressed="inboxPlatform === '{{ $platform }}' ? 'true' : 'false'"
                        x-bind:class="inboxPlatform === '{{ $platform }}' ?
                            '{{ $platform === 'whatsapp' ? 'bg-green-50' : 'bg-blue-50' }}' : ''"
                        @class([
                            'inline-flex cursor-pointer items-center justify-center gap-2 rounded-md px-2 py-2 text-sm font-semibold transition',
                            'text-green-700 hover:bg-green-50' => $platform === 'whatsapp',
                            'text-blue-700 hover:bg-blue-50' => $platform === 'messenger',
                        ])>
                        <img src="{{ asset('assets/images/automation-' . $platform . '.svg') }}" alt=""
                            width="18" height="18" class="size-4.5 shrink-0">
                        {{ $label }}
                    </button>
                @endforeach
            </nav>
            @foreach ($conversationsByPlatform as $platform => $conversations)
                <div wire:key="inbox-list-{{ $platform }}" x-show="inboxPlatform === '{{ $platform }}'"
                    class="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto">
                    @forelse ($conversations as $conversation)
                        <button type="button" wire:key="inbox-conversation-{{ $conversation->id }}"
                            wire:click="openThread({{ $conversation->id }})"
                            @if ($thread === $conversation->id) aria-current="true" @endif
                            class="flex w-full cursor-pointer items-start gap-3 border-l-2 px-4 py-3 text-left transition {{ $thread === $conversation->id ? 'border-blue-600 bg-blue-50/70' : 'border-transparent hover:bg-slate-50' }}">
                            <span class="size-9 relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-blue-50 text-blue-700" aria-hidden="true">
                                <span class="material-symbols-outlined text-base">person</span>
                                @if ($conversation->avatar_url)
                                    <img src="{{ $conversation->avatar_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                        x-data x-on:error="$el.remove()" class="absolute inset-0 size-full bg-blue-50 object-cover">
                                @endif
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <span
                                        class="truncate text-sm font-semibold text-slate-900">{{ $conversation->display_name ?: $conversation->sender_id }}</span>
                                    <span class="shrink-0 text-[10px] text-slate-400">
                                        @if ($conversation->updated_at)
                                            {{ \Illuminate\Support\Carbon::parse($conversation->updated_at)->diffForHumans() }}
                                        @endif
                                    </span>
                                </span>
                                <span class="mt-0.5 block truncate text-xs text-slate-500">
                                    {{ $conversation->latestMessage?->direction === 'outgoing' ? 'Bot: ' : '' }}{{ $conversation->latestMessage?->body ?: 'No text preview' }}
                                </span>
                            </span>
                            @if ($conversation->paused)
                                <span
                                    class="mt-0.5 shrink-0 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700">Paused</span>
                            @endif
                        </button>
                    @empty
                        <p class="px-4 py-10 text-center text-sm text-slate-500">No conversations on this channel
                            yet.</p>
                    @endforelse
                </div>
            @endforeach
        </div>

        <div class="flex min-h-0 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            @if ($currentConversation)
                <div x-show="inboxPlatform === '{{ $currentConversation->platform }}'"
                    class="flex min-h-0 flex-1 flex-col">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="size-10 relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-blue-50 text-blue-700" aria-hidden="true">
                                <span class="material-symbols-outlined text-base">person</span>
                                @if ($currentConversation->avatar_url)
                                    <img src="{{ $currentConversation->avatar_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                        x-data x-on:error="$el.remove()" class="absolute inset-0 size-full bg-blue-50 object-cover">
                                @endif
                            </span>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-slate-900">
                                    {{ $currentConversation->display_name ?: $currentConversation->sender_id }}</p>
                                <p class="truncate text-xs text-slate-500">{{ $currentConversation->sender_id }}
                                </p>
                            </div>
                            @if ($currentConversation->paused)
                                <span
                                    class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">Bot
                                    paused</span>
                            @endif
                        </div>
                        <button type="button" wire:click="togglePause({{ $currentConversation->id }})"
                            class="inline-flex cursor-pointer items-center rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md font-label-md text-on-surface transition-colors hover:bg-slate-50">
                            <span class="material-symbols-outlined text-base"
                                aria-hidden="true">{{ $currentConversation->paused ? 'play_arrow' : 'pause' }}</span>
                            {{ $currentConversation->paused ? 'Resume bot' : 'Pause bot' }}
                        </button>
                    </div>
                    <ol wire:key="automation-thread-{{ $currentConversation->id }}" x-ref="chatBox"
                        x-init="scrollToBottom()"
                        class="min-h-0 flex-1 space-y-4 overflow-y-auto bg-slate-50 px-4 py-5 sm:px-6">
                        @forelse ($messages as $message)
                            @php($outgoing = $message->direction === 'outgoing')
                            <li wire:key="message-{{ $message->id }}"
                                class="flex items-end gap-2 {{ $outgoing ? 'justify-end' : 'justify-start' }}">
                                @unless ($outgoing)
                                    <span class="size-7 relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-blue-50 text-blue-700" aria-hidden="true">
                                        <span class="material-symbols-outlined text-base">person</span>
                                        @if ($currentConversation->avatar_url)
                                            <img src="{{ $currentConversation->avatar_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                                x-data x-on:error="$el.remove()" class="absolute inset-0 size-full bg-blue-50 object-cover">
                                        @endif
                                    </span>
                                @endunless
                                <div class="max-w-[78%] sm:max-w-md">
                                    <div
                                        class="mb-1 flex items-center gap-1.5 text-[10px] text-slate-400 {{ $outgoing ? 'justify-end' : '' }}">
                                        <span>{{ $outgoing ? 'Bot' : ($currentConversation->display_name ?: 'Customer') }}</span>
                                        <span aria-hidden="true">·</span>
                                        <span>
                                            @if ($message->created_at)
                                                {{ \Illuminate\Support\Carbon::parse($message->created_at)->format('M j, g:i A') }}
                                            @endif
                                        </span>
                                    </div>
                                    <div
                                        class="rounded-2xl px-4 py-2.5 text-sm leading-relaxed shadow-sm {{ $outgoing ? 'rounded-br-sm bg-blue-600 text-white' : 'rounded-bl-sm border border-slate-200 bg-white text-slate-700' }}">
                                        <p class="whitespace-pre-wrap wrap-break-word">{!! nl2br(e($message->body)) !!}</p>
                                    </div>
                                    @if (($outgoing && $message->status) || in_array($message->status, ['processing_failed', 'no_reply'], true))
                                        <p
                                            class="mt-1 text-right text-[10px] {{ in_array($message->status, ['failed', 'processing_failed', 'no_reply'], true) ? 'text-rose-500' : 'text-slate-400' }}">
                                            {{ ucfirst(str_replace('_', ' ', $message->status)) }}
                                            @if ($message->failure_reason)
                                                <span class="block text-xs text-rose-600">{{ $message->failure_reason }}</span>
                                            @endif
                                        </p>
                                    @endif
                                </div>
                            </li>
                        @empty
                            <li class="py-10 text-center text-sm text-slate-500">No messages in this conversation
                                yet.
                            </li>
                        @endforelse
                    </ol>
                </div>
            @endif
            <div @if ($currentConversation) x-show="inboxPlatform !== '{{ $currentConversation->platform }}'" @endif
                class="flex flex-1 flex-col items-center justify-center gap-2 px-6 text-center">
                <span class="material-symbols-outlined text-4xl text-slate-300" aria-hidden="true">forum</span>
                <p class="text-sm font-semibold text-slate-700">Select a conversation</p>
                <p class="max-w-xs text-xs text-slate-500">Choose a chat from the inbox to read its messages
                    and control the bot.</p>
            </div>
        </div>
    </div>
</section>
