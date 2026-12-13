<?php

use App\Models\AutomationWorkspace;
use App\Models\ServicePlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Client Automation Setups')] class extends Component {
    private const SERVICES = [
        'restaurant-automation' => 'Restaurant',
        'e-commerce-automation' => 'E-commerce',
        'garments-automation' => 'Garments',
    ];

    public array $workflows = [];

    public string $defaultWebhookUrl = '';

    public string $webhookToken = '';

    public array $serviceSettings = [];

    public array $planInstructions = [];

    private function plans(): Collection
    {
        return ServicePlan::query()->whereHas('serviceOption', fn($option) => $option->whereIn('slug', array_keys(self::SERVICES))->whereHas('service', fn($service) => $service->where('slug', 'business-automation')))->with('serviceOption:id,slug')->orderBy('sort_order')->orderBy('id')->get();
    }

    public function boot(): void
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);
    }

    public function mount(): void
    {
        $settings = AutomationWorkspace::techwave()->integration_settings ?? [];
        $this->workflows = $settings['client_workflows'] ?? [];
        $this->defaultWebhookUrl = $settings['client_n8n_url'] ?? '';
        $this->serviceSettings = $settings['client_service_settings'] ?? [];
        $this->planInstructions = array_intersect_key($settings['client_plan_instructions'] ?? [], $this->plans()->keyBy('id')->all());
    }

    public function saveWorkflows(): void
    {
        $serviceKeys = implode(',', array_keys(self::SERVICES));
        $rules = [
            'defaultWebhookUrl' => 'nullable|url:https|max:2048',
            'webhookToken' => ['nullable', 'string', 'max:4096', 'regex:/^\S+$/D'],
            'workflows' => 'array:' . $serviceKeys,
            'serviceSettings' => 'array:' . $serviceKeys,
        ];
        foreach (array_keys(self::SERVICES) as $service) {
            $rules['workflows.' . $service] = 'nullable|url:https|max:2048';
            $rules['serviceSettings.' . $service] = 'array:behavior,reply_instructions';
            $rules['serviceSettings.' . $service . '.behavior'] = 'nullable|string|max:8000';
            $rules['serviceSettings.' . $service . '.reply_instructions'] = 'nullable|string|max:8000';
        }
        $plans = $this->plans();
        $rules['planInstructions'] = ['array', 'max:' . $plans->count()];
        $rules['planInstructions.*'] = 'nullable|string|max:8000';
        $data = $this->validate($rules);
        $planInstructions = array_intersect_key($data['planInstructions'], $plans->keyBy('id')->all());
        $settings = [
            'client_n8n_url' => $data['defaultWebhookUrl'] ?? null,
            'client_workflows' => array_filter($data['workflows'], fn($url) => filled($url)),
            'client_service_settings' => $data['serviceSettings'],
            'client_plan_instructions' => array_filter($planInstructions, fn($instructions) => filled($instructions)),
        ];
        if (filled($data['webhookToken'] ?? null)) {
            $settings['client_n8n_token'] = $data['webhookToken'];
        }
        $workspace = AutomationWorkspace::techwave();

        DB::transaction(function () use ($workspace, $settings): void {
            $current = AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $current->integration_settings = $settings + ($current->integration_settings ?? []);
            $current->save();
        });
        $this->reset('webhookToken');
        $this->dispatch('toast', message: 'Client workflows saved.', type: 'success');
    }

    public function with(): array
    {
        return [
            'services' => self::SERVICES,
            'plansByService' => $this->plans()->groupBy('serviceOption.slug'),
            'hasSavedToken' => filled(AutomationWorkspace::techwave()->integration_settings['client_n8n_token'] ?? null),
        ];
    }
};
?>

