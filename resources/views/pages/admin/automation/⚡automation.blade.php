<?php

use App\Models\AutomationConversation;
use App\Models\AutomationWorkspace;
use App\Services\Knowledge\KnowledgeEmbeddings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.admin-app')] #[Title('Automation')] class extends Component {
    use WithFileUploads;

    public array $channels = [];
    public string $instructions = '';
    public string $fallback = '';
    public string $title = '';
    public string $url = '';
    public $document;
    public ?int $thread = null;

    #[Locked]
    public array $indexingResults = [];

    #[Locked]
    public int $knowledgeWorkspaceId;

    private function workspace(): AutomationWorkspace
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);

        return AutomationWorkspace::techwave();
    }

    public function mount(): void
    {
        $workspace = $this->workspace();
        $this->knowledgeWorkspaceId = $workspace->id;
        $this->instructions = $workspace->instructions ?? '';
        $this->fallback = $workspace->fallback ?? '';
        $this->syncIndexingResults($workspace, false);

        foreach (['messenger', 'whatsapp'] as $platform) {
            $channel = $workspace->channels()->where('platform', $platform)->where('current_connection', true)->first();
            $this->channels[$platform] = [
                'id' => $channel->external_id ?? '',
                'token' => '',
                'enabled' => (bool) ($channel->enabled ?? false),
            ];
        }
    }

    public function revealChannelToken(string $platform): ?string
    {
        $workspace = $this->workspace();
        abort_unless(in_array($platform, ['messenger', 'whatsapp'], true), 404);
        $token = $workspace
            ->channels()
            ->where('platform', $platform)
            ->where('current_connection', true)
            ->where('external_id', $this->channels[$platform]['id'] ?? '')
            ->value('access_token');

        return $token === null ? null : decrypt($token);
    }

    #[On('echo-private:automation.knowledge.{knowledgeWorkspaceId},.knowledge.indexing-finished')]
    public function checkIndexingResults(): void
    {
        $this->syncIndexingResults($this->workspace(), true);
    }

    private function syncIndexingResults(AutomationWorkspace $workspace, bool $notify): void
    {
        $sources = $workspace
            ->sources()
            ->where('enabled', true)
            ->where('indexing_driver', 'laravel')
            ->whereIn('status', ['indexed', 'failed'])
            ->get(['id', 'title', 'revision', 'status']);

        $results = [];
        foreach ($sources as $source) {
            $result = $source->revision . ':' . $source->status;
            $results[$source->id] = $result;
            if (!$notify || ($this->indexingResults[$source->id] ?? null) === $result) {
                continue;
            }

            $success = $source->status === 'indexed';
            $this->dispatch('toast', message: $success ? 'Indexing complete for ' . $source->title . '.' : 'Indexing failed for ' . $source->title . '. Check the Laravel log for details.', type: $success ? 'success' : 'error');
        }

        $this->indexingResults = $results;
    }

    public function saveChannel(string $platform): void
    {
        $workspace = $this->workspace();
        abort_unless(in_array($platform, ['messenger', 'whatsapp'], true), 404);
        $this->validate([
            "channels.$platform.id" => ['required', 'regex:/^[0-9]{1,40}$/'],
            "channels.$platform.token" => 'nullable|string|max:4096',
            "channels.$platform.enabled" => 'required|boolean',
        ]);
        $data = $this->channels[$platform];
        if ($data['enabled'] && in_array(config('queue.default'), ['sync', 'null'], true)) {
            $this->addError("channels.$platform.enabled", 'Configure an asynchronous queue before enabling replies.');
            return;
        }
        $settings = AutomationWorkspace::integration($workspace);
        if ($data['enabled'] && collect(['api_token', 'n8n_url', 'n8n_token', 'meta_app_secret', 'meta_verify_token', 'meta_version'])->contains(fn($key) => blank($settings[$key] ?? null))) {
            $this->addError("channels.$platform.enabled", 'Configure the Meta and n8n connection before enabling replies.');
            return;
        }
        $identity = ['workspace_id' => $workspace->id, 'platform' => $platform];
        DB::transaction(function () use ($workspace, $platform, $identity, $data): void {
            AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $channels = DB::table('automation_channels');
            $target = (clone $channels)->where('platform', $platform)->where('external_id', $data['id'])->first();
            if ($target && (int) $target->workspace_id !== (int) $workspace->id) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "channels.$platform.id" => 'This account is already connected to another workspace.',
                ]);
            }
            if (!$target && blank($data['token'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "channels.$platform.token" => 'Enter the access token for this account.',
                ]);
            }

            $now = now();
            $previous = (clone $channels)->where($identity)->where('current_connection', true);
            if ($target) {
                $previous->where('id', '!=', $target->id);
            }
            $previous->update(['current_connection' => null, 'enabled' => false, 'updated_at' => $now]);

            $attributes = [
                'current_connection' => true,
                'enabled' => $data['enabled'],
                'access_token' => filled($data['token']) ? encrypt($data['token']) : $target->access_token,
                'updated_at' => $now,
            ];
            if ($target) {
                $channels->where('id', $target->id)->update($attributes);
            } else {
                $channels->insert($identity + $attributes + ['external_id' => $data['id'], 'created_at' => $now]);
            }
        });
        $this->channels[$platform]['token'] = '';
        $this->dispatch('automation-channel-saved', platform: $platform);
        $this->dispatch('toast', message: 'Channel saved.', type: 'success');
    }

    public function saveRules(): void
    {
        $this->workspace()->update(
            $this->validate([
                'instructions' => 'nullable|string|max:8000',
                'fallback' => 'nullable|string|max:1000',
            ]),
        );
        $this->dispatch('toast', message: 'Reply rules saved.', type: 'success');
    }

    public function addSource(): void
    {
        $workspace = $this->workspace();
        if (!app(KnowledgeEmbeddings::class)->hasApiKey($workspace)) {
            $this->dispatch('toast', message: 'Please add an OpenAI API key in Automation Credentials before uploading a file or adding a website.', type: 'error');

            return;
        }

        $this->validate(
            [
                'title' => 'required|string|max:255',
                'url' => 'nullable|required_without:document|url:http,https|max:2048',
                'document' => 'nullable|file|mimes:pdf,docx|extensions:pdf,docx|max:20480',
            ],
            [
                'url.required_without' => 'Add a website URL or upload a document.',
            ],
        );

        $filename = $this->document?->getClientOriginalName();

        try {
            $path = $this->document?->store("workspaces/$workspace->id", 'automation_private');
        } catch (\Throwable $exception) {
            $this->addError('document', 'Automation document storage is unavailable: ' . $exception->getMessage());

            return;
        }

        if ($path === false) {
            $this->addError('document', 'The document could not be stored. Please try again.');

            return;
        }

        $now = now();
        $source = [
            'workspace_id' => $workspace->id,
            'title' => $this->title,
            'indexing_driver' => 'laravel',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $sources = [];
        if (filled($this->url)) {
            $sources[] = $source + [
                'url' => $this->url,
                'path' => null,
                'filename' => null,
                'revision' => Str::uuid()->toString(),
            ];
        }
        if ($path !== null) {
            $sources[] = $source + [
                'url' => null,
                'path' => $path,
                'filename' => $filename,
                'revision' => Str::uuid()->toString(),
            ];
        }

        try {
            $jobs = DB::transaction(function () use ($sources, $workspace): array {
                return array_map(function (array $source) use ($workspace) {
                    $id = DB::table('automation_sources')->insertGetId($source);

                    return new \App\Jobs\ProcessKnowledgeSource($workspace->id, $id, $source['revision']);
                }, $sources);
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('automation_private')->delete($path);
            }
            throw $exception;
        }

        foreach ($jobs as $job) {
            dispatch($job)->afterCommit();
        }

        $this->reset('title', 'url', 'document');
        $this->dispatch('toast', message: count($sources) === 2 ? 'Website and document added.' : 'Knowledge source added.', type: 'success');
    }

    public function toggleSource(int $id): void
    {
        $workspace = $this->workspace();
        $source = $workspace->sources()->toBase()->where('id', $id);
        DB::transaction(function () use ($workspace, $source, $id): void {
            $current = (clone $source)->lockForUpdate()->first();
            abort_unless($current, 404);
            if (!$current->enabled && !app(KnowledgeEmbeddings::class)->hasApiKey($workspace)) {
                $this->dispatch('toast', message: 'Please add an OpenAI API key in Automation Credentials before enabling this source.', type: 'error');

                return;
            }

            $revision = Str::uuid()->toString();
            $source->update([
                'enabled' => !$current->enabled,
                'status' => 'pending',
                'revision' => $revision,
                'indexing_driver' => 'laravel',
                'updated_at' => now(),
            ]);
            if (!$current->enabled) {
                \App\Jobs\ProcessKnowledgeSource::dispatch($current->workspace_id, $id, $revision)->afterCommit();
            }
        });
    }

    public function reindexSource(int $id): void
    {
        $workspace = $this->workspace();
        if (!app(KnowledgeEmbeddings::class)->hasApiKey($workspace)) {
            $this->dispatch('toast', message: 'Please add an OpenAI API key in Automation Credentials before re-indexing.', type: 'error');

            return;
        }

        $revision = Str::uuid()->toString();
        $updated = $workspace
            ->sources()
            ->toBase()
            ->where('id', $id)
            ->where('enabled', true)
            ->where('status', '!=', 'processing')
            ->update([
                'indexing_driver' => 'laravel',
                'revision' => $revision,
                'status' => 'pending',
                'updated_at' => now(),
            ]);
        if ($updated) {
            \App\Jobs\ProcessKnowledgeSource::dispatch($workspace->id, $id, $revision)->afterCommit();
        }
    }

    public function deleteSource(int $id): void
    {
        $workspace = $this->workspace();
        $deleted = DB::transaction(function () use ($workspace, $id): bool {
            $query = $workspace->sources()->toBase()->where('id', $id);
            $source = $query->lockForUpdate()->first();
            abort_unless($source, 404);

            if ($source->path) {
                try {
                    if (!Storage::disk('automation_private')->delete($source->path)) {
                        return false;
                    }
                } catch (\League\Flysystem\FilesystemException $exception) {
                    report($exception);

                    return false;
                }
            }

            $query->delete();

            return true;
        });

        $this->dispatch('toast', message: $deleted ? 'Knowledge source deleted.' : 'The uploaded file could not be deleted. Please try again.', type: $deleted ? 'success' : 'error');
    }

    private function conversations()
    {
        return AutomationConversation::query()->join('automation_channels', 'automation_channels.id', '=', 'automation_conversations.channel_id')->where('automation_channels.workspace_id', $this->workspace()->id);
    }

    public function openThread(int $id): void
    {
        abort_unless($this->conversations()->where('automation_conversations.id', $id)->exists(), 404);
        $this->thread = $id;
        $this->dispatch('automation-thread-opened');
    }

    #[On('echo-private:automation.conversations.{knowledgeWorkspaceId},.conversation.changed')]
    public function refreshInbox(): void
    {
        $this->workspace();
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
        $workspace = $this->workspace();
        $conversationQuery = $this->conversations();
        $selected = (clone $conversationQuery)->where('automation_conversations.id', $this->thread)->first(['automation_conversations.*', 'automation_channels.platform']);
        return [
            'savedChannelIds' => $workspace->channels()->where('current_connection', true)->pluck('external_id', 'platform'),
            'sources' => $workspace->sources()->latest('id')->get(),
            'hasOpenAiKey' => app(KnowledgeEmbeddings::class)->hasApiKey($workspace),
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

<div class="mx-auto w-full space-y-6 lg:-mt-5" x-data="{
    section: 'channels',
    init() {
        const tab = new URLSearchParams(window.location.search).get('tab');
        if (['channels', 'knowledge', 'conversations'].includes(tab)) this.section = tab;
    },
    selectSection(section) {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', section);
        window.history.replaceState(window.history.state, '', url);
        this.section = section;
    }
}">
    <div>
        <h1 class="text-h1 font-h1 text-on-surface">Automation</h1>
        <p class="mt-1 text-body-md font-body-md text-secondary">Manage your messaging channels, knowledge sources, and
            conversations.</p>
    </div>

    @php
        $fieldClass = 'w-full rounded border border-outline-variant px-4 py-2.5 text-on-surface';
        $labelClass = 'block font-label-md text-on-surface';
        $primaryButtonClass =
            'inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg bg-primary px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60';
        $secondaryButtonClass =
            'inline-flex cursor-pointer items-center rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md font-label-md text-on-surface transition-colors hover:bg-slate-50';
    @endphp

    <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
        <nav aria-label="Automation sections" class="flex flex-wrap gap-2">
            @foreach ([
        'channels' => ['label' => 'Channels', 'icon' => 'hub'],
        'knowledge' => ['label' => 'Knowledge Sources', 'icon' => 'library_books'],
        'conversations' => ['label' => 'Conversations', 'icon' => 'forum'],
    ] as $section => $tab)
                <button type="button" aria-controls="automation-{{ $section }}"
                    x-on:click="selectSection('{{ $section }}')"
                    x-bind:aria-current="section === '{{ $section }}' ? 'true' : null"
                    x-bind:class="section === '{{ $section }}' ? 'bg-primary text-white shadow-sm' :
                        'text-slate-600 hover:bg-slate-50 hover:text-primary'"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold transition">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $tab['icon'] }}</span>
                    {{ $tab['label'] }}
                </button>
            @endforeach
        </nav>
    </div>

    <div id="automation-channels" x-show="section === 'channels'" class="space-y-6">
        <section class="space-y-6 rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
            <div>
                <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                    <span class="material-symbols-outlined text-primary" aria-hidden="true">hub</span>
                    Channels
                </h2>
                <p class="mt-1 text-body-sm font-body-sm text-secondary">Connect each channel to its Meta account and
                    choose whether automated replies are enabled.</p>
            </div>
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                @foreach (['messenger' => 'Facebook Messenger', 'whatsapp' => 'WhatsApp Business'] as $platform => $name)
                    @php($hasSavedToken = $savedChannelIds->get($platform) === $channels[$platform]['id'])
                    <form wire:submit="saveChannel('{{ $platform }}')" x-data="{ visible: false, savedToken: '', loadingToken: false }"
                        class="min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <h3 class="text-h3 font-h2 text-on-surface">{{ $name }}</h3>
                        <div class="space-y-2">
                            <label for="channel-id-{{ $platform }}"
                                class="{{ $labelClass }}">{{ $platform === 'messenger' ? 'Page ID' : 'Phone number ID' }}</label>
                            <input id="channel-id-{{ $platform }}" x-ref="channelId"
                                wire:model="channels.{{ $platform }}.id"
                                x-on:input="savedToken = ''; visible = false" inputmode="numeric" required
                                placeholder="{{ $platform === 'messenger' ? 'Enter your Facebook Page ID' : 'Enter your WhatsApp phone number ID' }}"
                                class="{{ $fieldClass }}">
                            @error("channels.$platform.id")
                                <p class="text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="space-y-2"
                            x-on:automation-channel-saved.window="
                                if ($event.detail.platform === '{{ $platform }}') {
                                    visible = false;
                                    savedToken = '';
                                }
                            ">
                            <label for="channel-token-{{ $platform }}" class="{{ $labelClass }}">Access
                                token</label>
                            <div class="relative">
                                <input id="channel-token-{{ $platform }}" x-ref="token"
                                    x-show="!(visible && savedToken && !$refs.token.value)" type="password"
                                    x-bind:type="visible ? 'text' : 'password'"
                                    wire:model="channels.{{ $platform }}.token" autocomplete="new-password"
                                    placeholder="{{ $hasSavedToken ? '••••••••••••••••' : 'Paste a new Meta access token' }}"
                                    class="{{ $fieldClass }} pr-12">
                                <input x-cloak x-show="visible && savedToken && !$refs.token.value"
                                    x-bind:value="visible && !$refs.token.value ? savedToken : ''" readonly
                                    aria-label="Saved {{ $name }} access token"
                                    class="{{ $fieldClass }} pr-12">
                                <button type="button" x-bind:disabled="loadingToken"
                                    x-bind:aria-label="visible ? 'Hide {{ $name }} access token' :
                                        'Show {{ $name }} access token'"
                                    x-bind:title="visible ? 'Hide {{ $name }} access token' :
                                        'Show {{ $name }} access token'"
                                    x-bind:aria-pressed="visible ? 'true' : 'false'"
                                    x-on:click="
                                        if (visible) {
                                            visible = false;
                                            return;
                                        }
                                        if ($refs.token.value || savedToken || !{{ $hasSavedToken ? 'true' : 'false' }}) {
                                            visible = true;
                                            return;
                                        }
                                        const channelId = $refs.channelId.value;
                                        loadingToken = true;
                                        try {
                                            const token = await $wire.revealChannelToken('{{ $platform }}');
                                            if ($refs.channelId.value === channelId) {
                                                savedToken = token || '';
                                                visible = true;
                                            }
                                        } finally {
                                            loadingToken = false;
                                        }
                                    "
                                    class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50">
                                    <span class="material-symbols-outlined text-xl" aria-hidden="true"
                                        x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                                </button>
                            </div>
                            @if ($hasSavedToken)
                                <p class="text-xs text-secondary">Saved. Leave blank to keep it or paste a new token to
                                    replace it.</p>
                            @endif
                            @error("channels.$platform.token")
                                <p class="text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="space-y-2">
                            <label
                                class="relative flex cursor-pointer items-center gap-3 text-label-md font-label-md text-on-surface">
                                <input type="checkbox" wire:model="channels.{{ $platform }}.enabled"
                                    class="peer sr-only">
                                <span aria-hidden="true"
                                    class="relative h-6 w-11 shrink-0 rounded-full bg-slate-200 after:absolute after:top-0.5 after:left-0.5 after:size-5 after:rounded-full after:bg-white after:transition-transform after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-focus-visible:ring-4 peer-focus-visible:ring-blue-100"></span>
                                Enable automated replies
                            </label>
                            @error("channels.$platform.enabled")
                                <p class="text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>
                        <button type="submit" wire:loading.attr="disabled"
                            wire:target="saveChannel('{{ $platform }}')" class="{{ $primaryButtonClass }}">
                            <span wire:loading.remove wire:target="saveChannel('{{ $platform }}')">Save
                                channel</span>
                            <span wire:loading wire:target="saveChannel('{{ $platform }}')"
                                class="inline-flex items-center gap-2">
                                <span
                                    class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                                Saving...
                            </span>
                        </button>
                    </form>
                @endforeach
            </div>
        </section>

        <form wire:submit="saveRules" class="space-y-6 rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
            <div>
                <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                    <span class="material-symbols-outlined text-primary" aria-hidden="true">tune</span>
                    Reply rules
                </h2>
                <p class="mt-1 text-body-sm font-body-sm text-secondary">Set the tone and fallback answer used when no
                    knowledge source matches.</p>
            </div>
            <div class="space-y-6">
                <div class="space-y-2">
                    <label for="automation-instructions" class="{{ $labelClass }}">Instructions</label>
                    <textarea id="automation-instructions" rows="4" wire:model="instructions"
                        placeholder="Example: Reply in the customer's language and include the official service link when relevant."
                        class="{{ $fieldClass }}"></textarea>
                    @error('instructions')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div class="space-y-2">
                    <label for="automation-fallback" class="{{ $labelClass }}">Fallback reply</label>
                    <textarea id="automation-fallback" rows="3" wire:model="fallback"
                        placeholder="Example: Thanks for reaching out. A member of our team will follow up shortly."
                        class="{{ $fieldClass }}"></textarea>
                    @error('fallback')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveRules"
                class="{{ $primaryButtonClass }}">
                <span wire:loading.remove wire:target="saveRules">Save rules</span>
                <span wire:loading wire:target="saveRules" class="inline-flex items-center gap-2">
                    <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                    Saving...
                </span>
            </button>
        </form>
    </div>

    <section id="automation-knowledge" x-cloak x-show="section === 'knowledge'"
        class="space-y-6 rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
        <div>
            <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">library_books</span>
                Knowledge sources
            </h2>
            <p class="mt-1 text-body-sm font-body-sm text-secondary">Add a public website, a PDF or DOCX file, or both.
                Each source is indexed separately.</p>
        </div>
        <form wire:submit="addSource" class="space-y-5 rounded-xl border border-slate-200 bg-slate-50/70 p-6"
            x-data="{ dragging: false, uploading: false, progress: 0, dropError: '' }" x-on:livewire-upload-start="uploading = true; progress = 0; dropError = ''"
            x-on:livewire-upload-progress="progress = $event.detail.progress"
            x-on:livewire-upload-finish="uploading = false" x-on:livewire-upload-error="uploading = false"
            x-on:livewire-upload-cancel="uploading = false">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <label for="automation-source-title" class="{{ $labelClass }}">Source label<span
                            class="text-red-500">*</span></label>
                    <input id="automation-source-title" wire:model="title" required
                        placeholder="Example: Hosting FAQs" class="{{ $fieldClass }}">
                    @error('title')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div class="space-y-2">
                    <label for="automation-source-url" class="{{ $labelClass }}">Website URL</label>
                    <input id="automation-source-url" type="url" wire:model="url"
                        placeholder="https://example.com/faq" class="{{ $fieldClass }}">
                    @error('url')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <div class="space-y-2">
                <p id="automation-document-label" class="font-label-md text-on-surface">Upload a document</p>
                <input type="file" wire:model="document" x-ref="documentInput" accept=".pdf,.docx" hidden>
                <button type="button" aria-labelledby="automation-document-label automation-document-action"
                    x-bind:disabled="uploading"
                    x-on:click="
                        if (!@js($hasOpenAiKey)) {
                            dropError = 'Please add an OpenAI API key in Automation Credentials before uploading a file.';
                            return;
                        }
                        $refs.documentInput.click();
                    "
                    x-on:dragover.prevent="dragging = !uploading" x-on:dragleave="dragging = false"
                    x-on:drop.prevent="
                        dragging = false;
                        if (uploading) return;
                        if (!@js($hasOpenAiKey)) {
                            dropError = 'Please add an OpenAI API key in Automation Credentials before uploading a file.';
                            return;
                        }
                        const files = $event.dataTransfer.files;
                        if (files.length !== 1) {
                            dropError = 'Drop one PDF or DOCX file at a time.';
                            return;
                        }
                        $refs.documentInput.files = files;
                        $refs.documentInput.dispatchEvent(new Event('change', { bubbles: true }));
                    "
                    x-bind:class="dragging ? 'border-primary bg-blue-50' : 'border-slate-300 bg-white'"
                    class="flex min-h-28 w-full cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed p-5 text-center transition-colors hover:border-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:cursor-wait">
                    <span class="pointer-events-none material-symbols-outlined text-2xl text-primary"
                        aria-hidden="true">upload_file</span>
                    <span id="automation-document-action"
                        class="pointer-events-none break-all text-sm font-semibold text-on-surface">
                        {{ $document ? $document->getClientOriginalName() : 'Drag a PDF or DOCX here, or click to browse' }}
                    </span>
                    <span class="pointer-events-none text-xs text-secondary">
                        {{ $document ? 'Click or drop a file to replace it' : 'Up to 20 MB · you can add a URL instead' }}
                    </span>
                </button>
                <p x-cloak x-show="uploading" role="status" class="text-sm text-secondary">
                    Uploading… <span x-text="progress + '%'"></span>
                </p>
                <p x-cloak x-show="dropError" x-text="dropError" role="alert" class="text-sm text-red-500"></p>
                @error('document')
                    <p class="text-sm text-red-500">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-5">
                <p class="text-xs text-secondary">Add at least a URL or a document. Indexing runs in the background.
                </p>
                <button type="submit" x-bind:disabled="uploading" wire:loading.attr="disabled"
                    wire:target="addSource" class="{{ $primaryButtonClass }}">
                    <span wire:loading.remove wire:target="addSource">Add knowledge</span>
                    <span wire:loading wire:target="addSource" class="inline-flex items-center gap-2">
                        <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                        Adding...
                    </span>
                </button>
            </div>
        </form>

        <div class="space-y-4">
            <div class="flex items-center justify-between gap-3">
                <h3 class="font-label-md text-on-surface">Your sources</h3>
                <span
                    class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">{{ count($sources) }}
                    {{ \Illuminate\Support\Str::plural('source', count($sources)) }}</span>
            </div>
            @if ($sources->isNotEmpty())
                <ul class="grid gap-3 sm:grid-cols-2">
                    @foreach ($sources as $source)
                        @php($state = $source->enabled ? $source->status : 'disabled')
                        @php($stateClass = $state === 'indexed' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : ($state === 'pending' || $state === 'processing' ? 'bg-amber-50 text-amber-700 ring-amber-600/20' : ($state === 'failed' ? 'bg-rose-50 text-rose-700 ring-rose-600/20' : ($state === 'disabled' ? 'bg-slate-100 text-slate-500 ring-slate-500/20' : 'bg-blue-50 text-blue-700 ring-blue-600/20'))))
                        <li wire:key="source-{{ $source->id }}"
                            class="flex items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-primary/30 hover:shadow-md">
                            <span
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg {{ $source->filename ? 'bg-blue-50 text-primary' : 'bg-slate-100 text-slate-500' }}">
                                <span class="material-symbols-outlined text-xl"
                                    aria-hidden="true">{{ $source->filename ? 'description' : 'link' }}</span>
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-start justify-between gap-2">
                                    <p class="truncate text-sm font-semibold text-slate-900"
                                        title="{{ $source->title }}">{{ $source->title }}</p>
                                    <span
                                        class="inline-flex shrink-0 items-center gap-1.5 rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset {{ $stateClass }}">
                                        <span class="h-1.5 w-1.5 rounded-full bg-current"></span>{{ ucfirst($state) }}
                                    </span>
                                </div>
                                <p class="mt-1 line-clamp-2 break-all text-xs leading-5 text-slate-500"
                                    title="{{ $source->filename ?: $source->url }}">
                                    {{ $source->filename ?: $source->url }}</p>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-[11px] text-slate-400">
                                        @if ($source->updated_at)
                                            Updated
                                            {{ \Illuminate\Support\Carbon::parse($source->updated_at)->diffForHumans() }}
                                        @endif
                                    </span>
                                    <div class="flex items-center gap-2">
                                        @if ($source->enabled && $state !== 'processing')
                                            <button type="button" wire:click="reindexSource({{ $source->id }})"
                                                wire:loading.attr="disabled"
                                                wire:target="reindexSource({{ $source->id }})" title="Re-index"
                                                aria-label="Re-index"
                                                class="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-semibold text-slate-600 transition hover:border-primary hover:text-primary disabled:opacity-60">
                                                <span class="material-symbols-outlined text-sm"
                                                    aria-hidden="true">refresh</span>
                                            </button>
                                        @endif
                                        <button type="button" wire:click="toggleSource({{ $source->id }})"
                                            title="{{ $source->enabled ? 'Disable' : 'Enable' }}"
                                            aria-label="{{ $source->enabled ? 'Disable' : 'Enable' }}"
                                            class="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-semibold text-slate-600 transition hover:border-primary hover:text-primary">
                                            <span class="material-symbols-outlined text-sm"
                                                aria-hidden="true">{{ $source->enabled ? 'pause_circle' : 'play_circle' }}</span>
                                        </button>
                                        <button type="button" title="Delete" aria-label="Delete"
                                            x-on:click="confirmAlert({
                                            title: 'Delete knowledge source?',
                                            message: 'This permanently removes the source and any file uploaded with it.',
                                            confirmText: 'Delete',
                                        }).then(confirmed => confirmed &amp;&amp; $wire.deleteSource({{ $source->id }}))"
                                            wire:loading.attr="disabled"
                                            wire:target="deleteSource({{ $source->id }})"
                                            class="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-rose-200 px-2 py-1 text-[11px] font-semibold text-rose-700 transition hover:bg-rose-50 disabled:opacity-60">
                                            <span class="material-symbols-outlined text-sm"
                                                aria-hidden="true">delete</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <div
                    class="flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 bg-white px-6 py-12 text-center">
                    <span class="material-symbols-outlined text-3xl text-slate-300"
                        aria-hidden="true">library_books</span>
                    <p class="text-sm font-semibold text-slate-700">No knowledge sources yet</p>
                    <p class="max-w-sm text-xs text-slate-500">Add a public URL or upload a PDF/DOCX above and the bot
                        will start answering from it once indexing finishes.</p>
                </div>
            @endif
        </div>
    </section>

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
                                <x-automation.contact-avatar :conversation="$conversation" />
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
                                <x-automation.contact-avatar :conversation="$currentConversation" size="size-10" />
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
                                class="{{ $secondaryButtonClass }}">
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
                                        <x-automation.contact-avatar :conversation="$currentConversation" size="size-7" />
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
</div>
