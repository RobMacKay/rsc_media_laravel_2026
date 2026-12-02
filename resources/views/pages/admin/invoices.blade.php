<?php

use App\Actions\Billing\RaiseInvoice;
use App\Actions\Clients\CreateClient;
use App\Actions\Billing\RaisePlanInvoices;
use App\Enums\BillingMode;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\QuoteResponse;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Project;
use App\Models\StudioSetting;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Carbon\CarbonInterface;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new
#[Layout('layouts::rsc.admin')]
#[Title('Invoices')]
class extends Component {
    #[Url(as: 'filter', except: 'all')]
    public string $filter = 'all';

    public bool $formOpen = false;

    /** Whether the panel is showing the new client form rather than the invoice. */
    public bool $addingClient = false;

    public string $newBusiness = '';

    public string $newContactName = '';

    public string $newContactEmail = '';

    public string $newJobTitle = '';

    public ?string $raisedNumber = null;

    public string $type = 'deposit';

    public ?int $teamId = null;

    public ?int $projectId = null;

    public int $amount = 1000;

    public string $note = '';

    /**
     * Get the studio's defaults, which supply VAT and payment terms.
     */
    #[Computed]
    public function settings(): StudioSetting
    {
        return StudioSetting::current();
    }

    /**
     * Get every invoice raised by the studio.
     *
     * @return Collection<int, Invoice>
     */
    #[Computed]
    public function allInvoices(): Collection
    {
        return Invoice::query()->with(['team', 'project', 'attachments'])->latest('issued_on')->get();
    }

    /**
     * Get the invoices matching the selected status filter.
     *
     * @return Collection<int, Invoice>
     */
    #[Computed]
    public function invoices(): Collection
    {
        return $this->filter === 'all'
            ? $this->allInvoices
            : $this->allInvoices->where('status', InvoiceStatus::from($this->filter))->values();
    }

    /**
     * Get the money tiles across the top of the screen.
     *
     * @return array<int, array{label: string, note: string, value: string, sub: string, colour: string, noteColour: string, line: string}>
     */
    #[Computed]
    public function money(): array
    {
        // Derived, not the stored status: an invoice that went past its date
        // an hour ago should show here without waiting for the nightly run.
        $overdue = $this->allInvoices->filter(fn (Invoice $i) => $i->isOverdue());
        $sent = $this->allInvoices->filter(fn (Invoice $i) => $i->status->isOutstanding() && ! $i->isOverdue());
        $draft = $this->allInvoices->where('status', InvoiceStatus::Draft);
        $paid = $this->allInvoices->where('status', InvoiceStatus::Paid);

        $sum = fn (Collection $rows) => Money::total($rows, fn (Invoice $i) => $i->total(), fn (Invoice $i) => $i->currency);

        return [
            [
                'label' => 'overdue', 'note' => $overdue->isNotEmpty() ? 'chase' : 'clear',
                'value' => $sum($overdue), 'sub' => trans_choice('{0}Nothing late|{1}1 invoice past its date|[2,*]:count invoices past their date', $overdue->count(), ['count' => $overdue->count()]),
                'colour' => 'var(--rsc-warm)', 'noteColour' => 'var(--rsc-warm)',
                'line' => $overdue->isNotEmpty() ? 'color-mix(in srgb, var(--rsc-warm) 45%, transparent)' : 'var(--rsc-line)',
            ],
            [
                'label' => 'awaiting_payment', 'note' => 'sent', 'value' => $sum($sent),
                'sub' => trans_choice('{0}Nothing outstanding|{1}1 invoice with the client|[2,*]:count invoices with clients', $sent->count(), ['count' => $sent->count()]),
                'colour' => 'var(--rsc-text)', 'noteColour' => 'var(--rsc-muted)', 'line' => 'var(--rsc-line)',
            ],
            [
                'label' => 'in_draft', 'note' => 'unsent', 'value' => $sum($draft),
                'sub' => trans_choice('{0}Nothing waiting|{1}1 invoice to send|[2,*]:count invoices to send', $draft->count(), ['count' => $draft->count()]),
                'colour' => 'var(--rsc-text)', 'noteColour' => 'var(--rsc-muted)', 'line' => 'var(--rsc-line)',
            ],
            [
                'label' => 'paid_this_year', 'note' => now()->format('Y'), 'value' => $sum($paid->filter(fn (Invoice $i) => $i->issued_on->isCurrentYear())),
                'sub' => __('Settled and banked'), 'colour' => 'var(--rsc-accent)', 'noteColour' => 'var(--rsc-muted)', 'line' => 'var(--rsc-line)',
            ],
        ];
    }

