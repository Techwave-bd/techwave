<?php

use App\Jobs\ProcessKnowledgeSource;
use App\Models\ClientAutomationSetup;
use App\Models\AutomationIntake;
use App\Services\Automation\ClientAutomation;
use App\Services\Knowledge\KnowledgeEmbeddings;
use App\Models\AutomationWorkspace;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('My Automation')] class extends Component {
    use WithFileUploads;
    use \Livewire\WithPagination;

    private const LANGUAGES = ['Bangla', 'English', 'Banglish'];

    public $document;

    #[Locked]
    public ?int $orderId = null;

    public array $businessData = [];

    public string $facebookPageId = '';

    public string $whatsappPhoneNumberId = '';

    public string $facebookAccessToken = '';

    public string $whatsappAccessToken = '';

    public string $metaAppSecret = '';

    public string $metaVerifyToken = '';

    public string $metaGraphVersion = '';

    public string $message = '';

    #[Locked]
    public string $reply = '';

    #[Locked]
    public ?string $testChannel = null;

    public function mount(?int $order = null): void
    {
        $this->orderId = $order;

        if ($this->orderId !== null) {
            $purchase = $this->purchase();
            $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->first();
            $workspace = $setup ? $this->knowledgeWorkspace($setup) : null;
            $this->facebookPageId = $workspace?->channels()->where('platform', 'messenger')->where('current_connection', true)->value('external_id') ?? '';
            $this->metaGraphVersion = $workspace?->integration_settings['meta_version'] ?? ($workspace?->integration_settings['whatsapp_meta']['meta_version'] ?? '');
            $this->whatsappPhoneNumberId = $workspace?->channels()->where('platform', 'whatsapp')->where('current_connection', true)->value('external_id') ?? '';
            $this->businessData = array_intersect_key($setup?->business_data ?? [], ClientAutomation::REPLY_FIELDS);
            $language = ucfirst(strtolower(trim($this->businessData['reply_language'] ?? '')));
            $this->businessData['reply_language'] = in_array($language, self::LANGUAGES, true) ? $language : '';
        }
    }

    private function orders(): Builder
    {
        abort_unless(auth()->check(), 403);

        return Order::query()
            ->where('user_id', auth()->id())
            ->where('order_type', 'service')
            ->whereNull('renewal_of_id')
            ->whereHas('service', fn(Builder $query) => $query->where('slug', 'business-automation'))
            ->whereHas('servicePlan.serviceOption', fn(Builder $query) => $query->whereIn('slug', ClientAutomation::SERVICE_OPTIONS))
            ->with(['servicePlan.serviceOption', 'renewals' => fn($query) => $query->where('user_id', auth()->id())]);
    }

    private function purchase(): Order
    {
        return $this->orders()->findOrFail($this->orderId);
    }

    protected function getListeners(): array
    {
        if ($this->orderId === null || !auth()->check()) {
            return [];
        }

        return ['echo-private:user.' . auth()->id() . '.notifications,.knowledge.indexing-finished' => 'refreshKnowledgeStatus'];
    }

    public function refreshKnowledgeStatus(): void
    {
        $this->purchase();
    }

    public function save(): void
    {
        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $keys = array_keys(ClientAutomation::REPLY_FIELDS);
        $rules = ['businessData' => 'present|array:' . implode(',', $keys)];

        foreach ($keys as $key) {
            $rules['businessData.' . $key] = 'nullable|string|max:8000';
        }

        $rules['businessData.reply_language'] = 'nullable|in:' . implode(',', self::LANGUAGES);
        $rules['businessData.assistant_name'] = 'nullable|string|max:100';
        $rules['businessData.assistant_designation'] = 'nullable|string|max:100';

        ClientAutomationSetup::query()->updateOrCreate(['order_id' => $purchase->id], ['business_data' => $this->validate($rules)['businessData']]);
        $this->dispatch('automation-setup-saved');
    }

    private function knowledgeWorkspace(ClientAutomationSetup $setup, bool $create = false): ?AutomationWorkspace
    {
        $key = 'client-setup-' . $setup->id;

        return $create ? AutomationWorkspace::query()->firstOrCreate(['key' => $key]) : AutomationWorkspace::query()->where('key', $key)->first();
    }

    public function connectFacebook(): void
    {
        $this->connectMeta('messenger');
    }

    public function connectWhatsApp(): void
    {
        $this->connectMeta('whatsapp');
    }

    private function connectMeta(string $platform): void
    {
        $whatsapp = $platform === 'whatsapp';
        $prefix = $whatsapp ? 'whatsapp' : 'facebook';
        $idField = $whatsapp ? 'whatsappPhoneNumberId' : 'facebookPageId';
        $tokenField = $prefix . 'AccessToken';

        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->firstOrFail();
        $workspace = $this->knowledgeWorkspace($setup);
        $automation = app(ClientAutomation::class);
        if (!$automation->allows($purchase, $automation->settings(), $platform)) {
            $this->addError($idField, 'Your plan does not include this channel.');

            return;
        }
        $settings = $workspace?->integration_settings ?? [];
        $settings = $whatsapp ? $settings['whatsapp_meta'] ?? [] : $settings;
        if (blank($settings['meta_version'] ?? null) || blank($settings['meta_app_secret'] ?? null) || blank($settings['meta_verify_token'] ?? null)) {
            $this->addError($idField, 'Save your Meta App Settings before connecting this channel.');

            return;
        }

        $storedToken = $workspace?->channels()->where('platform', $platform)->where('current_connection', true)->where('external_id', $this->{$idField})->value('access_token');

        $data = $this->validate([
            $idField => ['required', 'regex:/^\d{1,40}$/D'],
            $tokenField => [filled($storedToken) ? 'nullable' : 'required', 'string', 'max:4096', 'regex:/^\S+$/D'],
        ]);

        $data[$tokenField] = filled($data[$tokenField] ?? null) ? $data[$tokenField] : decrypt($storedToken);

        $page = rescue(
            fn() => Http::acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->withToken($data[$tokenField])
                ->get('https://graph.facebook.com/' . $settings['meta_version'] . '/' . ($whatsapp ? $data[$idField] : 'me'), [
                    'fields' => $whatsapp ? 'id,display_phone_number' : 'id',
                    'appsecret_proof' => hash_hmac('sha256', $data[$tokenField], $settings['meta_app_secret']),
                ]),
            fn() => null,
            report: false,
        );
        if (!$page?->successful() || (string) $page->json('id') !== $data[$idField] || ($whatsapp && blank($page->json('display_phone_number')))) {
            $this->addError($idField, 'Meta could not verify this ID and access token. Check your credentials and Graph API version.');

            return;
        }

        $workspace = $this->knowledgeWorkspace($setup, true);
        try {
            DB::transaction(function () use ($workspace, $data, $platform, $idField, $tokenField): void {
                $workspace = AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
                $channels = $workspace->channels()->toBase()->where('platform', $platform);
                (clone $channels)
                    ->where('current_connection', true)
                    ->where('external_id', '!=', $data[$idField])
                    ->update(['current_connection' => null, 'enabled' => false, 'updated_at' => now()]);
                $channel = (clone $channels)->where('external_id', $data[$idField])->first();
                $attributes = [
                    'access_token' => encrypt($data[$tokenField]),
                    'current_connection' => true,
                    'enabled' => true,
                    'updated_at' => now(),
                ];
                if ($channel) {
                    (clone $channels)->where('id', $channel->id)->update($attributes);
                } else {
                    DB::table('automation_channels')->insert(
                        $attributes + [
                            'workspace_id' => $workspace->id,
                            'platform' => $platform,
                            'external_id' => $data[$idField],
                            'created_at' => now(),
                        ],
                    );
                }
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $this->addError($idField, 'This connection is already assigned to an automation setup.');

            return;
        }

        $this->reset($tokenField);
        $this->dispatch($whatsapp ? 'whatsapp-connection-saved' : 'facebook-connection-saved');
    }

    public function saveMetaSettings(): void
    {
        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->firstOrFail();
        $workspace = $this->knowledgeWorkspace($setup, true);

        DB::transaction(function () use ($workspace): void {
            $workspace = AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $settings = $workspace->integration_settings ?? [];
            $whatsapp = $settings['whatsapp_meta'] ?? [];
            $secret = $this->sharedMetaValue($settings, $whatsapp, 'meta_app_secret');
            $verifyToken = $this->sharedMetaValue($settings, $whatsapp, 'meta_verify_token');

            $data = $this->validate([
                'metaGraphVersion' => ['required', 'regex:/^v[0-9]{1,3}\.[0-9]{1,2}$/D'],
                'metaAppSecret' => [filled($secret) ? 'nullable' : 'required', 'string', 'min:16', 'max:128', 'regex:/^\S+$/D'],
                'metaVerifyToken' => [filled($verifyToken) ? 'nullable' : 'required', 'alpha_dash:ascii', 'min:16', 'max:128'],
            ]);

            $meta = [
                'meta_version' => $data['metaGraphVersion'],
                'meta_app_secret' => $data['metaAppSecret'] ?? '' ?: $secret,
                'meta_verify_token' => $data['metaVerifyToken'] ?? '' ?: $verifyToken,
            ];
            $workspace->integration_settings = $meta + ['whatsapp_meta' => $meta + $whatsapp] + $settings;
            $workspace->save();
        });

        $this->reset('metaAppSecret', 'metaVerifyToken');
        $this->dispatch('meta-settings-saved');
    }

    private function sharedMetaValue(array $facebook, array $whatsapp, string $key): ?string
    {
        $facebookValue = $facebook[$key] ?? null;
        $whatsappValue = $whatsapp[$key] ?? null;

        if (filled($facebookValue) && filled($whatsappValue) && $facebookValue !== $whatsappValue) {
            return null;
        }

        return $facebookValue ?? $whatsappValue;
    }

    public function revealFacebookCredential(string $field): ?string
    {
        $workspace = $this->ownedKnowledgeWorkspace();

        return match ($field) {
            'facebookAccessToken' => $this->savedMetaToken($workspace, 'messenger', $this->facebookPageId),
            'metaAppSecret' => $this->sharedMetaValue($workspace->integration_settings ?? [], $workspace->integration_settings['whatsapp_meta'] ?? [], 'meta_app_secret'),
            'metaVerifyToken' => $this->sharedMetaValue($workspace->integration_settings ?? [], $workspace->integration_settings['whatsapp_meta'] ?? [], 'meta_verify_token'),
            default => abort(404),
        };
    }

    private function savedMetaToken(AutomationWorkspace $workspace, string $platform, string $externalId): ?string
    {
        $token = $workspace->channels()->where('platform', $platform)->where('current_connection', true)->where('external_id', $externalId)->value('access_token');

        return $token === null ? null : decrypt($token);
    }

    public function disconnectFacebook(): void
    {
        $this->disconnectMeta('messenger');
    }

    public function disconnectWhatsApp(): void
    {
        $this->disconnectMeta('whatsapp');
    }

    private function disconnectMeta(string $platform): void
    {
        $purchase = $this->purchase();
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->firstOrFail();
        $workspace = $this->knowledgeWorkspace($setup);
        $workspace
            ?->channels()
            ->where('platform', $platform)
            ->where('current_connection', true)
            ->update(['enabled' => false]);
    }

    private function ownedKnowledgeWorkspace(): AutomationWorkspace
    {
        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->firstOrFail();
        $workspace = $this->knowledgeWorkspace($setup);
        abort_unless($workspace, 404);

        return $workspace;
    }

    public function updateKnowledgeSource(int $id, string $action): void
    {
        abort_unless(in_array($action, ['reindex', 'pause', 'resume'], true), 422);
        $workspace = $this->ownedKnowledgeWorkspace();
        $this->resetErrorBag('knowledge');

        if ($action !== 'pause' && !app(KnowledgeEmbeddings::class)->hasApiKey($workspace)) {
            $this->addError('knowledge', 'PDF indexing is unavailable. Please contact Techwave.');

            return;
        }

        DB::transaction(function () use ($workspace, $id, $action): void {
            $source = $workspace->sources()->toBase()->where('id', $id);
            $current = (clone $source)->lockForUpdate()->first();
            abort_unless($current, 404);

            if (($action === 'pause' && !$current->enabled) || ($action === 'resume' && $current->enabled) || ($action === 'reindex' && (!$current->enabled || in_array($current->status, ['pending', 'processing'], true)))) {
                return;
            }

            $revision = Str::uuid()->toString();
            $source->update([
                'enabled' => $action !== 'pause',
                'status' => 'pending',
                'revision' => $revision,
                'updated_at' => now(),
            ]);

            if ($action !== 'pause') {
                ProcessKnowledgeSource::dispatch($workspace->id, $id, $revision)->afterCommit();
            }
        });
    }

    public function deleteKnowledgeSource(int $id): void
    {
        $workspace = $this->ownedKnowledgeWorkspace();
        $this->resetErrorBag('knowledge');

        DB::transaction(function () use ($workspace, $id): void {
            $source = $workspace->sources()->toBase()->where('id', $id);
            $current = (clone $source)->lockForUpdate()->first();
            abort_unless($current, 404);

            try {
                $disk = Storage::disk('automation_private');
                if ($current->path && $disk->exists($current->path) && !$disk->delete($current->path)) {
                    $this->addError('knowledge', 'The PDF could not be deleted. Please try again.');

                    return;
                }
            } catch (\League\Flysystem\FilesystemException $exception) {
                report($exception);
                $this->addError('knowledge', 'The PDF could not be deleted. Please try again.');

                return;
            }

            $source->delete();
        });
    }

    public function uploadDocument(): void
    {
        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $this->validate(['document' => 'required|file|mimes:pdf|extensions:pdf|max:20480']);
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->firstOrFail();
        $workspace = $this->knowledgeWorkspace($setup, true);

        if (!app(KnowledgeEmbeddings::class)->hasApiKey($workspace)) {
            $this->addError('document', 'PDF indexing is unavailable. Please contact Techwave.');

            return;
        }

        try {
            $path = $this->document->store("workspaces/{$workspace->id}", 'automation_private');
        } catch (\Throwable $exception) {
            report($exception);
            $path = false;
        }
        if (!$path) {
            $this->addError('document', 'The PDF could not be stored.');

            return;
        }

        $filename = $this->document->getClientOriginalName();
        $revision = Str::uuid()->toString();

        try {
            $sourceId = DB::table('automation_sources')->insertGetId([
                'workspace_id' => $workspace->id,
                'title' => Str::limit($filename, 255, ''),
                'path' => $path,
                'filename' => Str::limit($filename, 255, ''),
                'revision' => $revision,
                'indexing_driver' => 'laravel',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('automation_private')->delete($path);
            throw $exception;
        }

        ProcessKnowledgeSource::dispatch($workspace->id, $sourceId, $revision)->afterCommit();
        $this->reset('document');
    }

    public function run(string $channel = 'messenger'): void
    {
        abort_unless(in_array($channel, ['messenger', 'whatsapp'], true), 422);
        $purchase = $this->purchase();
        abort_unless(app(ClientAutomation::class)->entitled($purchase), 403);
        $this->testChannel = $channel;
        $this->reply = '';
        $this->resetErrorBag('run');
        $message = $this->validate(['message' => 'required|string|max:2000'])['message'];
        $setup = ClientAutomationSetup::query()->where('order_id', $purchase->id)->first();
        if ($setup?->paused) {
            $this->addError('run', 'Techwave has paused this automation.');

            return;
        }
        $automation = app(ClientAutomation::class);
        $settings = $automation->settings();
        if (!$automation->allows($purchase, $settings, $channel)) {
            $this->addError('run', 'Your plan does not include this channel.');

            return;
        }
        if (!$setup) {
            $this->addError('run', 'Save your business data before running the automation.');

            return;
        }

        $workspace = $this->knowledgeWorkspace($setup, true);
        [$url, $token] = $automation->workflow($purchase, $settings, $setup, $workspace);
        if (blank($url) || blank($token)) {
            $this->addError('run', 'Techwave has not connected the automation workflow yet.');

            return;
        }

        $previewId = (string) Str::uuid();
        $result = RateLimiter::attempt(
            'client-automation-run:' . auth()->id(),
            6,
            fn() => rescue(
                fn() => Http::acceptJson()
                    ->withToken($token)
                    ->withoutRedirecting()
                    ->timeout(20)
                    ->post(
                        $url,
                        [
                            'event_id' => $previewId,
                            'memory_key' => "preview:{$setup->id}:{$channel}:{$previewId}",
                            'history' => [],
                            'event' => 'client.automation.preview',
                            'channel' => $channel,
                        ] + $automation->payload($setup, $purchase, $settings, $workspace, $message),
                    ),
                fn() => null,
                report: false,
            ),
        );

        if ($result === false) {
            $this->addError('run', 'Too many runs. Try again in a minute.');

            return;
        }

        if ($result instanceof Response && $result->successful()) {
            $automation->recordWorkflowUsage($workspace, $previewId, $result->json('usage'));
        }
        $reply = $result instanceof Response && $result->successful() ? $result->json('reply') : null;
        if ($result instanceof Response && $result->successful()) {
            $blocked = $automation->blockedAction($purchase, $settings, $result->json('blocked_feature'));
            if ($blocked !== null) {
                $reply = $automation->fallbacks($purchase, $settings)[$blocked];
            }
        }
        if (!is_string($reply) || blank($reply)) {
            $this->addError('run', 'The workflow did not return a reply. Try again or contact Techwave.');

            return;
        }

        $this->reply = mb_substr($reply, 0, 10000);
    }

    public function with(): array
    {
        $purchase = $this->orderId === null ? null : $this->purchase();
        $setup = $purchase
            ? ClientAutomationSetup::query()
                ->where('order_id', $purchase->id)
                ->first(['id', 'paused'])
            : null;
        $workspace = $setup ? $this->knowledgeWorkspace($setup) : null;

        return [
            'orders' => $purchase ? collect() : $this->orders()->latest()->get(),
            'purchase' => $purchase,
            'features' => $purchase ? app(ClientAutomation::class)->features($purchase, app(ClientAutomation::class)->settings()) : [],
            'replyFields' => ClientAutomation::REPLY_FIELDS,
            'languages' => self::LANGUAGES,
            'facebookChannel' => $workspace
                ?->channels()
                ->where('platform', 'messenger')
                ->where('current_connection', true)
                ->first(['external_id', 'enabled']),
            'savedFacebookCredentials' => [
                'facebookAccessToken' => $workspace?->channels()->where('platform', 'messenger')->where('current_connection', true)->where('external_id', $this->facebookPageId)->exists() ?? false,
            ],
            'whatsappChannel' => $workspace
                ?->channels()
                ->where('platform', 'whatsapp')
                ->where('current_connection', true)
                ->first(['external_id', 'enabled']),
            'savedMetaCredentials' => [
                'metaAppSecret' => filled($this->sharedMetaValue($workspace?->integration_settings ?? [], $workspace?->integration_settings['whatsapp_meta'] ?? [], 'meta_app_secret')),
                'metaVerifyToken' => filled($this->sharedMetaValue($workspace?->integration_settings ?? [], $workspace?->integration_settings['whatsapp_meta'] ?? [], 'meta_verify_token')),
            ],
            'whatsappCallback' => $workspace && filled($workspace->integration_settings['whatsapp_meta']['meta_verify_token'] ?? null) ? route('automation.client.whatsapp', $workspace->id) : null,
            'facebookCallback' => $workspace && filled($workspace->integration_settings['meta_verify_token'] ?? null) ? route('automation.client.webhook', $workspace->id) : null,
            'documents' =>
                $workspace
                    ?->sources()
                    ->latest('id')
                    ->get(['id', 'filename', 'status', 'enabled']) ?? collect(),
            'canEdit' => $purchase && app(ClientAutomation::class)->entitled($purchase),
            'setupId' => $setup?->id,
            'intakes' =>
                $setup && app(ClientAutomation::class)->entitled($purchase)
                    ? AutomationIntake::where('setup_id', $setup->id)
                        ->whereNotNull('confirmed_at')
                        ->latest('confirmed_at')
                        ->latest('id')
                        ->paginate(10, ['*'], 'requests')
                    : null,
            'paused' => $setup?->paused ?? false,
        ];
    }
};
?>

<div x-data="{ sidebarOpen: false }" class="relative min-h-screen text-white">
    <div class="mx-auto max-w-350 px-4 py-6 sm:px-6 lg:px-8">
        <div
            class="rounded-2xl border border-white/10 bg-white/6 shadow-[0_20px_80px_rgba(0,0,0,0.22)] backdrop-blur-2xl">
            <div class="flex min-h-[calc(100vh-3rem)]">
                <div x-show="sidebarOpen" x-transition.opacity
                    class="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-sm lg:hidden" @click="sidebarOpen = false"
                    style="display:none;"></div>

                <livewire:shared.user-sidebar />

                <div class="min-w-0 flex-1 p-4 sm:p-6 lg:p-8">
                    <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div class="flex items-center gap-3">
                            <button type="button" @click="sidebarOpen = true" aria-label="Open account menu"
                                class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/8 text-white shadow-[0_10px_30px_rgba(0,0,0,0.18)] backdrop-blur-xl transition hover:bg-white/12 lg:hidden">
                                <span class="material-symbols-outlined">menu</span>
                            </button>

                            <div>
                                <h1 class="mt-1 text-3xl font-extrabold tracking-tight sm:text-4xl">
                                    My
                                    <span
                                        class="bg-linear-to-r from-cyan-300 to-blue-400 bg-clip-text text-transparent">Automation</span>
                                </h1>
                                <p class="mt-2 text-sm text-blue-100/50">
                                    Manage your automation setup, knowledge, and test replies.
                                </p>
                            </div>
                        </div>

                        <a wire:navigate href="{{ route('account.services') }}"
                            class="inline-flex items-center justify-center gap-2 rounded-2xl border border-white/10 bg-white/8 px-4 py-3 text-sm font-semibold text-white transition hover:bg-white/12">
                            <span class="material-symbols-outlined text-base">arrow_back</span>
                            My Services
                        </a>
                    </div>

                    @if ($purchase)
                        @if ($canEdit)
                            <div x-data="{ activeNode: null }" class="space-y-6">
                                <section class="rounded-2xl border border-white/10 bg-slate-950/50 p-4 sm:p-6">
                                    <header class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                        <div class="min-w-0">
                                            <h2 id="automation-workflow-title" class="text-xl font-bold text-white">
                                                {{ $purchase->servicePlan->serviceOption->card_title }}</h2>
                                            <p class="mt-1 text-sm text-blue-100/65">{{ $purchase->servicePlan->name }}
                                            </p>
                                        </div>
                                        @if ($setupId)
                                            <p class="text-xs text-blue-100/65">Setup ID <code
                                                    class="ml-1 rounded-md border border-white/10 bg-white/6 px-2 py-0.5 text-blue-100">{{ $setupId }}</code>
                                            </p>
                                        @endif
                                    </header>
                                    <div
                                        class="mt-4 overflow-hidden rounded-xl border border-slate-700/75 bg-slate-950 grid">
                                        <nav x-ref="workflowNodes" :inert="activeNode !== null"
                                            aria-labelledby="automation-workflow-title"
                                            class="col-start-1 row-start-1 min-w-0 overflow-x-auto bg-slate-950 bg-[radial-gradient(circle_at_center,#64748b45_1px,transparent_1px)] bg-size-[18px_18px]">
                                            <div
                                                class="mx-auto grid w-max min-w-full grid-cols-[3.5rem_1.75rem_3.5rem_1.75rem_3.5rem_1.75rem_3.5rem_1.75rem_3.5rem] grid-rows-[6rem_6rem] items-center justify-center px-3 py-5 sm:grid-cols-[6rem_4rem_6rem_4rem_6rem_4rem_6rem_4rem_6rem] sm:grid-rows-[9rem_9rem] sm:px-6 sm:py-8">
                                                <svg class="col-start-2 row-span-2 row-start-1 h-full w-full text-slate-500"
                                                    viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                                                    <path d="M0 50 H100" stroke="currentColor" fill="none"
                                                        vector-effect="non-scaling-stroke" />
                                                </svg>
                                                <svg class="col-start-4 row-span-2 row-start-1 h-full w-full text-slate-500"
                                                    viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                                                    <path d="M0 50 H100" stroke="currentColor" fill="none"
                                                        vector-effect="non-scaling-stroke" />
                                                </svg>
                                                <svg class="col-start-6 row-span-2 row-start-1 h-full w-full text-slate-500"
                                                    viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                                                    <path d="M0 50 C55 50 45 25 100 25 M0 50 C55 50 45 75 100 75"
                                                        stroke="currentColor" fill="none"
                                                        vector-effect="non-scaling-stroke" />
                                                </svg>
                                                <svg class="col-start-8 row-span-2 row-start-1 h-full w-full text-slate-500"
                                                    viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                                                    <path d="M0 25 H100 M0 75 H100" stroke="currentColor" fill="none"
                                                        vector-effect="non-scaling-stroke" />
                                                </svg>
                                                @foreach ([
        'setup' => ['label' => 'Assistant Profile', 'color' => 'text-cyan-300', 'placement' => 'col-start-1 row-span-2 row-start-1'],
        'knowledge' => ['label' => 'Knowledge PDFs', 'color' => 'text-violet-300', 'placement' => 'col-start-3 row-span-2 row-start-1'],
        'meta' => ['label' => 'Meta App Settings', 'color' => 'text-sky-300', 'placement' => 'col-start-5 row-span-2 row-start-1'],
        'facebook' => ['label' => 'Facebook Page', 'color' => 'text-blue-300', 'placement' => 'col-start-7 row-start-1'],
        'whatsapp' => ['label' => 'WhatsApp Business', 'color' => 'text-emerald-300', 'placement' => 'col-start-7 row-start-2'],
        'test-messenger' => ['label' => 'Test Facebook reply', 'color' => 'text-blue-300', 'placement' => 'col-start-9 row-start-1'],
        'test-whatsapp' => ['label' => 'Test WhatsApp reply', 'color' => 'text-emerald-300', 'placement' => 'col-start-9 row-start-2'],
    ] as $node => $meta)
                                                    <button type="button"
                                                        @click="activeNode = @js($node); $nextTick(() => $refs.closeNode.focus())"
                                                        :aria-pressed="activeNode === @js($node)"
                                                        aria-controls="automation-{{ $node }}"
                                                        class="{{ $meta['placement'] }} group relative w-full cursor-pointer rounded-lg text-center focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cyan-300 sm:focus-visible:outline-offset-4">
                                                        <span
                                                            :class="activeNode === @js($node) ?
                                                                'border-cyan-400 bg-slate-800 ring-2 ring-cyan-400/20' :
                                                                'border-slate-600 bg-slate-900 group-hover:border-cyan-300/60'"
                                                            class="relative flex h-14 w-full items-center justify-center rounded-lg border-2 shadow-lg transition sm:h-[88px] sm:rounded-xl">
                                                            @unless ($loop->first)
                                                                <span
                                                                    class="absolute left-0 top-1/2 z-10 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-slate-400 bg-slate-950"
                                                                    aria-hidden="true"></span>
                                                            @endunless
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="32"
                                                                height="32" viewBox="0 0 24 24" fill="none"
                                                                stroke="currentColor" stroke-width="2"
                                                                stroke-linecap="round" stroke-linejoin="round"
                                                                class="size-6 sm:size-8 {{ $meta['color'] }}"
                                                                aria-hidden="true">
                                                                @if ($node === 'setup')
                                                                    <path d="M13 19a4 4 0 0 0-8 0" />
                                                                    <path d="M16 10h2" />
                                                                    <path d="M16 14h2" />
                                                                    <circle cx="9" cy="12" r="3" />
                                                                    <rect x="2" y="5" width="20" height="14"
                                                                        rx="2" />
                                                                @elseif ($node === 'knowledge')
                                                                    <path
                                                                        d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z" />
                                                                    <path d="M14 2v5a1 1 0 0 0 1 1h5" />
                                                                    <path d="M8 18v-1" />
                                                                    <path d="M12 18v-6" />
                                                                    <path d="M16 18v-3" />
                                                                @elseif ($node === 'meta')
                                                                    <rect x="4" y="4" width="16" height="16"
                                                                        rx="3" />
                                                                    <path d="M8 9h8M8 15h8M10 7v4M14 13v4" />
                                                                @elseif ($node === 'whatsapp')
                                                                    <path
                                                                        d="M21 11.5a9 9 0 0 1-13.2 8L3 21l1.5-4.8A9 9 0 1 1 21 11.5Z" />
                                                                    <path
                                                                        d="M8 8c0 4 3 7 7 7l1-2-3-1-1 1-2-2 1-1-1-3Z" />
                                                                @elseif ($node === 'facebook')
                                                                    <path
                                                                        d="M21 11.5a8.4 8.4 0 0 1-8.8 8.1 9.3 9.3 0 0 1-2.4-.3L6 21v-3.6a7.8 7.8 0 0 1-2.5-5.9 8.4 8.4 0 0 1 8.7-8.1 8.4 8.4 0 0 1 8.8 8.1Z" />
                                                                    <path d="m8 13 3-3 2 2 3-2" />
                                                                @else
                                                                    <path
                                                                        d="M9 9.003a1 1 0 0 1 1.517-.859l4.997 2.997a1 1 0 0 1 0 1.718l-4.997 2.997A1 1 0 0 1 9 14.996z" />
                                                                    <circle cx="12" cy="12" r="10" />
                                                                @endif
                                                            </svg>
                                                            @unless (str_starts_with($node, 'test-'))
                                                                <span
                                                                    class="absolute right-0 top-1/2 z-10 size-3 translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-slate-400 bg-slate-950"
                                                                    aria-hidden="true"></span>
                                                            @endunless
                                                        </span>
                                                        <span
                                                            class="absolute inset-x-0 top-full mt-1.5 text-[10px] font-semibold leading-tight text-slate-100 sm:text-sm">{{ $meta['label'] }}</span>
                                                    </button>
                                                @endforeach
                                            </div>
                                        </nav>
                                        <aside x-show="activeNode !== null" x-cloak aria-label="Selected node settings"
                                            @keydown.escape.stop="$refs.closeNode.click()"
                                            class="relative z-10 col-start-1 row-start-1 my-3 w-[calc(100%_-_1.5rem)] min-w-0 max-w-xl place-self-center rounded-xl border border-slate-600/70 bg-slate-900/65 px-4 pb-4 pt-3 shadow-2xl backdrop-blur-sm max-sm:text-sm max-sm:[&_.text-sm]:text-xs sm:px-5 sm:pb-5">
                                            <button type="button" x-ref="closeNode"
                                                @click="const selected = $refs.workflowNodes.querySelector('[aria-pressed=true]'); activeNode = null; $nextTick(() => selected?.focus())"
                                                aria-label="Close node settings"
                                                class="mb-1 ml-auto flex size-8 cursor-pointer items-center justify-center rounded-full border border-slate-600 bg-slate-900/80 text-slate-300 hover:text-white focus-visible:outline-2 focus-visible:outline-cyan-300">
                                                <span class="material-symbols-outlined text-xl"
                                                    aria-hidden="true">close</span>
                                            </button>
                                            <div id="automation-setup" x-show="activeNode === 'setup'">
                                                <form wire:submit="save" x-data="{ saved: false }"
                                                    x-on:automation-setup-saved.window="saved = true">
                                                    <fieldset class="grid gap-4 sm:grid-cols-2">
                                                        <legend class="sr-only">AI reply settings</legend>
                                                        @foreach ($replyFields as $key => $label)
                                                            <label
                                                                class="block min-w-0 space-y-1.5 {{ in_array($key, ['assistant_name', 'assistant_designation'], true) ? '' : 'sm:col-span-2' }}"
                                                                wire:key="reply-field-{{ $key }}">
                                                                <span
                                                                    class="text-sm font-medium text-blue-100/85">{{ $label }}</span>
                                                                @if ($key === 'reply_language')
                                                                    <select wire:model="businessData.reply_language"
                                                                        class="block w-full rounded-xl border border-white/10 bg-slate-900/70 px-4 py-2.5 text-sm text-white outline-none transition focus:border-cyan-300/40">
                                                                        <option value="">Choose a language
                                                                        </option>
                                                                        @foreach ($languages as $language)
                                                                            <option value="{{ $language }}">
                                                                                {{ $language }}</option>
                                                                        @endforeach
                                                                    </select>
                                                                @elseif (in_array($key, ['assistant_name', 'assistant_designation'], true))
                                                                    <input type="text"
                                                                        wire:model="businessData.{{ $key }}"
                                                                        maxlength="100"
                                                                        placeholder="{{ $key === 'assistant_name' ? 'e.g. Rafi' : 'e.g. Customer Support Specialist' }}"
                                                                        class="block w-full rounded-xl border border-white/10 bg-white/6 px-4 py-2.5 text-sm text-white placeholder:text-blue-100/35 outline-none transition focus:border-cyan-300/40">
                                                                @else
                                                                    <textarea wire:model="businessData.{{ $key }}" rows="{{ $key === 'reply_instructions' ? 4 : 2 }}"
                                                                        maxlength="8000"
                                                                        class="block w-full rounded-xl border border-white/10 bg-white/6 px-4 py-2.5 text-sm text-white placeholder:text-blue-100/35 outline-none transition focus:border-cyan-300/40"></textarea>
                                                                @endif
                                                                @error('businessData.' . $key)
                                                                    <span
                                                                        class="text-sm text-rose-300">{{ $message }}</span>
                                                                @enderror
                                                            </label>
                                                        @endforeach
                                                    </fieldset>

                                                    <div class="mt-5 flex flex-wrap items-center gap-3">
                                                        <button type="submit" wire:loading.attr="disabled"
                                                            class="cursor-pointer disabled:cursor-not-allowed inline-flex items-center gap-2 rounded-xl bg-linear-to-r from-cyan-500 to-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-lg shadow-cyan-500/20 transition hover:-translate-y-0.5 disabled:opacity-60">Save</button>
                                                        <span x-show="saved" x-cloak role="status"
                                                            class="inline-flex items-center gap-1.5 text-sm text-emerald-300">
                                                            <span
                                                                class="material-symbols-outlined text-base">check_circle</span>
                                                            Setup saved.
                                                        </span>
                                                    </div>
                                                </form>
                                            </div>

                                            @foreach (['messenger' => 'Facebook', 'whatsapp' => 'WhatsApp'] as $channel => $channelLabel)
                                                <form wire:submit="run('{{ $channel }}')"
                                                    id="automation-test-{{ $channel }}"
                                                    wire:key="test-reply-{{ $channel }}"
                                                    x-show="activeNode === @js('test-' . $channel)" x-cloak>
                                                    <p class="mb-3 text-sm text-blue-100/75">{{ $channelLabel }}
                                                        preview. The reply appears here in the dashboard.</p>
                                                    @if (!$features[$channel])
                                                        <p class="mb-4 text-sm text-amber-200">Your plan does not
                                                            include this channel.</p>
                                                    @elseif ($paused)
                                                        <div class="mb-4 rounded-xl border border-amber-300/20 bg-amber-400/10 p-4 text-sm text-amber-200"
                                                            role="status">
                                                            Techwave has paused this automation.
                                                        </div>
                                                    @endif

                                                    <label class="block space-y-1.5">
                                                        <span class="text-sm font-medium text-blue-100/85">Sample
                                                            customer
                                                            message</span>
                                                        <textarea wire:model="message" maxlength="2000" required rows="4"
                                                            placeholder="Type a sample message your customer might send..."
                                                            class="block w-full rounded-xl border border-white/10 bg-white/6 px-4 py-2.5 text-sm text-white placeholder:text-blue-100/35 outline-none transition focus:border-cyan-300/40"></textarea>
                                                    </label>
                                                    @if ($testChannel === $channel)
                                                        @error('message')
                                                            <p role="alert" class="mt-2 text-sm text-rose-300">
                                                                {{ $message }}</p>
                                                        @enderror
                                                        @error('run')
                                                            <p role="alert" class="mt-2 text-sm text-rose-300">
                                                                {{ $message }}</p>
                                                        @enderror
                                                    @endif

                                                    <div class="mt-4 flex flex-wrap items-center gap-3">
                                                        <button type="submit" @disabled($paused || !$features[$channel])
                                                            wire:loading.attr="disabled"
                                                            wire:target="run('{{ $channel }}')"
                                                            class="inline-flex items-center gap-2 rounded-xl border border-cyan-300/25 bg-cyan-400/10 px-5 py-2.5 text-sm font-semibold text-cyan-100 transition hover:bg-cyan-400/20 disabled:opacity-50">
                                                            <span
                                                                class="material-symbols-outlined text-base">send</span>
                                                            Run test
                                                        </button>
                                                        <span wire:loading wire:target="run('{{ $channel }}')"
                                                            role="status"
                                                            class="text-sm text-blue-100/60">Running…</span>
                                                    </div>

                                                    @if ($testChannel === $channel && $reply)
                                                        <div
                                                            class="mt-5 rounded-2xl border border-white/10 bg-white/6 p-4">
                                                            <p
                                                                class="mb-2 text-xs font-semibold uppercase tracking-[0.16em] text-cyan-200/70">
                                                                Assistant reply</p>
                                                            <p role="status"
                                                                class="whitespace-pre-wrap break-words text-sm leading-6 text-blue-50/90">
                                                                {{ $reply }}</p>
                                                        </div>
                                                    @endif
                                                </form>
                                            @endforeach

                                            <section id="automation-knowledge" x-show="activeNode === 'knowledge'"
                                                x-cloak>
                                                @if ($setupId)
                                                    <form wire:submit="uploadDocument" class="space-y-4">
                                                        <label class="block space-y-2">
                                                            <span class="text-sm font-medium text-blue-100/85">PDF
                                                                document (up to 20 MB)</span>
                                                            <input type="file" wire:model="document"
                                                                accept=".pdf,application/pdf"
                                                                class="block w-full rounded-xl border border-white/10 bg-white/6 p-3 text-sm text-blue-100/80 file:mr-3 file:rounded-lg file:border-0 file:bg-cyan-400/15 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-cyan-100 hover:file:bg-cyan-400/25">
                                                        </label>
                                                        @error('document')
                                                            <p role="alert" class="text-sm text-rose-300">
                                                                {{ $message }}</p>
                                                        @enderror
                                                        <button type="submit" wire:loading.attr="disabled"
                                                            wire:target="document,uploadDocument"
                                                            class="inline-flex items-center gap-2 rounded-xl bg-linear-to-r from-cyan-500 to-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-lg shadow-cyan-500/20 transition hover:-translate-y-0.5 disabled:opacity-60">
                                                            <span
                                                                class="material-symbols-outlined text-base">upload_file</span>
                                                            Upload PDF
                                                        </button>
                                                        <span wire:loading wire:target="document,uploadDocument"
                                                            class="ml-2 text-sm text-blue-100/60">Uploading…</span>
                                                    </form>

                                                    <div class="mt-6">
                                                        @error('knowledge')
                                                            <p role="alert" class="mb-3 text-sm text-rose-300">
                                                                {{ $message }}</p>
                                                        @enderror
                                                        @if ($documents->isNotEmpty())
                                                            <ul
                                                                class="divide-y divide-white/10 overflow-hidden rounded-2xl border border-white/10">
                                                                @foreach ($documents as $source)
                                                                    <li wire:key="knowledge-document-{{ $source->id }}"
                                                                        class="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-3 gap-y-3 bg-white/4 px-4 py-3">
                                                                        <div class="flex min-w-0 items-center gap-3">
                                                                            <div
                                                                                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-white/10 bg-white/6 text-blue-100/70">
                                                                                <span
                                                                                    class="material-symbols-outlined text-base">picture_as_pdf</span>
                                                                            </div>
                                                                            <span
                                                                                class="min-w-0 break-all text-sm text-white">{{ $source->filename }}</span>
                                                                        </div>
                                                                        @php
                                                                            $status = $source->enabled
                                                                                ? $source->status
                                                                                : 'paused';
                                                                            $badge = match ($status) {
                                                                                'indexed'
                                                                                    => 'border-emerald-300/20 bg-emerald-400/10 text-emerald-200',
                                                                                'failed'
                                                                                    => 'border-rose-300/20 bg-rose-400/10 text-rose-200',
                                                                                'processing',
                                                                                'pending'
                                                                                    => 'border-amber-300/20 bg-amber-400/10 text-amber-200',
                                                                                default
                                                                                    => 'border-cyan-300/20 bg-cyan-400/10 text-cyan-100',
                                                                            };
                                                                        @endphp
                                                                        <span
                                                                            class="justify-self-end rounded-full border px-2.5 py-1 text-[11px] font-semibold {{ $badge }}">{{ ucfirst($status) }}</span>
                                                                        <div
                                                                            class="col-span-2 flex flex-wrap items-center gap-2 text-xs">
                                                                            <button type="button"
                                                                                wire:click="updateKnowledgeSource({{ $source->id }}, 'reindex')"
                                                                                @disabled(!$source->enabled || in_array($source->status, ['pending', 'processing'], true))
                                                                                wire:loading.attr="disabled"
                                                                                wire:target="updateKnowledgeSource,deleteKnowledgeSource"
                                                                                class="cursor-pointer rounded-lg border border-white/15 px-2.5 py-1.5 text-cyan-200 disabled:cursor-not-allowed disabled:opacity-40">Reindex</button>
                                                                            <button type="button"
                                                                                wire:click="updateKnowledgeSource({{ $source->id }}, '{{ $source->enabled ? 'pause' : 'resume' }}')"
                                                                                wire:loading.attr="disabled"
                                                                                wire:target="updateKnowledgeSource,deleteKnowledgeSource"
                                                                                class="cursor-pointer rounded-lg border border-white/15 px-2.5 py-1.5 text-blue-100 disabled:cursor-not-allowed disabled:opacity-40">{{ $source->enabled ? 'Pause' : 'Resume' }}</button>
                                                                            <button type="button"
                                                                                x-on:click="confirmAlert({
                                                                title: 'Delete knowledge PDF?',
                                                                message: 'This permanently removes the PDF from your workflow.',
                                                                confirmText: 'Delete',
                                                            }).then(confirmed => confirmed &amp;&amp; $wire.deleteKnowledgeSource({{ $source->id }}))"
                                                                                wire:loading.attr="disabled"
                                                                                wire:target="updateKnowledgeSource,deleteKnowledgeSource"
                                                                                class="cursor-pointer rounded-lg border border-rose-300/25 px-2.5 py-1.5 text-rose-200 disabled:cursor-not-allowed disabled:opacity-40">Delete</button>
                                                                        </div>
                                                                    </li>
                                                                @endforeach
                                                            </ul>
                                                        @else
                                                            <div
                                                                class="rounded-2xl border border-dashed border-white/15 bg-white/4 px-6 py-8 text-center">
                                                                <p class="text-sm text-blue-100/55">No knowledge PDFs
                                                                    uploaded yet.</p>
                                                            </div>
                                                        @endif
                                                    </div>
                                                @else
                                                    <div
                                                        class="rounded-2xl border border-dashed border-white/15 bg-white/4 px-6 py-8 text-center">
                                                        <p class="text-sm text-blue-100/60">Save your setup first to
                                                            upload knowledge PDFs.</p>
                                                    </div>
                                                @endif
                                            </section>
                                            <section id="automation-meta" x-show="activeNode === 'meta'" x-cloak>
                                                @if ($setupId)
                                                    <p class="mb-4 text-sm text-blue-100/75">Enter the Graph API
                                                        version, app secret, and verify token for the Meta app connected
                                                        to both channels.</p>
                                                    @if ($facebookCallback)
                                                        <div class="mb-3 space-y-1 text-sm" x-data="{
                                                            message: '',
                                                            resetTimer: null,
                                                            destroy() { clearTimeout(this.resetTimer); },
                                                            async copyCallback() {
                                                                const input = this.$refs.callback;
                                                                clearTimeout(this.resetTimer);
                                                                try {
                                                                    await navigator.clipboard.writeText(input.value);
                                                                    this.message = 'Copied';
                                                                } catch {
                                                                    input.focus();
                                                                    input.select();
                                                                    this.message = document.execCommand('copy') ?
                                                                        'Copied' :
                                                                        'Press Ctrl+C or Command+C to copy.';
                                                                }
                                                                this.resetTimer = setTimeout(() => this.message = '', 2500);
                                                            },
                                                        }">
                                                            <label for="client-meta-callback">Meta callback URL</label>
                                                            <div class="relative">
                                                                <input id="client-meta-callback" x-ref="callback"
                                                                    readonly value="{{ $facebookCallback }}"
                                                                    class="w-full rounded-xl border border-white/10 bg-white/6 py-2 pl-3 pr-12 text-sm">
                                                                <button type="button"
                                                                    aria-label="Copy Meta callback URL"
                                                                    title="Copy Meta callback URL"
                                                                    x-on:click="copyCallback()"
                                                                    class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded-lg text-cyan-200 hover:bg-white/10">
                                                                    <span class="material-symbols-outlined text-lg"
                                                                        aria-hidden="true"
                                                                        x-text="message === 'Copied' ? 'check' : 'content_copy'">content_copy</span>
                                                                </button>
                                                                <p x-show="message" x-cloak x-text="message"
                                                                    role="status"
                                                                    class="pointer-events-none absolute right-0 bottom-full z-10 mb-1 rounded-md bg-slate-800 px-2 py-1 text-xs font-medium text-cyan-200 shadow-lg">
                                                                </p>
                                                            </div>
                                                        </div>
                                                    @endif
                                                    <form wire:submit="saveMetaSettings"
                                                        class="grid gap-3 sm:grid-cols-2">
                                                        @foreach ([
        'metaGraphVersion' => ['Graph API version', 'text', 'e.g. v23.0'],
        'metaAppSecret' => ['Meta app secret', 'password', 'Enter the app secret'],
        'metaVerifyToken' => ['Webhook verify token', 'password', 'Enter your verify token'],
    ] as $key => [$label, $type, $placeholder])
                                                            <div class="space-y-1 text-sm {{ $key === 'metaVerifyToken' ? 'sm:col-span-2' : '' }}"
                                                                wire:key="meta-field-{{ $key }}">
                                                                <label
                                                                    for="{{ $key }}">{{ $label }}</label>
                                                                @if ($type === 'password')
                                                                    @php $saved = $savedMetaCredentials[$key]; @endphp
                                                                    <div class="relative"
                                                                        data-saved="{{ $saved ? 'true' : 'false' }}"
                                                                        x-data="{ visible: false, savedValue: '', loading: false }"
                                                                        x-on:meta-settings-saved.window="visible = false; savedValue = ''">
                                                                        <input id="{{ $key }}"
                                                                            x-ref="value"
                                                                            :type="visible ? 'text' : 'password'"
                                                                            wire:model="{{ $key }}"
                                                                            autocomplete="new-password"
                                                                            @required(!$saved)
                                                                            placeholder="{{ $saved ? '••••••••••••' : $placeholder }}"
                                                                            class="w-full rounded-xl border border-white/10 bg-white/6 py-2 pl-3 pr-11">
                                                                        <input
                                                                            x-show="visible && savedValue && !$refs.value.value"
                                                                            x-cloak :value="savedValue" readonly
                                                                            aria-label="Saved {{ $label }}"
                                                                            class="absolute inset-0 w-full rounded-xl border border-white/10 bg-slate-900 py-2 pl-3 pr-11">
                                                                        <button type="button" :disabled="loading"
                                                                            :aria-pressed="visible"
                                                                            :aria-label="(visible ? 'Hide ' : 'Show ') +
                                                                            @js($label)"
                                                                            x-on:click="
                                                                if (visible) { visible = false; savedValue = ''; return; }
                                                                if ($refs.value.value || $el.parentElement.dataset.saved !== 'true') { visible = true; return; }
                                                                loading = true;
                                                                try {
                                                                    savedValue = await $wire.revealFacebookCredential(@js($key)) || '';
                                                                    visible = !!savedValue;
                                                                } finally {
                                                                    loading = false;
                                                                }
                                                            "
                                                                            class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded-lg text-cyan-200 hover:bg-white/10 disabled:opacity-50">
                                                                            <span
                                                                                class="material-symbols-outlined text-lg"
                                                                                aria-hidden="true"
                                                                                x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                                                                        </button>
                                                                    </div>
                                                                @else
                                                                    <input id="{{ $key }}" type="text"
                                                                        wire:model="{{ $key }}"
                                                                        autocomplete="off"
                                                                        placeholder="{{ $placeholder }}" required
                                                                        class="w-full rounded-xl border border-white/10 bg-white/6 px-3 py-2">
                                                                @endif
                                                                @error($key)
                                                                    <span role="alert"
                                                                        class="block text-rose-300">{{ $message }}</span>
                                                                @enderror
                                                            </div>
                                                        @endforeach
                                                        <div class="sm:col-span-2">
                                                            <button type="submit" wire:loading.attr="disabled"
                                                                wire:target="saveMetaSettings"
                                                                class="cursor-pointer disabled:cursor-not-allowed rounded-xl bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60">Save</button>
                                                        </div>
                                                    </form>
                                                @else
                                                    <p class="text-sm text-blue-100/75">Save your Assistant Profile
                                                        first to configure your Meta app.</p>
                                                @endif
                                            </section>
                                            <section id="automation-facebook" x-show="activeNode === 'facebook'"
                                                x-cloak>
                                                @if ($setupId)
                                                    <details wire:ignore
                                                        class="mb-4 rounded-xl border border-white/10 bg-white/5 px-4 py-3 text-sm">
                                                        <summary class="cursor-pointer font-semibold text-cyan-200">How
                                                            to connect your Facebook Page</summary>
                                                        <ol class="mt-3 list-decimal space-y-2 pl-5 text-blue-100/80">
                                                            <li>Open <a href="https://developers.facebook.com/apps/"
                                                                    target="_blank" rel="noopener noreferrer"
                                                                    class="text-cyan-200 underline">Meta for
                                                                    Developers</a>, select your app, and go to
                                                                <strong>App settings → Basic → App secret →
                                                                    Show</strong>.
                                                            </li>
                                                            <li>Get your <strong>Page access token</strong> from the
                                                                app’s Messenger settings. Enter the connected Facebook
                                                                Page’s ID.
                                                            </li>
                                                            <li>Save your shared credentials in <strong>Meta App
                                                                    Settings</strong>, then save the Facebook connection
                                                                here.</li>
                                                            <li>Copy the callback URL from Meta App Settings. In Meta’s
                                                                webhook settings, enter that URL and the same verify
                                                                token. Subscribe your Page to the <code>messages</code>
                                                                webhook field.</li>
                                                        </ol>
                                                    </details>
                                                    @if ($facebookCallback)
                                                        <div class="mb-4 space-y-2">
                                                            @if ($facebookChannel?->enabled)
                                                                <button type="button" wire:click="disconnectFacebook"
                                                                    wire:loading.attr="disabled"
                                                                    wire:target="disconnectFacebook"
                                                                    class="rounded-lg border border-white/15 px-3 py-2 text-sm">Turn
                                                                    off live replies</button>
                                                            @endif
                                                        </div>
                                                    @endif
                                                    @if (!$features['messenger'])
                                                        <p class="mb-3 text-sm text-amber-200">Your plan does not
                                                            include this channel.</p>
                                                    @endif
                                                    <form wire:submit="connectFacebook"
                                                        class="grid gap-3 sm:grid-cols-2">
                                                        @foreach ([
        'facebookPageId' => ['Facebook Page ID', 'text', $facebookChannel?->external_id ?? 'e.g. 123456789012345'],
        'facebookAccessToken' => ['Page access token', 'password', 'e.g. EAAB…'],
    ] as $key => [$label, $type, $placeholder])
                                                            <div class="space-y-1 text-sm {{ $key === 'facebookVerifyToken' ? 'sm:col-span-2' : '' }}"
                                                                wire:key="facebook-field-{{ $key }}">
                                                                <label
                                                                    for="{{ $key }}">{{ $label }}</label>
                                                                @if ($type === 'password')
                                                                    @php $saved = $savedFacebookCredentials[$key]; @endphp
                                                                    <div class="relative"
                                                                        data-saved="{{ $saved ? 'true' : 'false' }}"
                                                                        x-data="{ visible: false, savedValue: '', loading: false }"
                                                                        x-on:facebook-connection-saved.window="visible = false; savedValue = ''">
                                                                        <input id="{{ $key }}"
                                                                            x-ref="value"
                                                                            :type="visible ? 'text' : 'password'"
                                                                            wire:model="{{ $key }}"
                                                                            autocomplete="new-password"
                                                                            @required(!$saved)
                                                                            placeholder="{{ $saved ? '••••••••••••' : $placeholder }}"
                                                                            class="w-full rounded-xl border border-white/10 bg-white/6 py-2 pl-3 pr-11">
                                                                        <input
                                                                            x-show="visible && savedValue && !$refs.value.value"
                                                                            x-cloak :value="savedValue" readonly
                                                                            aria-label="Saved {{ $label }}"
                                                                            class="absolute inset-0 w-full rounded-xl border border-white/10 bg-slate-900 py-2 pl-3 pr-11">
                                                                        <button type="button" :disabled="loading"
                                                                            :aria-pressed="visible"
                                                                            :aria-label="(visible ? 'Hide ' : 'Show ') +
                                                                            @js($label)"
                                                                            x-on:click="
                                                                if (visible) { visible = false; savedValue = ''; return; }
                                                                if ($refs.value.value || $el.parentElement.dataset.saved !== 'true') { visible = true; return; }
                                                                loading = true;
                                                                try {
                                                                    savedValue = await $wire.revealFacebookCredential(@js($key)) || '';
                                                                    visible = !!savedValue;
                                                                } finally {
                                                                    loading = false;
                                                                }
                                                            "
                                                                            class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded-lg text-cyan-200 hover:bg-white/10 disabled:opacity-50">
                                                                            <span
                                                                                class="material-symbols-outlined text-lg"
                                                                                aria-hidden="true"
                                                                                x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                                                                        </button>
                                                                    </div>
                                                                @else
                                                                    <input id="{{ $key }}" type="text"
                                                                        wire:model="{{ $key }}"
                                                                        autocomplete="off"
                                                                        placeholder="{{ $placeholder }}" required
                                                                        class="w-full rounded-xl border border-white/10 bg-white/6 px-3 py-2">
                                                                @endif
                                                                @error($key)
                                                                    <span role="alert"
                                                                        class="block text-rose-300">{{ $message }}</span>
                                                                @enderror
                                                            </div>
                                                        @endforeach
                                                        <div class="sm:col-span-2">
                                                            <button type="submit" wire:loading.attr="disabled"
                                                                wire:target="connectFacebook"
                                                                @disabled(!$features['messenger'])
                                                                class="cursor-pointer disabled:cursor-not-allowed rounded-xl bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60">Save</button>
                                                        </div>
                                                    </form>
                                                @else
                                                    <p class="text-sm text-blue-100/75">Save your Assistant Profile
                                                        first to connect a Facebook Page.</p>
                                                @endif
                                            </section>
                                            <section id="automation-whatsapp" x-show="activeNode === 'whatsapp'"
                                                x-cloak>
                                                @if ($setupId)
                                                    <details wire:ignore
                                                        class="mb-4 rounded-xl border border-white/10 bg-white/5 px-4 py-3 text-sm">
                                                        <summary class="cursor-pointer font-semibold text-cyan-200">How
                                                            to connect WhatsApp Business</summary>
                                                        <ol class="mt-3 list-decimal space-y-2 pl-5 text-blue-100/80">
                                                            <li>Get the Phone Number ID and access token from your Meta
                                                                app’s WhatsApp API setup.</li>
                                                            <li>Save your shared credentials in <strong>Meta App
                                                                    Settings</strong> before connecting WhatsApp.</li>
                                                            <li>Save the connection, copy the callback URL from Meta App
                                                                Settings, and use the same verify token in Meta.
                                                                Subscribe the WhatsApp Business Account to the messages
                                                                webhook field.</li>
                                                        </ol>
                                                    </details>
                                                    @if ($whatsappCallback)
                                                        <div class="mb-4 space-y-2">
                                                            @if ($whatsappChannel?->enabled)
                                                                <p role="status" class="text-sm text-emerald-200">
                                                                    Phone number ID {{ $whatsappChannel->external_id }}
                                                                    saved.
                                                                    Live replies require an active subscription to the
                                                                    webhook in Meta.</p>
                                                                <button type="button" wire:click="disconnectWhatsApp"
                                                                    wire:loading.attr="disabled"
                                                                    wire:target="disconnectWhatsApp"
                                                                    class="rounded-lg border border-white/15 px-3 py-2 text-sm">Turn
                                                                    off live replies</button>
                                                            @endif
                                                        </div>
                                                    @endif
                                                    @if (!$features['whatsapp'])
                                                        <p class="mb-3 text-sm text-amber-200">Your plan does not
                                                            include this channel.</p>
                                                    @endif
                                                    <form wire:submit="connectWhatsApp"
                                                        class="grid gap-3 sm:grid-cols-2">
                                                        @foreach ([
        'whatsappPhoneNumberId' => ['WhatsApp phone number ID', 'text', $whatsappChannel?->external_id ?? 'e.g. 123456789012345'],
        'whatsappAccessToken' => ['WhatsApp access token', 'password', 'e.g. EAAB…'],
    ] as $key => [$label, $type, $placeholder])
                                                            <div class="space-y-1 text-sm {{ $key === 'whatsappVerifyToken' ? 'sm:col-span-2' : '' }}"
                                                                wire:key="whatsapp-field-{{ $key }}">
                                                                <label
                                                                    for="{{ $key }}">{{ $label }}</label>
                                                                @if ($type === 'password')
                                                                    @php $saved = match ($key) {
                                                                            'whatsappAccessToken'
                                                                                => $whatsappChannel?->external_id ===
                                                                                $whatsappPhoneNumberId,
                                                                            default => false,
                                                                    }; @endphp
                                                                    <div class="relative"
                                                                        data-saved="{{ $saved ? 'true' : 'false' }}"
                                                                        x-data="{ visible: false, savedValue: '', loading: false }"
                                                                        x-on:whatsapp-connection-saved.window="visible = false; savedValue = ''">
                                                                        <input id="{{ $key }}"
                                                                            x-ref="value"
                                                                            :type="visible ? 'text' : 'password'"
                                                                            wire:model="{{ $key }}"
                                                                            autocomplete="new-password"
                                                                            @required(!$saved)
                                                                            placeholder="{{ $saved ? '••••••••••••' : $placeholder }}"
                                                                            class="w-full rounded-xl border border-white/10 bg-white/6 py-2 pl-3 pr-11">
                                                                        <input
                                                                            x-show="visible && savedValue && !$refs.value.value"
                                                                            x-cloak :value="savedValue" readonly
                                                                            aria-label="Saved {{ $label }}"
                                                                            class="absolute inset-0 w-full rounded-xl border border-white/10 bg-slate-900 py-2 pl-3 pr-11">
                                                                        <button type="button" :disabled="loading"
                                                                            :aria-pressed="visible"
                                                                            :aria-label="(visible ? 'Hide ' : 'Show ') +
                                                                            @js($label)"
                                                                            x-on:click="
                                                                if (visible) { visible = false; savedValue = ''; return; }
                                                                if ($refs.value.value || $el.parentElement.dataset.saved !== 'true') { visible = true; return; }
                                                                loading = true;
                                                                try {
                                                                    savedValue = await $wire.revealFacebookCredential(@js($key)) || '';
                                                                    visible = !!savedValue;
                                                                } finally {
                                                                    loading = false;
                                                                }
                                                            "
                                                                            class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded-lg text-cyan-200 hover:bg-white/10 disabled:opacity-50">
                                                                            <span
                                                                                class="material-symbols-outlined text-lg"
                                                                                aria-hidden="true"
                                                                                x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                                                                        </button>
                                                                    </div>
                                                                @else
                                                                    <input id="{{ $key }}" type="text"
                                                                        wire:model="{{ $key }}"
                                                                        autocomplete="off"
                                                                        placeholder="{{ $placeholder }}" required
                                                                        class="w-full rounded-xl border border-white/10 bg-white/6 px-3 py-2">
                                                                @endif
                                                                @error($key)
                                                                    <span role="alert"
                                                                        class="block text-rose-300">{{ $message }}</span>
                                                                @enderror
                                                            </div>
                                                        @endforeach
                                                        <div class="sm:col-span-2">
                                                            <button type="submit" wire:loading.attr="disabled"
                                                                wire:target="connectWhatsApp"
                                                                @disabled(!$features['whatsapp'])
                                                                class="cursor-pointer disabled:cursor-not-allowed rounded-xl bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950 disabled:opacity-60">Save</button>
                                                        </div>
                                                    </form>
                                                @else
                                                    <p class="text-sm text-blue-100/75">Save your Assistant Profile
                                                        first to connect a WhatsApp Business number.</p>
                                                @endif
                                            </section>
                                        </aside>
                                    </div>
                                </section>
                            </div>
                            @if ($setupId)
                                <section class="mt-6 rounded-2xl border border-white/10 bg-slate-950/50 p-4 sm:p-6">
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <h2 class="text-lg font-bold text-white">Orders and appointments</h2>
                                        <button type="button" wire:click="$refresh" wire:loading.attr="disabled"
                                            class="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-white/10 px-3 py-2 text-sm text-cyan-200 hover:bg-white/10">
                                            <span class="material-symbols-outlined text-base"
                                                aria-hidden="true">refresh</span> Refresh
                                        </button>
                                    </div>
                                    <div class="mt-4 divide-y divide-white/10">
                                        @forelse ($intakes as $entry)
                                            @php($contact = $entry->details)
                                            <details wire:key="intake-{{ $entry->id }}" class="py-3 text-sm">
                                                <summary class="cursor-pointer text-cyan-200">
                                                    <span
                                                        class="font-semibold">{{ $entry->appointment_at ? 'Appointment' : 'Order' }}
                                                        #{{ $entry->id }}</span>
                                                    <span class="break-words text-white"> · {{ $contact['name'] }} ·
                                                        {{ $entry->appointment_at ? $entry->appointment_at->format('M j, Y g:i A') . ' ' . config('app.timezone') : $contact['product'] }}</span>
                                                    <span
                                                        class="ml-2 text-xs text-blue-100/70">{{ $entry->channel === 'messenger' ? 'Messenger' : 'WhatsApp' }}</span>
                                                </summary>
                                                <dl class="mt-3 grid gap-3 rounded-xl bg-white/5 p-4 sm:grid-cols-2">
                                                    @foreach (['Email' => $contact['email'], 'Phone' => $contact['phone'], 'Delivery address' => $contact['address'] ?? null, 'Confirmed' => $entry->confirmed_at->format('M j, Y g:i A')] as $label => $value)
                                                        @if ($value !== null)
                                                            <div class="min-w-0">
                                                                <dt class="text-xs text-blue-100/60">
                                                                    {{ $label }}</dt>
                                                                <dd class="mt-1 break-words">{{ $value }}</dd>
                                                            </div>
                                                        @endif
                                                    @endforeach
                                                </dl>
                                            </details>
                                        @empty
                                            <p class="text-sm text-blue-100/65">Confirmed orders and appointments will
                                                appear here.</p>
                                        @endforelse
                                    </div>
                                    @if ($intakes->hasPages())
                                        <div class="mt-4 flex items-center justify-between text-sm">
                                            <button type="button"
                                                class="cursor-pointer text-cyan-200 disabled:opacity-40"
                                                wire:click="previousPage('requests')"
                                                @disabled($intakes->onFirstPage())>Previous</button>
                                            <span>Page {{ $intakes->currentPage() }} of
                                                {{ $intakes->lastPage() }}</span>
                                            <button type="button"
                                                class="cursor-pointer text-cyan-200 disabled:opacity-40"
                                                wire:click="nextPage('requests')"
                                                @disabled(!$intakes->hasMorePages())>Next</button>
                                        </div>
                                    @endif
                                </section>
                            @endif
                        @else
                            <div
                                class="rounded-2xl border border-amber-300/20 bg-amber-400/10 p-5 text-sm text-amber-100">
                                <div class="flex items-start gap-3">
                                    <span class="material-symbols-outlined mt-0.5 text-amber-200">info</span>
                                    <p>An active, paid service is required to edit or run this automation.</p>
                                </div>
                            </div>
                        @endif
                    @else
                        <div
                            class="rounded-[28px] border border-white/10 bg-white/8 p-5 shadow-[0_16px_50px_rgba(0,0,0,0.18)] backdrop-blur-2xl">
                            <div class="mb-5 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-xs uppercase tracking-[0.18em] text-blue-100/45">Automation Services
                                    </p>
                                    <h2 class="mt-1 text-xl font-bold text-white">Your automation purchases</h2>
                                    <p class="mt-1 text-sm text-blue-100/55">Select a service to configure its AI setup
                                        and knowledge.</p>
                                </div>
                            </div>

                            @if ($orders->count())
                                <div class="grid gap-4 sm:grid-cols-2">
                                    @foreach ($orders as $order)
                                        <a wire:navigate href="{{ route('account.automation', $order->id) }}"
                                            wire:key="automation-order-{{ $order->id }}"
                                            class="group rounded-[24px] border border-white/10 bg-white/7 p-5 transition hover:-translate-y-0.5 hover:border-cyan-300/30 hover:bg-white/10">
                                            <div class="flex items-start gap-3">
                                                <div
                                                    class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl border border-cyan-300/20 bg-cyan-400/10 text-cyan-200">
                                                    <span class="material-symbols-outlined text-xl">smart_toy</span>
                                                </div>
                                                <div class="min-w-0">
                                                    <h3 class="text-base font-bold text-white">
                                                        {{ $order->servicePlan->serviceOption->card_title }}</h3>
                                                    <p class="mt-1 text-sm text-blue-100/60">
                                                        {{ $order->servicePlan->name }}</p>
                                                    <p
                                                        class="mt-3 inline-flex items-center gap-1 text-xs font-semibold text-cyan-200/90">
                                                        Manage setup
                                                        <span
                                                            class="material-symbols-outlined text-sm transition group-hover:translate-x-0.5">arrow_forward</span>
                                                    </p>
                                                </div>
                                            </div>
                                        </a>
                                    @endforeach
                                </div>
                            @else
                                <div
                                    class="flex flex-col items-center justify-center rounded-[24px] border border-dashed border-white/15 bg-white/5 px-6 py-12 text-center">
                                    <div
                                        class="flex h-14 w-14 items-center justify-center rounded-2xl border border-cyan-300/20 bg-cyan-400/10 text-cyan-200">
                                        <span class="material-symbols-outlined text-2xl">smart_toy</span>
                                    </div>
                                    <h3 class="mt-4 text-lg font-bold text-white">No automation purchases yet</h3>
                                    <p class="mt-2 max-w-md text-sm leading-6 text-blue-100/55">Your Business
                                        Automation purchases will appear here once you have an active order.</p>
                                    <a wire:navigate href="{{ route('account.services') }}"
                                        class="mt-5 inline-flex items-center gap-2 rounded-2xl border border-white/10 bg-white/8 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-white/12">
                                        <span class="material-symbols-outlined text-base">arrow_back</span>
                                        Go to My Services
                                    </a>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
