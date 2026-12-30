<?php

use App\Models\ClientAutomationSetup;
use App\Models\AutomationWorkflowUsage;
use App\Models\AutomationWorkspace;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin-app')] #[Title('Customer Setups')] class extends Component {
    use WithPagination;

    public string $search = '';

    public string $status = 'all';

    public int $perPage = 15;

    public function boot(): void
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function setPaused(int $setupId, bool $paused): void
    {
        $setup = ClientAutomationSetup::query()->findOrFail($setupId);
        $setup->paused = $paused;
        $setup->save();
        $this->dispatch('toast', message: $paused ? 'Client automation paused.' : 'Client automation resumed.', type: 'success');
    }

    public function setups()
    {
        $search = trim($this->search);

        return ClientAutomationSetup::query()
            ->select(['id', 'order_id', 'paused', 'created_at'])
            ->with([
                'order' => fn($order) => $order
                    ->withMax(
                        [
                            'renewals as paid_renewal_end' => fn($renewals) => $renewals->where('payment_status', 'paid')->whereIn('status', ['active', 'pending']),
                        ],
                        'end_date',
                    )
                    ->withCasts(['paid_renewal_end' => 'date']),
                'order.user:id,name,email',
                'order.servicePlan:id,name,service_option_id',
                'order.servicePlan.serviceOption:id,card_title',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query
                        ->whereHas('order.user', function ($user) use ($search): void {
                            $user->where('name', 'like', '%' . $search . '%')->orWhere('email', 'like', '%' . $search . '%');
                        })
                        ->orWhereHas('order.servicePlan', function ($plan) use ($search): void {
                            $plan->where('name', 'like', '%' . $search . '%');
                        });

                    if (ctype_digit($search)) {
                        $query->orWhere('id', (int) $search);
                    }
                });
            })
            ->when($this->status !== 'all', fn($query) => $query->where('paused', $this->status === 'paused'))
            ->latest('id')
            ->paginate($this->perPage);
    }

    public function with(): array
    {
        $setups = $this->setups();
        $workspaces = AutomationWorkspace::whereIn('key', $setups->getCollection()->map(fn($setup) => 'client-setup-' . $setup->id))
            ->select(['id', 'key', 'openai_embedding_tokens', 'openai_embedding_cost_nanos', 'openai_embedding_unpriced_tokens'])
            ->selectSub(DB::table('automation_messages as m')->join('automation_conversations as c', 'c.id', '=', 'm.conversation_id')->join('automation_channels as ch', 'ch.id', '=', 'c.channel_id')->whereColumn('ch.workspace_id', 'automation_workspaces.id')->where('m.direction', 'outgoing')->whereNotNull('m.failure_reason')->latest('m.id')->limit(1)->select('m.failure_reason'), 'latest_issue')
            ->get()
            ->keyBy('key');

        $usage = AutomationWorkflowUsage::totalsByWorkspace($workspaces->pluck('id'));

        return [
            'usage' => $usage,
            'workspaces' => $workspaces,
            'setups' => $setups,
        ];
    }
};
?>