    /**
     * Get what has been collected this month against what was invoiced.
     *
     * @return array{taken: string, expected: string, percent: float}
     */
    #[Computed]
    public function collected(): array
    {
        $thisMonth = $this->allInvoices->filter(fn (Invoice $i) => $i->issued_on->isSameMonth(now()));

        $expected = $thisMonth->sum(fn (Invoice $i) => $i->total());
        $taken = $thisMonth->where('status', InvoiceStatus::Paid)->sum(fn (Invoice $i) => $i->total());

        return [
            'taken' => Money::total($thisMonth->where('status', InvoiceStatus::Paid), fn (Invoice $i) => $i->total(), fn (Invoice $i) => $i->currency),
            'expected' => Money::total($thisMonth, fn (Invoice $i) => $i->total(), fn (Invoice $i) => $i->currency),
            'percent' => $expected > 0 ? min(100, $taken / $expected * 100) : 0,
        ];
    }

    /**
     * Get the last six months of settled invoices, for the bar chart.
     *
     * @return array<int, array{label: string, height: string, fill: string}>
     *
     * The bars are relative heights with no figures on them, so amounts in
     * different currencies are added together as plain numbers. The studio
     * holds no exchange rates, and inventing one to draw a bar would be worse
     * than the small distortion.
     */
    #[Computed]
    public function months(): array
    {
        $months = collect(range(5, 0))->map(fn (int $back) => now()->subMonths($back)->startOfMonth());

        $totals = $months->map(fn (CarbonInterface $month) => $this->allInvoices
            ->filter(fn (Invoice $i) => $i->status === InvoiceStatus::Paid && $i->issued_on->isSameMonth($month))
            ->sum(fn (Invoice $i) => $i->total()));

        $peak = max($totals->max() ?: 1, 1);

        return $months->map(fn (CarbonInterface $month, int $index) => [
            'label' => str($month->format('M'))->lower()->toString(),
            'height' => max(4, round($totals[$index] / $peak * 100)).'%',
            'fill' => $month->isSameMonth(now()) ? 'var(--rsc-accent)' : 'color-mix(in srgb, var(--rsc-accent) 32%, transparent)',
        ])->all();
    }

    /**
     * Get the recurring monthly revenue from clients on a plan.
     *
     * @return array{total: string, clients: int, mix: array<int, array{name: string, count: int, total: string}>}
     */
    #[Computed]
    public function recurring(): array
    {
        $plans = Plan::query()->offered()->with('teams')->get();
        $onAPlan = $plans->flatMap(fn (Plan $plan) => $plan->teams);

        return [
            'total' => Money::total($onAPlan, fn (Team $team) => $team->plan->price, fn (Team $team) => $team->currency),
            'clients' => $onAPlan->count(),
            'mix' => $plans->map(fn (Plan $plan) => [
                'name' => $plan->name,
                'count' => $plan->teams->count(),
                'total' => Money::total($plan->teams, fn (Team $team) => $plan->price, fn (Team $team) => $team->currency),
            ])->all(),
        ];
    }

    /**
     * Get the clients an invoice can be raised against.
     *
     * @return Collection<int, Team>
     */
    #[Computed]
    public function clients(): Collection
    {
        return Team::query()->where('is_personal', false)->orderBy('name')->get();
    }

    /**
     * Get the jobs belonging to the client selected in the form.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function jobs(): Collection
    {
        return $this->teamId
            ? Project::query()->where('team_id', $this->teamId)->orderBy('title')->get()
            : new Collection;
    }

    /**
     * Reset the job selection whenever the client changes.
     */
    public function updatedTeamId(): void
    {
        $this->projectId = null;
        unset($this->jobs);
    }

    /**
     * Open or close the new invoice form.
     */
    public function toggleForm(): void
    {
        $this->formOpen = ! $this->formOpen;
        $this->addingClient = false;
        $this->raisedNumber = null;
        $this->teamId ??= $this->clients->first()?->id;
    }

    /**
     * Close the form and clear the confirmation.
     */
    public function closeForm(): void
    {
        $this->formOpen = false;
        $this->raisedNumber = null;
    }

    /**
     * Get the projects with an agreed price that is not fully invoiced.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projectsToBill(): Collection
    {
        return Project::query()
            ->with('team')
            ->whereNotNull('agreed_value')
            ->get()
            ->filter(fn (Project $project) => $project->balanceToInvoice() > 0)
            ->sortByDesc(fn (Project $project) => $project->percent)
            ->values();
    }

    /**
     * Get the chargeable tickets the client approved that have not been billed.
     *
     * @return Collection<int, Ticket>
     */
    #[Computed]
    public function ticketsToBill(): Collection
    {
        return Ticket::query()
            ->with(['team', 'project', 'invoice'])
            ->where('billing_mode', BillingMode::Chargeable)
            ->where('quote_response', QuoteResponse::Approved)
            ->get()
            ->filter(fn (Ticket $ticket) => $ticket->isReadyToInvoice())
            ->values();
    }

    /**
     * Get the clients still owing this month's plan invoice.
     *
     * @return Collection<int, Team>
     */
    #[Computed]
    public function plansToBill(): Collection
    {
        return $this->planRaiser()->due();
    }

