<?php

use App\Models\ClientAutomationSetup;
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
        $this->dispatch('toast', message: $paused ? 'Client test runs paused.' : 'Client test runs resumed.', type: 'success');
    }

    public function setups()
    {
        $search = trim($this->search);

        return ClientAutomationSetup::query()
            ->select(['id', 'order_id', 'paused', 'created_at'])
            ->with(['order.user:id,name,email', 'order.servicePlan:id,name,service_option_id', 'order.servicePlan.serviceOption:id,slug,card_title'])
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
        return [
            'setups' => $this->setups(),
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
                Review each customer's saved automation setup and control test runs.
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
                <select wire:model.live="status" aria-label="Filter by test run status"
                    class="w-full appearance-none rounded-lg border border-outline-variant bg-white px-4 py-2.5 pr-10 text-label-md font-label-md text-on-surface transition-colors hover:bg-surface-container-low focus:border-primary focus:ring-2 focus:ring-primary/10 sm:w-44">
                    <option value="all">All Status</option>
                    <option value="unpaused">Unpaused</option>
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
                            Test Runs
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
                            $customerName = $setup->order?->user?->name;
                            $customerEmail = $setup->order?->user?->email;
                            $optionTitle = $setup->order?->servicePlan?->serviceOption?->card_title;
                            $planTitle = $setup->order?->invoiceItemTitle() ?? $optionTitle;
                        @endphp

                        <tr wire:key="setup-{{ $setup->id }}" class="transition-colors hover:bg-slate-50/80">
                            <td class="px-6 py-4">
                                <span class="font-mono text-label-md font-label-md text-on-surface">
                                    #{{ $setup->id }}
                                </span>

                                <span class="mt-1 block text-body-sm font-body-sm text-secondary">
                                    {{ $setup->created_at?->format('M d, Y') ?? 'Unavailable' }}
                                </span>
                            </td>

                            <td class="px-6 py-4">
                                <div class="flex items-center gap-3">
                                    <div class="h-10 w-10 overflow-hidden rounded-full bg-slate-100">
                                        <div
                                            class="flex h-full w-full items-center justify-center bg-primary/10 text-sm font-bold uppercase text-primary">
                                            {{ str($customerName ?? 'U')->substr(0, 1) }}
                                        </div>
                                    </div>

                                    <div class="flex flex-col">
                                        <span class="text-label-md font-label-md text-on-surface">
                                            {{ $customerName ?? 'Unavailable' }}
                                        </span>

                                        <span class="text-body-sm font-body-sm text-secondary">
                                            {{ $customerEmail ?? 'No email available' }}
                                        </span>
                                    </div>
                                </div>
                            </td>

                            <td class="px-6 py-4">
                                <span class="text-label-md font-label-md text-on-surface">
                                    {{ $planTitle ?? 'Unavailable' }}
                                </span>

                                @if ($optionTitle)
                                    <span class="mt-1 block text-body-sm font-body-sm text-secondary">
                                        {{ $optionTitle }}
                                    </span>
                                @endif
                            </td>

                            <td class="px-6 py-4">
                                <span
                                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold @if ($setup->paused) bg-amber-50 text-amber-700 @else bg-emerald-50 text-emerald-700 @endif">
                                    <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
                                    {{ $setup->paused ? 'Paused' : 'Unpaused' }}
                                </span>
                            </td>

                            <td class="px-6 py-4 text-right">
                                <div x-data="{ open: false }" class="relative inline-block text-left">
                                    <button type="button" @click="open = !open" aria-label="Customer setup actions"
                                        :aria-expanded="open" @keydown.escape.window="open = false"
                                        class="text-slate-400 transition-colors hover:text-primary">
                                        <span class="material-symbols-outlined">more_vert</span>
                                    </button>

                                    <div x-cloak x-show="open" @click.outside="open = false" x-transition
                                        class="absolute right-0 z-20 mt-2 w-48 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg">
                                        <button type="button"
                                            wire:click="setPaused({{ $setup->id }}, {{ $setup->paused ? 'false' : 'true' }})"
                                            wire:loading.attr="disabled" @click="open = false"
                                            class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-slate-700 transition hover:bg-slate-50 disabled:opacity-60">
                                            <span class="material-symbols-outlined text-[18px] text-primary"
                                                aria-hidden="true">{{ $setup->paused ? 'play_arrow' : 'pause' }}</span>
                                            {{ $setup->paused ? 'Resume test runs' : 'Pause test runs' }}
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-14 text-center">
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