<div class="mx-auto w-full space-y-stack-lg">
    <!-- Header Section -->
    <div class="flex flex-col justify-between gap-4 md:flex-row md:items-center">
        <div>
            <h1 class="text-xl font-semibold text-on-surface md:text-h1 md:font-h1">
                Customer Setups
            </h1>

            <p class="text-xs font-body-md text-secondary md:text-body-md">
                Review client usage, view setup details, or pause previews and live replies.
            </p>
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div class="relative">
                <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-lg text-slate-400">
                    search
                </span>

                <input type="search" wire:model.live.debounce.400ms="search"
                    placeholder="Search customer, plan or setup ID..." aria-label="Search customer setups"
                    class="w-full rounded-lg border border-outline-variant bg-white py-2.5 pl-10 pr-4 text-label-md font-label-md text-on-surface transition-colors placeholder:text-secondary focus:border-primary focus:ring-2 focus:ring-primary/10 sm:w-72" />
            </div>

            <div class="relative">
                <select wire:model.live="status" aria-label="Filter by automation status"
                    class="w-full appearance-none rounded-lg border border-outline-variant bg-white px-4 py-2.5 pr-10 text-label-md font-label-md text-on-surface transition-colors hover:bg-surface-container-low focus:border-primary focus:ring-2 focus:ring-primary/10 sm:w-44">
                    <option value="all">All Status</option>
                    <option value="active">Active</option>
                    <option value="paused">Paused</option>
                </select>

                <span
                    class="material-symbols-outlined pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-lg text-slate-400">
                    expand_more
                </span>
            </div>
        </div>
    </div>

    <!-- Table Container -->
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50/50">
                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Setup
                        </th>

                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Customer
                        </th>

                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Plan
                        </th>

                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            AI usage
                        </th>

                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Expires at
                        </th>

                        <th class="px-6 py-4 text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Status
                        </th>

                        <th
                            class="px-6 py-4 text-right text-label-sm font-label-sm uppercase tracking-wider text-secondary">
                            Action
                        </th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100">
                    @forelse ($setups as $setup)
                        @php
                            $workspace = $workspaces->get('client-setup-' . $setup->id);
                            $workflowUsage = $usage->get($workspace?->id);
                            $customerName = $setup->order?->user?->name;
                            $customerEmail = $setup->order?->user?->email;
                            $planTitle = $setup->order?->servicePlan?->name ?: $setup->order?->plan_name;
                            $optionTitle = $setup->order?->servicePlan?->serviceOption?->card_title;
                            $endDate = $setup->order?->end_date;
                            $renewalEnd = $setup->order?->paid_renewal_end;
                            $expiresAt = ($endDate && $renewalEnd ? $endDate->max($renewalEnd) : $endDate)?->endOfDay();
                            $detailsUrl = route('admin.automation.customer-setups.show', $setup->id);
                        @endphp

                        <tr wire:key="setup-{{ $setup->id }}" class="transition-colors hover:bg-slate-50/80">
                            <td class="px-6 py-4">
                                <a href="{{ $detailsUrl }}" wire:navigate
                                    aria-label="View details for setup #{{ $setup->id }}"
                                    class="font-mono text-label-md font-label-md text-primary hover:underline">
                                    #{{ $setup->id }}
                                </a>

                                <span class="mt-1 block text-body-sm font-body-sm text-secondary">
                                    {{ $setup->created_at?->format('M d, Y') ?? 'Unavailable' }}
                                </span>
                            </td>

                            <td class="px-6 py-4">
                                <div class="flex flex-col">
                                    <span class="text-label-md font-label-md text-on-surface">
                                        {{ $customerName ?? 'Unavailable' }}
                                    </span>

                                    <span class="text-body-sm font-body-sm text-secondary">
                                        {{ $customerEmail ?? 'No email available' }}
                                    </span>
                                </div>
                            </td>

                            <td class="px-6 py-4">
                                <div class="flex flex-col">
                                    <span class="text-label-md font-label-md text-on-surface">
                                        {{ $planTitle ?? 'Unavailable' }}
                                    </span>
                                    @if (filled($optionTitle))
                                        <span class="text-body-sm font-body-sm text-secondary">
                                            {{ $optionTitle }}
                                        </span>
                                    @endif
                                </div>
                            </td>

                            <td class="px-6 py-4">
                                <span class="block text-sm text-on-surface">RAG ·
                                    {{ number_format($workspace?->openai_embedding_tokens ?? 0) }} tokens</span>
                                <span class="block text-xs text-secondary">Est. US$
                                    {{ number_format(($workspace?->openai_embedding_cost_nanos ?? 0) / 1_000_000_000, 6) }}</span>
                                @if ($workspace?->openai_embedding_unpriced_tokens)
                                    <span
                                        class="text-xs text-amber-700">{{ number_format($workspace->openai_embedding_unpriced_tokens) }}
                                        unpriced tokens excluded</span>
                                @endif
                                @if ($workflowUsage)
                                    <span class="mt-2 block text-sm text-on-surface">n8n ·
                                        {{ number_format($workflowUsage->tokens) }} tokens</span>
                                    @if ($workflowUsage->cost !== null)
                                        <span class="block text-xs text-secondary">Reported US$
                                            {{ number_format($workflowUsage->cost / 1_000_000_000, 6) }}</span>
                                    @endif
                                    @if ($workflowUsage->unpriced)
                                        <span class="block text-xs text-amber-700">{{ $workflowUsage->unpriced }}
                                            unpriced runs excluded</span>
                                    @endif
                                @else
                                    <span class="mt-2 block text-xs text-secondary">No n8n usage reported</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-6 py-4 text-sm">
                                @if ($expiresAt)
                                    <time datetime="{{ $expiresAt->toIso8601String() }}"
                                        title="{{ $expiresAt->timezoneName }}">
                                        <span
                                            class="block font-medium {{ $expiresAt->isPast() ? 'text-rose-700' : 'text-on-surface' }}">{{ $expiresAt->format('M d, Y') }}</span>
                                        <span class="text-xs text-secondary">{{ $expiresAt->format('h:i:s A') }}</span>
                                    </time>
                                @else
                                    <span class="text-secondary">{{ $setup->order ? 'No expiry' : '—' }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-4">
                                <span
                                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold @if ($setup->paused) bg-amber-50 text-amber-700 @else bg-emerald-50 text-emerald-700 @endif">
                                    <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
                                    {{ $setup->paused ? 'Paused' : 'Active' }}
                                </span>
                                @if ($workspace?->latest_issue)
                                    <p class="mt-1 max-w-56 text-xs text-rose-700">Last delivery issue ·
                                        {{ $workspace->latest_issue }}</p>
                                @endif
                            </td>

                            <td class="px-6 py-4 text-right">
                                <div x-data="{ open: false }" class="relative inline-block text-left"
                                    @keydown.escape.window="open = false">
                                    <button type="button" @click="open = !open" :aria-expanded="open"
                                        aria-label="Actions for setup #{{ $setup->id }}"
                                        class="inline-flex h-9 w-9 cursor-pointer items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-slate-100 hover:text-primary">
                                        <span class="material-symbols-outlined" aria-hidden="true">more_vert</span>
                                    </button>

                                    <div x-cloak x-show="open" @click.outside="open = false" x-transition
                                        @class([
                                            'absolute z-20 w-52 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg',
                                            'bottom-0 right-full mr-2' => $loop->count === 1,
                                            'bottom-full right-0 mb-2' => $loop->last && !$loop->first,
                                            'right-0 mt-2' => !$loop->last,
                                        ])>
                                        <a href="{{ $detailsUrl }}" wire:navigate @click="open = false"
                                            class="flex items-center gap-2 px-4 py-2.5 text-sm text-slate-700 transition hover:bg-slate-50">
                                            <span class="material-symbols-outlined text-[18px]"
                                                aria-hidden="true">visibility</span>
                                            View details
                                        </a>

                                        <button type="button"
                                            wire:click="setPaused({{ $setup->id }}, {{ $setup->paused ? 'false' : 'true' }})"
                                            wire:loading.attr="disabled" @click="open = false"
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-slate-700 transition hover:bg-slate-50 disabled:opacity-60">
                                            <span class="material-symbols-outlined text-[18px]"
                                                aria-hidden="true">{{ $setup->paused ? 'play_arrow' : 'pause' }}</span>
                                            {{ $setup->paused ? 'Resume automation' : 'Pause automation' }}
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-14 text-center">
                                <div class="mx-auto flex max-w-sm flex-col items-center">
                                    <div
                                        class="mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-slate-100 text-slate-500">
                                        <span class="material-symbols-outlined">settings_suggest</span>
                                    </div>

                                    <h3 class="text-base font-semibold text-on-surface">
                                        No customer setups found
                                    </h3>

                                    <p class="mt-1 text-sm text-secondary">
                                        Setups appear here after a customer saves their automation details.
                                    </p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <div
            class="flex flex-col gap-4 border-t border-slate-100 bg-slate-50/30 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <span class="text-body-sm font-body-sm text-secondary">
                    Per page
                </span>

                <select wire:model.live="perPage"
                    class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-600 focus:border-primary focus:ring-primary/10">
                    <option value="10">10</option>
                    <option value="15">15</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </div>

            <div>
                {{ $setups->links() }}
            </div>
        </div>
    </div>
</div>