    /**
     * Raise one client's plan invoice ahead of the scheduled run.
     */
    public function raisePlan(int $teamId): void
    {
        $team = Team::findOrFail($teamId);

        $invoice = $this->planRaiser()->raiseFor($team);

        abort_unless($invoice, 422);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: __('Raised :number for :client.', [
            'number' => $invoice->number,
            'client' => $team->name,
        ]));
    }

    /**
     * Raise every outstanding plan invoice for this month at once.
     */
    public function raiseAllPlans(): void
    {
        $raised = $this->planRaiser()->handle();

        abort_if($raised->isEmpty(), 422);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: trans_choice(
            '{1}Raised one plan invoice.|[2,*]Raised :count plan invoices.',
            $raised->count(),
            ['count' => $raised->count()],
        ));
    }

    /**
     * Raise the balance owed on a project.
     */
    public function raiseFinal(int $projectId): void
    {
        $project = Project::findOrFail($projectId);

        abort_if($project->balanceToInvoice() <= 0, 422);

        $invoice = $this->raiser()->final($project);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: __('Raised :number for :amount.', [
            'number' => $invoice->number,
            'amount' => $invoice->money($invoice->amount),
        ]));
    }

    /**
     * Raise the invoice for an approved chargeable ticket.
     */
    public function raiseForTicket(int $ticketId): void
    {
        $ticket = Ticket::findOrFail($ticketId);

        abort_unless($ticket->isReadyToInvoice(), 422);

        $invoice = $this->raiser()->forTicket($ticket);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: __('Raised :number for :amount.', [
            'number' => $invoice->number,
            'amount' => $invoice->money($invoice->amount),
        ]));
    }

    /**
     * Get the action that creates invoices, so numbering, VAT and terms are
     * worked out the same way wherever an invoice comes from.
     */
    private function raiser(): RaiseInvoice
    {
        return new RaiseInvoice($this->settings);
    }

    /**
     * Get the action behind both the button and the scheduled monthly run.
     */
    private function planRaiser(): RaisePlanInvoices
    {
        return new RaisePlanInvoices($this->settings);
    }

    /**
     * Drop the cached billing figures after raising something.
     */
    private function refreshBilling(): void
    {
        unset(
            $this->allInvoices, $this->invoices, $this->money,
            $this->collected, $this->months,
            $this->projectsToBill, $this->ticketsToBill, $this->plansToBill,
        );
    }

    /**
     * Mark an invoice as settled.
     */
    public function markPaid(int $invoiceId): void
    {
        Invoice::findOrFail($invoiceId)->update([
            'status' => InvoiceStatus::Paid,
            'paid_at' => now(),
        ]);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: __('Marked as paid.'));
    }

    /**
     * Silence or resume the automatic reminders on one invoice.
     */
    public function toggleReminders(int $invoiceId): void
    {
        $invoice = Invoice::findOrFail($invoiceId);

        $invoice->update([
            'reminders_paused_at' => $invoice->reminders_paused_at ? null : now(),
        ]);

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: $invoice->reminders_paused_at
            ? __('Reminders paused on :number.', ['number' => $invoice->number])
            : __('Reminders back on for :number.', ['number' => $invoice->number]));
    }

    /**
     * Open the panel for a new invoice.
     */
    public function openForm(): void
    {
        $this->formOpen = true;
        $this->addingClient = false;
        $this->raisedNumber = null;
        $this->resetValidation();
    }

    /**
     * Swap the panel between raising an invoice and opening a client account.
     */
    public function toggleAddClient(): void
    {
        $this->addingClient = ! $this->addingClient;
        $this->reset('newBusiness', 'newContactName', 'newContactEmail', 'newJobTitle');
        $this->resetValidation();
    }

    /**
     * Open a client account, and select it for the invoice being raised.
     */
    public function createClient(): void
    {
        $validated = $this->validate([
            'newBusiness' => ['required', 'string', 'max:255'],
            'newContactName' => ['required', 'string', 'max:255'],
            'newContactEmail' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'newJobTitle' => ['nullable', 'string', 'max:255'],
        ]);

        $team = app(CreateClient::class)->handle(
            business: $validated['newBusiness'],
            contactName: $validated['newContactName'],
            contactEmail: $validated['newContactEmail'],
            jobTitle: $validated['newJobTitle'] ?: null,
            createdBy: Auth::user(),
        );

        $this->teamId = $team->id;
        $this->addingClient = false;
        $this->reset('newBusiness', 'newContactName', 'newContactEmail', 'newJobTitle');

        unset($this->clients);

        Flux::toast(variant: 'success', text: __(':business is set up. :name has been emailed to set a password.', [
            'business' => $team->name,
            'name' => $validated['newContactName'],
        ]));
    }

    /**
     * Raise a one-off invoice against a client.
     */
    public function save(): void
    {
        $validated = $this->validate([
            'type' => ['required', Rule::enum(InvoiceType::class)],
            'teamId' => ['required', 'exists:teams,id'],
            'projectId' => ['nullable', 'exists:projects,id'],
            'amount' => ['required', 'numeric', 'min:0.01', 'decimal:0,2'],
            'note' => ['required', 'string', 'max:2000'],
        ]);

        $team = Team::findOrFail($validated['teamId']);

        $invoice = $this->raiser()->handle(
            team: $team,
            type: InvoiceType::from($validated['type']),
            note: $validated['note'],
            amount: $validated['amount'],
            project: $validated['projectId'] ? Project::find($validated['projectId']) : null,
        );

        $this->reset('note');
        $this->raisedNumber = $invoice->number;

        $this->refreshBilling();

        Flux::toast(variant: 'success', text: __('Invoice :number raised.', ['number' => $invoice->number]));
    }
}; ?>