<div class="mx-auto w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">Client Automation Setups</h1>
            <p class="mt-1 max-w-3xl text-body-md font-body-md text-secondary">
                Connect the shared n8n workflow and define how each client service and plan should respond.
            </p>
        </div>

        <button type="submit" form="client-automation-settings" wire:loading.attr="disabled" wire:target="saveWorkflows"
            class="inline-flex shrink-0 items-center justify-center gap-2 self-start rounded-lg bg-primary px-5 py-2.5 text-label-md font-label-md text-on-primary shadow-sm transition-opacity hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60">
            <span wire:loading.remove wire:target="saveWorkflows" class="material-symbols-outlined text-[20px]"
                aria-hidden="true">save</span>
            <span wire:loading.remove wire:target="saveWorkflows">Save workflows</span>
            <span wire:loading wire:target="saveWorkflows" class="inline-flex items-center gap-2">
                <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                Saving...
            </span>
        </button>
    </div>

    <form id="client-automation-settings" wire:submit="saveWorkflows" class="space-y-6">
        @php
            $fieldClass =
                'w-full rounded-lg border border-outline-variant bg-white px-4 py-2.5 text-body-md text-on-surface outline-none transition-all placeholder:text-secondary focus:border-primary focus:ring-2 focus:ring-primary/10';
            $labelClass = 'block font-label-md text-on-surface';
        @endphp

        <section aria-labelledby="client-connection-title"
            class="rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
            <h2 id="client-connection-title" class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">link</span>
                Connection settings
            </h2>
            <p class="mt-1 mb-6 text-body-sm font-body-sm text-secondary">
                These credentials connect every client setup to your n8n instance. Service-level webhooks override the
                default URL.
            </p>

            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                <div class="space-y-2">
                    <div class="flex items-center gap-2">
                        <label for="client-default-webhook" class="{{ $labelClass }}">
                            Default client webhook URL
                        </label>
                        <span class="group/help relative inline-flex">
                            <button type="button" aria-label="Help for Default client webhook URL"
                                aria-describedby="client-default-webhook-help"
                                class="inline-flex cursor-help rounded-full text-primary focus-visible:outline-2 focus-visible:outline-primary">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"
                                    aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M9 9.5a3 2.5 0 0 1 6 0c0 2-2 2-3 3.5" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </button>
                            <span id="client-default-webhook-help" role="tooltip"
                                class="pointer-events-none absolute left-1/2 top-full z-10 mt-2 w-56 -translate-x-1/2 rounded-lg bg-slate-900 px-3 py-2 text-xs font-normal text-white opacity-0 shadow-lg transition-opacity group-hover/help:opacity-100 group-focus-within/help:opacity-100">
                                Used when a service has no webhook override.
                            </span>
                        </span>
                    </div>
                    <input id="client-default-webhook" type="url" wire:model="defaultWebhookUrl"
                        placeholder="https://n8n.example.com/webhook/client-automation" class="{{ $fieldClass }}">
                    @error('defaultWebhookUrl')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <div class="flex items-center gap-2">
                        <label for="client-webhook-token" class="{{ $labelClass }}">
                            Client n8n bearer token
                        </label>
                        <span class="group/help relative inline-flex">
                            <button type="button" aria-label="Help for Client n8n bearer token"
                                aria-describedby="client-webhook-token-help"
                                class="inline-flex cursor-help rounded-full text-primary focus-visible:outline-2 focus-visible:outline-primary">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"
                                    aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M9 9.5a3 2.5 0 0 1 6 0c0 2-2 2-3 3.5" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </button>
                            <span id="client-webhook-token-help" role="tooltip"
                                class="pointer-events-none absolute left-1/2 top-full z-10 mt-2 w-56 -translate-x-1/2 rounded-lg bg-slate-900 px-3 py-2 text-xs font-normal text-white opacity-0 shadow-lg transition-opacity group-hover/help:opacity-100 group-focus-within/help:opacity-100">
                                {{ $hasSavedToken ? 'Token saved. Enter a new token to replace it.' : 'Enter the token without the Bearer prefix.' }}
                            </span>
                        </span>
                    </div>
                    <input id="client-webhook-token" type="password" wire:model="webhookToken"
                        autocomplete="new-password"
                        placeholder="{{ $hasSavedToken ? 'Enter a replacement token' : 'Paste the shared n8n token' }}"
                        class="{{ $fieldClass }}">
                    @error('webhookToken')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </section>

        @foreach ($services as $slug => $label)
            @php
                $plans = $plansByService->get($slug, collect());
                $hasErrors =
                    $errors->has('workflows.' . $slug) ||
                    $errors->has('serviceSettings.' . $slug . '.*') ||
                    $plans->contains(fn($plan) => $errors->has('planInstructions.' . $plan->id));
                $hasWebhookOverride = filled($workflows[$slug] ?? null);
                $hasInstructions =
                    filled(data_get($serviceSettings, $slug . '.behavior')) ||
                    filled(data_get($serviceSettings, $slug . '.reply_instructions'));
                $configuredPlans = $plans->filter(fn($plan) => filled($planInstructions[$plan->id] ?? null))->count();
            @endphp

            <details class="group rounded-xl border border-slate-200 bg-white shadow-sm"
                wire:key="workflow-{{ $slug }}" @if ($hasErrors) open @endif>
                <summary
                    class="flex cursor-pointer list-none items-center justify-between gap-4 rounded-xl p-6 text-h3 font-h2 text-on-surface hover:bg-slate-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary sm:px-8 [&::-webkit-details-marker]:hidden">
                    <span class="flex min-w-0 items-center gap-3">
                        <span
                            class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                stroke-linejoin="round" class="size-6" aria-hidden="true">
                                @switch($slug)
                                    @case('restaurant-automation')
                                        <path d="M10 11v5" />
                                        <path d="M14 11v5" />
                                        <path
                                            d="M6 12.65c0-.457-.316-.844-.727-1.041A4 4 0 0 1 7.52 4.034a1.53 1.53 0 0 0 1.367-.547 4 4 0 0 1 6.225 0 1.53 1.53 0 0 0 1.367.547 4 4 0 0 1 2.248 7.575c-.411.197-.727.584-.727 1.04V19a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2z" />
                                        <path d="M6 16h12" />
                                    @break

                                    @case('e-commerce-automation')
                                        <path d="m2.05 2.05 1.099-.028a1 1 0 0 1 1.008.815l2.69 14.347A1 1 0 0 0 7.83 18H18" />
                                        <path d="M4.563 5h16.435a1 1 0 0 1 .981 1.204l-1.026 6.226A2 2 0 0 1 18.962 14H6.25" />
                                        <circle cx="18" cy="20" r="2" />
                                        <circle cx="8" cy="20" r="2" />
                                    @break

                                    @case('garments-automation')
                                        <path d="M10 12h4" />
                                        <path d="M10 8h4" />
                                        <path d="M14 21v-3a2 2 0 0 0-4 0v3" />
                                        <path d="M6 10H4a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-2" />
                                        <path d="M6 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16" />
                                    @break
                                @endswitch
                            </svg>
                        </span>

                        <span class="flex min-w-0 flex-col">
                            <span class="truncate text-h3 font-h2 text-on-surface">{{ $label }}</span>
                            <span class="text-body-sm font-body-sm text-secondary">
                                {{ $hasWebhookOverride ? 'Custom webhook configured' : 'Using the default client webhook' }}
                                @if ($hasInstructions)
                                    &middot; Instructions saved
                                @endif
                                @if ($configuredPlans > 0)
                                    &middot; {{ $configuredPlans }} {{ str('plan')->plural($configuredPlans) }}
                                    instructed
                                @endif
                            </span>
                        </span>
                    </span>

                    <span class="flex shrink-0 items-center gap-3">
                        <span
                            class="hidden items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold sm:inline-flex @if ($hasWebhookOverride) bg-emerald-50 text-emerald-700 @else bg-slate-100 text-secondary @endif">
                            <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
                            {{ $hasWebhookOverride ? 'Custom' : 'Default' }}
                        </span>
                        <span
                            class="material-symbols-outlined text-secondary transition-transform group-open:rotate-180"
                            aria-hidden="true">expand_more</span>
                    </span>
                </summary>

                <div class="space-y-6 border-t border-slate-200 p-6 sm:p-8">
                    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                        @foreach ([
        'webhook' => ['Webhook override', 'Paste the n8n Production URL for this service. Leave it blank to use the default client webhook.'],
        'behavior' => ['Workflow instructions', 'Describe how this service should handle requests, such as what details to collect or when to hand off to staff. Your n8n workflow must read these instructions.'],
        'reply_instructions' => ['Reply instructions', 'Set the rules for customer-facing replies, such as tone, wording, and what to say when information is missing.'],
    ] as $key => [$fieldLabel, $help])
                            @php
                                $fieldId = 'workflow-' . $slug . '-' . $key;
                                $binding =
                                    $key === 'webhook' ? 'workflows.' . $slug : 'serviceSettings.' . $slug . '.' . $key;
                            @endphp

                            <div class="space-y-2 {{ $key === 'webhook' ? 'md:col-span-2' : '' }}">
                                <div class="flex items-center gap-2">
                                    <label for="{{ $fieldId }}"
                                        class="{{ $labelClass }}">{{ $fieldLabel }}</label>
                                    <span class="group/help relative inline-flex">
                                        <button type="button" aria-label="Help for {{ $fieldLabel }}"
                                            aria-describedby="{{ $fieldId }}-help"
                                            class="inline-flex cursor-help rounded-full text-primary focus-visible:outline-2 focus-visible:outline-primary">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                                viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                                stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                                class="size-[18px]" aria-hidden="true">
                                                <circle cx="12" cy="12" r="10" />
                                                <path d="M9 9.5a3 2.5 0 0 1 6 0c0 2-2 2-3 3.5" />
                                                <path d="M12 17h.01" />
                                            </svg>
                                        </button>
                                        <span id="{{ $fieldId }}-help" role="tooltip"
                                            class="pointer-events-none absolute left-1/2 top-full z-10 mt-2 w-56 -translate-x-1/2 rounded-lg bg-slate-900 px-3 py-2 text-xs font-normal text-white opacity-0 shadow-lg transition-opacity group-hover/help:opacity-100 group-focus-within/help:opacity-100">
                                            {{ $help }}
                                        </span>
                                    </span>
                                </div>

                                @if ($key === 'webhook')
                                    <input id="{{ $fieldId }}" type="url" wire:model="{{ $binding }}"
                                        placeholder="https://n8n.example.com/webhook/{{ $slug }}"
                                        class="{{ $fieldClass }}">
                                @else
                                    <textarea id="{{ $fieldId }}" wire:model="{{ $binding }}" rows="3" maxlength="8000"
                                        placeholder="{{ $key === 'behavior' ? 'Example: Collect the customer’s requirements before handing off to staff.' : 'Example: Use a friendly tone and ask one question if details are missing.' }}"
                                        class="{{ $fieldClass }}"></textarea>
                                @endif

                                @error($binding)
                                    <p class="text-sm text-red-500">{{ $message }}</p>
                                @enderror
                            </div>
                        @endforeach
                    </div>

                    @if ($plans->isNotEmpty())
                        <div>
                            <h3 class="text-label-md font-semibold text-on-surface">Plan instructions</h3>
                            <p class="mt-1 mb-4 text-body-sm font-body-sm text-secondary">
                                Describe what each plan includes and when the workflow should hand off to the team.
                            </p>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($plans as $plan)
                                    <div class="flex flex-col gap-2 rounded-xl border border-slate-200 bg-slate-50 p-4"
                                        wire:key="plan-instructions-{{ $plan->id }}">
                                        <label for="plan-instructions-{{ $plan->id }}"
                                            class="font-label-md text-on-surface">
                                            {{ $plan->name }}
                                        </label>
                                        <textarea id="plan-instructions-{{ $plan->id }}" wire:model="planInstructions.{{ $plan->id }}"
                                            rows="3" maxlength="8000" placeholder="Describe what this plan can do and when to hand off."
                                            class="{{ $fieldClass }} bg-white"></textarea>
                                        @error('planInstructions.' . $plan->id)
                                            <p class="text-sm text-red-500">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </details>
        @endforeach

        <div
            class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between">
            <p class="text-body-sm font-body-sm text-secondary">
                Changes apply to every customer automation using these services.
            </p>

            <button type="submit" wire:loading.attr="disabled" wire:target="saveWorkflows"
                class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-label-md font-label-md text-white shadow-sm transition-opacity hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60">
                <span wire:loading.remove wire:target="saveWorkflows" class="material-symbols-outlined text-[20px]"
                    aria-hidden="true">save</span>
                <span wire:loading.remove wire:target="saveWorkflows">Save workflows</span>
                <span wire:loading wire:target="saveWorkflows" class="inline-flex items-center gap-2">
                    <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                    Saving...
                </span>
            </button>
        </div>
    </form>
</div>