@php
    $currency = $this->clients->firstWhere('id', $teamId)?->currency ?? \App\Enums\Currency::Base;
@endphp

<div x-data="{ formOpen: @js($formOpen) }">
    <div class="mb-[clamp(20px,2.4vw,30px)] flex flex-wrap items-end justify-between gap-5">
        <div>
            <x-rsc.kicker class="mb-2.5">{{ str(now()->format('F_Y'))->lower() }}</x-rsc.kicker>
            <x-rsc.heading class="!text-[clamp(28px,4vw,46px)]">{{ __('Invoices') }}</x-rsc.heading>
        </div>

        <x-rsc.button x-on:click="formOpen = true" wire:click="openForm" class="px-[26px] py-3.5">
            {{ __('New invoice') }}
        </x-rsc.button>
    </div>

    <div class="mb-[clamp(12px,1.4vw,18px)] grid gap-[clamp(12px,1.4vw,18px)] [grid-template-columns:repeat(auto-fit,minmax(210px,1fr))]">
        @foreach ($this->money as $tile)
            <div class="rounded-[18px] border bg-panel px-[22px] py-5" style="border-color: {{ $tile['line'] }}">
                <div class="mb-3 flex justify-between gap-2.5 font-mono text-[11px] tracking-[0.08em] text-muted">
                    <span>{{ $tile['label'] }}</span>
                    <span style="color: {{ $tile['noteColour'] }}">{{ $tile['note'] }}</span>
                </div>
                <div class="font-display text-[clamp(24px,2.8vw,34px)] font-extrabold leading-none tracking-[-0.035em]" style="color: {{ $tile['colour'] }}">{{ $tile['value'] }}</div>
                <div class="mt-1.5 text-[13px] text-muted">{{ $tile['sub'] }}</div>
            </div>
        @endforeach
    </div>

    <div class="mb-[clamp(12px,1.4vw,18px)] grid gap-[clamp(12px,1.4vw,18px)] [grid-template-columns:repeat(auto-fit,minmax(300px,1fr))]">
        <x-rsc.panel>
            <div class="mb-[18px] flex items-center justify-between font-mono text-[11px] tracking-[0.08em] text-muted">
                <span>collected_this_month</span>
                <span>{{ round($this->collected['percent']) }}%</span>
            </div>
            <div class="flex items-baseline gap-2.5">
                <span class="font-display text-[clamp(28px,3.2vw,40px)] font-extrabold leading-none tracking-[-0.035em]">{{ $this->collected['taken'] }}</span>
                <span class="text-[13px] text-muted">{{ __('of :total expected', ['total' => $this->collected['expected']]) }}</span>
            </div>
            <x-rsc.meter :percent="$this->collected['percent']" class="mt-4" />

            {{-- The bar row keeps a fixed height so each bar's percentage has something to resolve against. --}}
            <div class="mt-6">
                <div class="flex h-[70px] items-end gap-2">
                    @foreach ($this->months as $month)
                        <span class="flex-1 rounded-t-[5px]" style="height: {{ $month['height'] }}; background: {{ $month['fill'] }}"></span>
                    @endforeach
                </div>
                <div class="mt-2 flex gap-2">
                    @foreach ($this->months as $month)
                        <span class="flex-1 text-center font-mono text-[10px] text-muted">{{ $month['label'] }}</span>
                    @endforeach
                </div>
            </div>
        </x-rsc.panel>

        <x-rsc.panel>
            <div class="mb-[18px] font-mono text-[11px] tracking-[0.08em] text-muted">recurring_from_plans</div>
            <div class="flex items-baseline gap-2.5">
                <span class="font-display text-[clamp(28px,3.2vw,40px)] font-extrabold leading-none tracking-[-0.035em]">{{ $this->recurring['total'] }}</span>
                <span class="text-[13px] text-muted">{{ __('a month across :count clients', ['count' => $this->recurring['clients']]) }}</span>
            </div>

            <div class="mt-[18px] flex flex-col gap-0.5">
                @foreach ($this->recurring['mix'] as $row)
                    <div class="grid grid-cols-[1fr_auto_auto] items-center gap-3.5 border-t border-line py-3">
                        <span class="font-display text-[15px] font-bold">{{ $row['name'] }}</span>
                        <span class="font-mono text-[11px] text-muted">{{ trans_choice('{0}no clients|{1}1 client|[2,*]:count clients', $row['count'], ['count' => $row['count']]) }}</span>
                        <span class="font-mono text-xs">{{ $row['total'] }}</span>
                    </div>
                @endforeach
            </div>

            <div class="mt-4 border-t border-line pt-3.5 font-mono text-[11px] text-muted">
                {{ __('// plan invoices go out automatically on the 1st, or send them early above') }}
            </div>
        </x-rsc.panel>
    </div>

    @if ($this->projectsToBill->isNotEmpty() || $this->ticketsToBill->isNotEmpty() || $this->plansToBill->isNotEmpty())
        <x-rsc.panel class="mb-[clamp(12px,1.4vw,18px)]">
            <div class="mb-4 flex flex-wrap items-center gap-3 font-mono text-[11px] tracking-[0.08em] text-muted">
                <span>ready_to_invoice</span>
                <span class="ms-auto text-[13px] normal-case tracking-normal">
                    {{ __('Work that is agreed and not yet billed.') }}
                </span>
            </div>

            @if ($this->plansToBill->isNotEmpty())
                <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-2xl border border-line px-[18px] py-3.5">
                    <div class="min-w-0">
                        <div class="font-display text-[15px] font-bold">
                            {{ trans_choice(
                                '{1}One plan invoice for :month|[2,*]:count plan invoices for :month',
                                $this->plansToBill->count(),
                                ['count' => $this->plansToBill->count(), 'month' => now()->format('F')],
                            ) }}
                        </div>
                        <div class="mt-0.5 text-[13px] text-muted">
                            {{ __('These go out on their own on the 1st. Raise them now if you would rather not wait.') }}
                        </div>
                    </div>

                    <x-rsc.button wire:click="raiseAllPlans"
                                  wire:confirm="{{ __('Raise all :count plan invoices now?', ['count' => $this->plansToBill->count()]) }}"
                                  class="ms-auto !px-5 !py-2.5 !text-sm">
                        {{ __('Send them now') }}
                    </x-rsc.button>
                </div>
            @endif

            <div class="flex flex-col">
                @foreach ($this->plansToBill as $team)
                    <div class="grid grid-cols-[1fr_auto] items-center gap-x-5 gap-y-2 border-t border-line py-3.5"
                         wire:key="bill-plan-{{ $team->id }}">
                        <div class="min-w-0">
                            <div class="mb-1 font-mono text-[11px] text-muted">
                                {{ __('plan') }} · {{ $team->name }} · {{ str(now()->format('F'))->lower() }}
                            </div>
                            <div class="font-display text-base font-bold tracking-[-0.015em]">{{ $team->plan->name }}</div>
                            <div class="mt-1 text-[13px] text-muted">
                                {{ __('Monthly retainer · :terms day terms', [
                                    'terms' => $team->effectivePaymentTerms($this->settings),
                                ]) }}
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <div class="text-end">
                                <div class="font-display text-[19px] font-bold tracking-[-0.02em]">{{ $team->money($team->plan->price) }}</div>
                                <div class="font-mono text-[10px] text-muted">{{ __('a month') }}</div>
                            </div>
                            <x-rsc.button variant="outline" wire:click="raisePlan({{ $team->id }})" class="!px-5 !py-2.5 !text-sm">
                                {{ __('Raise') }}
                            </x-rsc.button>
                        </div>
                    </div>
                @endforeach

                @foreach ($this->projectsToBill as $project)
                    <div class="grid grid-cols-[1fr_auto] items-center gap-x-5 gap-y-2 border-t border-line py-3.5"
                         wire:key="bill-project-{{ $project->id }}">
                        <div class="min-w-0">
                            <div class="mb-1 font-mono text-[11px] text-muted">
                                {{ $project->reference ?? 'project' }} · {{ $project->team->name }} ·
                                {{ __(':percent% complete', ['percent' => $project->percent]) }}
                            </div>
                            <div class="font-display text-base font-bold tracking-[-0.015em]">{{ $project->title }}</div>
                            <div class="mt-1 text-[13px] text-muted">
                                {{ __('Agreed :agreed, invoiced :invoiced', [
                                    'agreed' => $project->team->money($project->agreed_value),
                                    'invoiced' => $project->team->money($project->contractInvoiced()),
                                ]) }}
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <div class="text-end">
                                <div class="font-display text-[19px] font-bold tracking-[-0.02em]">{{ $project->team->money($project->balanceToInvoice()) }}</div>
                                <div class="font-mono text-[10px] text-muted">{{ __('balance') }}</div>
                            </div>
                            <x-rsc.button wire:click="raiseFinal({{ $project->id }})"
                                          wire:confirm="{{ __('Raise the final invoice for :title?', ['title' => $project->title]) }}"
                                          class="!px-5 !py-2.5 !text-sm">
                                {{ __('Raise final') }}
                            </x-rsc.button>
                        </div>
                    </div>
                @endforeach

                @foreach ($this->ticketsToBill as $ticket)
                    <div class="grid grid-cols-[1fr_auto] items-center gap-x-5 gap-y-2 border-t border-line py-3.5"
                         wire:key="bill-ticket-{{ $ticket->id }}">
                        <div class="min-w-0">
                            <div class="mb-1 font-mono text-[11px] text-muted">
                                {{ $ticket->reference }} · {{ $ticket->team->name }} · {{ str($ticket->status->label())->lower() }}
                            </div>
                            <div class="font-display text-base font-bold tracking-[-0.015em]">{{ $ticket->title }}</div>
                            <div class="mt-1 text-[13px] text-muted">
                                {{ __(':hours hours at :rate, approved :when', [
                                    'hours' => rtrim(rtrim(number_format((float) $ticket->quoted_hours, 2), '0'), '.'),
                                    'rate' => $ticket->team->money((int) $ticket->quoted_rate),
                                    'when' => shown($ticket->quote_responded_at)?->format('j M') ?? '—',
                                ]) }}
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <div class="text-end">
                                <div class="font-display text-[19px] font-bold tracking-[-0.02em]">{{ $ticket->team->money($ticket->quoteTotal()) }}</div>
                                <div class="font-mono text-[10px] text-muted">{{ __('quoted') }}</div>
                            </div>
                            <x-rsc.button wire:click="raiseForTicket({{ $ticket->id }})"
                                          wire:confirm="{{ __('Raise the invoice for :reference?', ['reference' => $ticket->reference]) }}"
                                          class="!px-5 !py-2.5 !text-sm">
                                {{ __('Raise invoice') }}
                            </x-rsc.button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-rsc.panel>
    @endif

    <div class="mb-[18px] flex flex-wrap gap-2">
        <x-rsc.chip wire:click="$set('filter', 'all')" :active="$filter === 'all'">All</x-rsc.chip>
        @foreach (\App\Enums\InvoiceStatus::cases() as $status)
            <x-rsc.chip wire:click="$set('filter', '{{ $status->value }}')" :active="$filter === $status->value">{{ $status->label() }}</x-rsc.chip>
        @endforeach
    </div>

    <div class="overflow-hidden rounded-[20px] border border-line bg-panel">
        <div class="overflow-x-auto [overscroll-behavior-x:contain]">
            <div class="min-w-[820px]">
                <div class="grid grid-cols-[110px_1fr_150px_120px_110px_120px] gap-4 border-b border-line px-[22px] py-3.5 font-mono text-[11px] tracking-[0.08em] text-muted">
                    <span>number</span><span>client</span><span>type</span><span>due</span><span>total</span><span>status</span>
                </div>

                @forelse ($this->invoices as $invoice)
                    <div class="grid grid-cols-[110px_1fr_150px_120px_110px_120px] items-center gap-x-4 gap-y-2 border-b border-line px-[22px] py-4" wire:key="invoice-{{ $invoice->id }}">
                        <span class="flex flex-col items-start gap-1">
                            <span class="font-mono text-xs text-muted">{{ $invoice->number }}</span>
                            {{-- A record is the agency's document, not ours, so it offers
                                 the filed remittance rather than an RSC-branded PDF. --}}
                            @if (! $invoice->record_only)
                                <a href="{{ route('admin.invoices.pdf', $invoice) }}" class="font-mono text-[10px] text-brand underline-offset-4 hover:underline">{{ __('download pdf') }}</a>
                            @else
                                @foreach ($invoice->attachments as $attachment)
                                    <a href="{{ route('attachments.download', $attachment) }}" class="font-mono text-[10px] text-brand underline-offset-4 hover:underline">{{ __('remittance') }}</a>
                                @endforeach
                            @endif
                        </span>
                        <span>
                            <span class="block font-display text-[15px] font-bold tracking-[-0.015em]">{{ $invoice->team->name }}</span>
                            <span class="mt-[3px] block text-xs text-muted">{{ $invoice->note }}</span>
                            @if ($invoice->external_reference)
                                <span class="mt-[3px] block font-mono text-[10px] text-muted">{{ __('their ref :ref', ['ref' => $invoice->external_reference]) }}</span>
                            @endif
                            @if ($invoice->remindersExhausted())
                                <span class="mt-1 block font-mono text-[10px] text-warm">{{ __('reminders finished — worth a call') }}</span>
                            @elseif ($invoice->reminder_stage)
                                <span class="mt-1 block font-mono text-[10px] text-muted">{{ __('last chased :when', ['when' => $invoice->last_reminded_at?->diffForHumans()]) }}</span>
                            @endif
                        </span>
                        <span class="font-mono text-[11px] {{ $invoice->type === \App\Enums\InvoiceType::Plan ? 'text-brand' : 'text-muted' }}">{{ $invoice->type->label() }}</span>
                        <span class="text-[13px] {{ $invoice->isOverdue() ? 'text-warm' : 'text-muted' }}">
                            {{ $invoice->due_on->format('j M') }}
                            @if ($invoice->isOverdue())
                                <span class="mt-[3px] block font-mono text-[10px]">{{ trans_choice('{1}1 day late|[2,*]:count days late', $invoice->daysPastDue(), ['count' => $invoice->daysPastDue()]) }}</span>
                            @endif
                        </span>
                        <span class="font-display text-[15px] font-bold">{{ $invoice->moneyLabel($invoice->total()) }}</span>
                        <span class="flex items-center gap-2.5">
                            @if ($invoice->record_only)
                                <x-rsc.pill tone="muted">{{ __('record') }}</x-rsc.pill>
                            @else
                                <x-rsc.pill :tone="$invoice->status->tone()">{{ str($invoice->status->label())->lower() }}</x-rsc.pill>
                            @endif
                            @if ($invoice->status->isOutstanding())
                                <span class="flex flex-col items-start gap-1">
                                    <button type="button" wire:click="markPaid({{ $invoice->id }})" class="cursor-pointer font-mono text-[10px] text-brand">{{ __('mark paid') }}</button>
                                    <button type="button" wire:click="toggleReminders({{ $invoice->id }})"
                                            class="cursor-pointer font-mono text-[10px] {{ $invoice->reminders_paused_at ? 'text-warm' : 'text-muted' }}">
                                        {{ $invoice->reminders_paused_at ? __('reminders off') : __('mute') }}
                                    </button>
                                </span>
                            @endif
                        </span>
                    </div>
                @empty
                    <div class="px-[22px] py-8 text-sm text-muted">{{ __('No invoices match that filter.') }}</div>
                @endforelse
            </div>
        </div>

        <div class="flex flex-wrap gap-x-6 gap-y-2.5 px-[22px] py-4 font-mono text-[11px] text-muted">
            <span>{{ __(':shown of :total invoices', ['shown' => $this->invoices->count(), 'total' => $this->allInvoices->count()]) }}</span>
            {{-- A one-off migration, so it is linked from where invoices live
                 rather than holding a permanent slot in the admin nav. --}}
            <a href="{{ route('admin.import') }}" wire:navigate class="text-muted underline-offset-4 hover:text-brand">{{ __('import history') }}</a>
            <span class="ms-auto">@php $shown = Money::total($this->invoices, fn (Invoice $invoice) => $invoice->total(), fn (Invoice $invoice) => $invoice->currency); @endphp
            {{ $this->settings->chargesVat() ? __(':total shown, inc VAT', ['total' => $shown]) : __(':total shown', ['total' => $shown]) }}</span>
        </div>
    </div>

    {{-- The invoice form lives in the slide-over at every width, the same panel
         the ticket detail uses. Rendered unconditionally with the conditional
         inside, and driven from Alpine state, per the notes on the component. --}}
    <x-rsc.slide-over open="formOpen"
                      close="formOpen = false; $wire.closeForm()"
                      :heading="__('New invoice')">
        <div class="sticky top-0 z-1 flex items-start gap-4 border-b border-line bg-panel px-[clamp(20px,3vw,30px)] py-5">
            <div class="min-w-0 flex-1">
                <x-rsc.kicker tone="muted" class="mb-1.5">{{ $addingClient ? 'new_client' : 'one_off_invoice' }}</x-rsc.kicker>
                <div class="font-display text-[19px] font-bold tracking-[-0.02em]">
                    {{ $addingClient ? __('Open a client account') : __('New invoice') }}
                </div>
            </div>
            <button type="button" x-on:click="formOpen = false" wire:click="closeForm"
                    class="cursor-pointer bg-transparent p-1 font-mono text-[11px] text-muted transition-colors hover:text-brand"
                    aria-label="{{ __('Close') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" class="size-5" aria-hidden="true">
                    <path d="M6 6l12 12M18 6L6 18" />
                </svg>
            </button>
        </div>

        <div class="flex flex-col gap-5 px-[clamp(20px,3vw,30px)] py-[clamp(20px,2.6vw,28px)]">
            @if ($addingClient)
                @include('pages.admin.partials.new-client-fields')

                <div class="flex flex-wrap items-center gap-3.5 border-t border-line pt-5">
                    <x-rsc.button wire:click="createClient" class="px-[26px] py-3.5">{{ __('Create and email them') }}</x-rsc.button>
                    <x-rsc.button variant="outline" wire:click="toggleAddClient" class="!px-5 !py-3 !text-sm">{{ __('Back') }}</x-rsc.button>
                </div>
            @else
                @if ($raisedNumber)
                    <div class="flex flex-col gap-3.5 py-3.5">
                        <x-rsc.kicker>invoice_sent</x-rsc.kicker>
                        <div class="font-display text-[clamp(22px,2.6vw,32px)] font-extrabold tracking-[-0.03em]">
                            {{ __(':number is with the client.', ['number' => $raisedNumber]) }}
                        </div>
                        <p class="m-0 max-w-[56ch] text-[15px] text-muted text-pretty">
                            {{ __('Terms, VAT and bank details came from your settings. It shows in their portal straight away.') }}
                        </p>
                        <x-rsc.button variant="outline" x-on:click="formOpen = false" wire:click="closeForm"
                                      class="self-start !px-[22px] !py-2.5 !text-sm">
                            {{ __('Back to invoices') }}
                        </x-rsc.button>
                    </div>
                @else
                    <form wire:submit="save" class="flex flex-col gap-5">
                        <div>
                            <span class="mb-2 block font-mono text-[11px] text-muted">type</span>
                            <div class="flex flex-wrap gap-2">
                                @foreach (\App\Enums\InvoiceType::cases() as $option)
                                    <x-rsc.chip wire:click="$set('type', '{{ $option->value }}')" :active="$type === $option->value" class="!text-[13px] !font-sans">
                                        {{ $option->label() }}
                                    </x-rsc.chip>
                                @endforeach
                            </div>
                        </div>

                        <div class="grid gap-[18px] [grid-template-columns:repeat(auto-fit,minmax(190px,1fr))]">
                            <x-rsc.field label="client" name="teamId">
                                <x-rsc.select wire:model.live="teamId" class="!py-3">
                                    @foreach ($this->clients as $client)
                                        <option value="{{ $client->id }}">{{ $client->name }}</option>
                                    @endforeach
                                </x-rsc.select>
                                <button type="button" wire:click="toggleAddClient"
                                        class="mt-2 cursor-pointer bg-transparent p-0 font-mono text-[11px] text-brand">
                                    {{ __('+ new client') }}
                                </button>
                            </x-rsc.field>

                            <x-rsc.field label="against_job" name="projectId">
                                <x-rsc.select wire:model="projectId" class="!py-3">
                                    <option value="">{{ __('Not against a job') }}</option>
                                    @foreach ($this->jobs as $job)
                                        <option value="{{ $job->id }}">{{ $job->title }}</option>
                                    @endforeach
                                </x-rsc.select>
                            </x-rsc.field>

                            <x-rsc.field label="{{ $this->settings->chargesVat() ? 'amount_ex_vat' : 'amount' }}_{{ $currency->symbol() }}" name="amount">
                                <x-rsc.input type="number" min="0" step="0.01" wire:model="amount" class="!py-3" />
                            </x-rsc.field>
                        </div>

                        <x-rsc.field label="description_on_invoice" name="note">
                            <x-rsc.input wire:model="note" placeholder="{{ __('Deposit — 40% of agreed fee') }}" class="!py-3" />
                        </x-rsc.field>

                        <div class="flex flex-wrap gap-x-7 gap-y-2.5 rounded-[14px] border border-line px-[18px] py-4">
                            @php
                                $client = $this->clients->firstWhere('id', $teamId);
                                $vat = $this->settings->effectiveVatRate();
                                $terms = $client?->effectivePaymentTerms($this->settings) ?? $this->settings->payment_terms_days;
                            @endphp
                            @php
                                $rows = $vat > 0
                                    ? [
                                        ['ex_vat', $currency->format($amount)],
                                        ['vat_at_'.rtrim(rtrim(number_format($vat, 1), '0'), '.').'%', $currency->format(round($amount * $vat / 100))],
                                        ['total', $currency->format(round($amount * (1 + $vat / 100)))],
                                    ]
                                    : [['total', $currency->format($amount)]];

                                $rows[] = ['due', now()->addDays($terms)->format('j M')];
                            @endphp
                            @foreach ($rows as [$label, $value])
                                <span class="flex flex-col gap-1.5">
                                    <span class="font-mono text-[11px] text-muted">{{ $label }}</span>
                                    <span class="font-display text-base font-bold">{{ $value }}</span>
                                </span>
                            @endforeach
                        </div>

                        <div class="flex flex-wrap items-center gap-4">
                            <x-rsc.button type="submit" target="save" class="px-[30px] py-3.5">{{ __('Generate and send') }}</x-rsc.button>
                            <span class="text-[13px] text-muted">{{ __('Terms, VAT and bank details come from settings.') }}</span>
                        </div>
                    </form>
                @endif
            @endif
        </div>
    </x-rsc.slide-over>
</div>
