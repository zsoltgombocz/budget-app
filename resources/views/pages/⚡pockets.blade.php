<?php

use App\Actions\Budget\DeletePocket;
use App\Actions\Budget\RestorePocket;
use App\Actions\Budget\MovePocketMoney;
use App\Actions\Budget\PayFromPocket;
use App\Enums\LineType;
use App\Actions\Budget\RecordPrepayment;
use App\Actions\Budget\SaveLoan;
use App\Enums\Currency;
use App\Enums\PeriodMode;
use App\Enums\PrepayMode;
use App\Models\Loan;
use App\Models\Pocket;
use App\Models\User;
use App\Services\Data\LoanState;
use App\Services\LoanCalculator;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Pockets and loans')] class extends Component {
    /**
     * @return array<string, mixed>
     */
    public function pocketData(?int $pocketId = null): array
    {
        $this->ensurePlusz();

        $pocket = $pocketId === null ? null : $this->user()->pockets()->findOrFail($pocketId);

        return [
            'id' => $pocket?->id,
            'name' => $pocket->name ?? '',
            'balance' => $pocket->balance ?? 0,
            'target' => $pocket?->target_amount,
            'isReserve' => $pocket->is_reserve ?? false,
            'isShared' => $pocket->is_shared ?? false,
            'loanId' => $pocket?->loan_id,
            'movements' => $pocket === null ? [] : $pocket->movements()->latest('occurred_on')->latest('id')->limit(5)->get()
                ->map(fn ($movement): array => [
                    'date' => \App\Support\Dates::short($movement->occurred_on),
                    'amount' => ($movement->amount > 0 ? '+' : '').money($movement->amount),
                    'label' => $movement->note ?? $movement->type->label(),
                ])->all(),
            'amounts' => [
                'move' => '',
                'target' => $this->input($pocket?->target_amount),
                'step' => $this->input($pocket?->prepay_step),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function savePocket(array $data): array
    {
        $this->ensurePlusz();

        $user = $this->user();
        $amounts = is_array($data['amounts'] ?? null) ? $data['amounts'] : [];

        $validator = Validator::make([
            'name' => $data['name'] ?? null,
            'target' => $amounts['target'] ?? null,
            'step' => $amounts['step'] ?? null,
            'loanId' => $data['loanId'] ?? null,
        ], [
            'name' => ['required', 'string', 'max:80'],
            'target' => ['nullable', $this->moneyRule()],
            'step' => ['nullable', $this->moneyRule()],
            'loanId' => ['nullable', 'integer', Rule::exists('loans', 'id')->where('user_id', $user->id)],
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => array_map(fn (array $m): string => $m[0], $validator->errors()->toArray())];
        }

        $id = is_numeric($data['id'] ?? null) ? (int) $data['id'] : null;
        $isReserve = (bool) ($data['isReserve'] ?? false);

        $attributes = [
            'name' => trim((string) $data['name']),
            'target_amount' => $this->parse($amounts['target'] ?? ''),
            'prepay_step' => $this->parse($amounts['step'] ?? ''),
            'is_reserve' => $isReserve,
            'is_shared' => (bool) ($data['isShared'] ?? false),
            'loan_id' => is_numeric($data['loanId'] ?? null) ? (int) $data['loanId'] : null,
        ];

        if ($isReserve) {
            $user->pockets()->where('id', '!=', $id ?? 0)->update(['is_reserve' => false]);
        }

        if ($id !== null) {
            $user->pockets()->findOrFail($id)->update($attributes);
        } else {
            $user->pockets()->create([...$attributes, 'sort' => $user->pockets()->count() + 1]);
        }

        unset($this->pockets);
        $this->dispatch('app-toast', title: __('Pocket saved.'));

        return ['ok' => true, 'errors' => []];
    }

    /**
     * @return array{ok: bool, errors: array<string, string>}
     */
    /**
     * Deposit (direction 1) or withdraw (-1). A withdrawal tops up this period's budget
     * unless $toBudget is false (money simply leaves the pocket).
     *
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function movePocketMoney(int $pocketId, int $direction, string $amount, ?string $note, MovePocketMoney $movePocketMoney, bool $toBudget = true): array
    {
        $this->ensurePlusz();

        $value = $this->parse($amount);

        if ($value === null || $value <= 0) {
            return ['ok' => false, 'errors' => ['move' => __('Enter a valid amount.')]];
        }

        $pocket = $this->user()->pockets()->findOrFail($pocketId);

        try {
            $movePocketMoney->handle($this->user(), $pocket, ($direction < 0 ? -1 : 1) * $value, $note, $direction < 0 && $toBudget);
        } catch (ValidationException $exception) {
            return ['ok' => false, 'errors' => ['move' => (string) collect($exception->errors())->flatten()->first()]];
        }

        unset($this->pockets);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast',
            title: $direction < 0 ? __('Withdrawn: :amount', ['amount' => money($value)]) : __('Deposited: :amount', ['amount' => money($value)]),
            subtitle: $direction < 0 && $toBudget ? __('Added to this period’s budget.') : null,
        );

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Set the pocket to what is really in it. The difference is kept as a deposit or withdrawal
     * with a note; the month is not touched.
     *
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function setPocketBalance(int $pocketId, string $amount, MovePocketMoney $movePocketMoney): array
    {
        $this->ensurePlusz();

        $value = $this->parse($amount);

        if ($value === null || $value < 0) {
            return ['ok' => false, 'errors' => ['balance' => __('Enter a valid amount.')]];
        }

        $pocket = $this->user()->pockets()->findOrFail($pocketId);

        if ($value === $pocket->balance) {
            return ['ok' => true, 'errors' => []];
        }

        $movePocketMoney->handle($this->user(), $pocket, $value - $pocket->balance, __('Balance corrected'));

        unset($this->pockets);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast', title: __('Balance: :amount', ['amount' => money($value)]), subtitle: __('Only the pocket changed, this month did not.'));

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Pay a spending from the pocket: recorded in the month, does not use up the budget.
     *
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function payFromPocket(int $pocketId, string $amount, ?int $categoryId, ?string $note, PayFromPocket $payFromPocket): array
    {
        $this->ensurePlusz();

        $value = $this->parse($amount);

        if ($value === null || $value <= 0) {
            return ['ok' => false, 'errors' => ['move' => __('Enter a valid amount.')]];
        }

        if ($categoryId === null) {
            return ['ok' => false, 'errors' => ['category' => __('Choose a category.')]];
        }

        try {
            $payFromPocket->handle($this->user(), $this->user()->pockets()->findOrFail($pocketId), $categoryId, $value, filled($note) ? $note : null);
        } catch (ValidationException $exception) {
            return ['ok' => false, 'errors' => ['move' => (string) collect($exception->errors())->flatten()->first()]];
        }

        unset($this->pockets);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast', title: __('Paid from the pocket: :amount', ['amount' => money($value)]), subtitle: __('It does not use up this period’s budget.'));

        return ['ok' => true, 'errors' => []];
    }

    public function deletePocket(int $pocketId, DeletePocket $deletePocket): void
    {
        $this->ensurePlusz();

        $pocket = $this->user()->pockets()->findOrFail($pocketId);
        $deletePocket->handle($pocket);
        unset($this->pockets, $this->archivedPockets);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast', title: __(':pocket archived', ['pocket' => $pocket->name]), icon: 'delete', undo: 'restore-pocket', params: ['id' => $pocket->id]);
    }

    #[On('restore-pocket')]
    public function restorePocket(int $id, RestorePocket $restorePocket): void
    {
        $this->ensurePlusz();

        $pocket = $this->user()->pockets()->onlyTrashed()->find($id);

        if ($pocket === null) {
            return;
        }

        $restorePocket->handle($pocket);
        unset($this->pockets, $this->archivedPockets);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast', title: __(':pocket restored', ['pocket' => $pocket->name]), subtitle: __('Its monthly saving is not back in the plan; add it again if you need it.'), icon: 'undo');
    }

    /**
     * @return array<string, mixed>
     */
    public function loanData(?int $loanId = null): array
    {
        $this->ensurePlusz();

        $loan = $loanId === null ? null : $this->user()->loans()->findOrFail($loanId);

        return [
            'id' => $loan?->id,
            'name' => $loan->name ?? '',
            'lender' => $loan->lender ?? '',
            'prepayMode' => ($loan->prepay_mode ?? PrepayMode::ReduceInstallment)->value,
            'amounts' => [
                'principal' => $this->input($loan?->principal_balance),
                'installment' => $this->input($loan?->installment),
                'insurance' => $this->input($loan?->insurance),
                'thm' => $loan?->thm === null ? '' : str_replace('.', ',', rtrim(rtrim(number_format($loan->thm, 3, '.', ''), '0'), '.')),
                'months' => $loan?->remaining_months === null ? '' : (string) $loan->remaining_months,
                'dueDay' => (string) ($loan?->budgetLines()->value('due_day') ?? ''),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function saveLoan(array $data, SaveLoan $saveLoan): array
    {
        $this->ensurePlusz();

        $amounts = is_array($data['amounts'] ?? null) ? $data['amounts'] : [];
        $thm = str_replace(',', '.', is_scalar($amounts['thm'] ?? null) ? (string) $amounts['thm'] : '');

        $validator = Validator::make([
            'name' => $data['name'] ?? null,
            'lender' => $data['lender'] ?? null,
            'principal' => $amounts['principal'] ?? null,
            'installment' => $amounts['installment'] ?? null,
            'insurance' => $amounts['insurance'] ?? null,
            'thm' => $thm === '' ? null : $thm,
            'months' => ($amounts['months'] ?? '') === '' ? null : $amounts['months'],
            'dueDay' => ($amounts['dueDay'] ?? '') === '' ? null : $amounts['dueDay'],
            'prepayMode' => $data['prepayMode'] ?? null,
        ], [
            'name' => ['required', 'string', 'max:80'],
            'lender' => ['nullable', 'string', 'max:80'],
            'principal' => ['required', $this->moneyRule()],
            'installment' => ['required', $this->moneyRule()],
            'insurance' => ['nullable', $this->moneyRule()],
            'thm' => ['nullable', 'numeric', 'between:0,100'],
            'months' => ['nullable', 'integer', 'between:1,600'],
            'dueDay' => ['nullable', 'integer', 'between:1,31'],
            'prepayMode' => ['required', Rule::enum(PrepayMode::class)],
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => array_map(fn (array $m): string => $m[0], $validator->errors()->toArray())];
        }

        $id = is_numeric($data['id'] ?? null) ? (int) $data['id'] : null;

        $saveLoan->handle($this->user(), [
            'name' => trim((string) $data['name']),
            'lender' => filled($data['lender'] ?? null) ? trim((string) $data['lender']) : null,
            'principal_balance' => (int) $this->parse((string) $amounts['principal']),
            'installment' => (int) $this->parse((string) $amounts['installment']),
            'insurance' => (int) $this->parse((string) ($amounts['insurance'] ?? '')),
            'thm' => $thm === '' ? null : (float) $thm,
            'remaining_months' => ($amounts['months'] ?? '') === '' ? null : (int) $amounts['months'],
            'prepay_mode' => PrepayMode::from((string) $data['prepayMode']),
        ], $id !== null ? $this->user()->loans()->findOrFail($id) : null, ($amounts['dueDay'] ?? '') === '' ? null : (int) $amounts['dueDay']);

        unset($this->loans);
        $this->dispatch('budget-updated');
        $this->dispatch('app-toast', title: __('Loan saved.'));

        return ['ok' => true, 'errors' => []];
    }

    /**
     * @return array<string, mixed>
     */
    public function prepayData(int $loanId): array
    {
        $this->ensurePlusz();

        $loan = $this->user()->loans()->findOrFail($loanId);
        $pocket = $this->user()->pockets()->where('loan_id', $loan->id)->first();

        return [
            'loanId' => $loan->id,
            'loanName' => $loan->name,
            'pocketId' => $pocket?->id,
            'mode' => $loan->prepay_mode->value,
            'amounts' => ['prepay' => $this->input($pocket?->prepay_step !== null ? min($pocket->prepay_step, max(0, $pocket->balance)) : null)],
        ];
    }

    /**
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function prepay(int $loanId, string $amount, ?int $pocketId, RecordPrepayment $recordPrepayment, ?string $mode = null): array
    {
        $this->ensurePlusz();

        $user = $this->user();
        $value = $this->parse($amount);

        if ($value === null || $value <= 0) {
            return ['ok' => false, 'errors' => ['prepay' => __('Enter a valid amount.')]];
        }

        $loan = $user->loans()->findOrFail($loanId);
        $pocket = $pocketId !== null ? $user->pockets()->findOrFail($pocketId) : null;

        try {
            $recordPrepayment->handle($user, $loan, $value, $pocket, PrepayMode::tryFrom((string) $mode));
        } catch (ValidationException $exception) {
            return ['ok' => false, 'errors' => ['prepay' => collect($exception->errors())->flatten()->first()]];
        }

        unset($this->loans, $this->pockets);
        $this->dispatch('budget-updated');
        $loan->refresh();
        $this->dispatch('app-toast', title: __('Prepayment recorded.'), subtitle: $loan->prepay_mode === PrepayMode::ReduceTerm
            ? trans_choice('{1} :count month left|[2,*] :count months left', (int) $loan->remaining_months, ['count' => (int) $loan->remaining_months])
            : __('New installment: :amount', ['amount' => money($loan->monthlyPayment())]));

        return ['ok' => true, 'errors' => []];
    }

    /**
     * @return Collection<int, Pocket>
     */
    #[Computed]
    public function pockets(): Collection
    {
        return $this->user()->pockets()->with(['loan', 'budgetLines'])->orderBy('sort')->get();
    }

    /**
     * @return Collection<int, Pocket>
     */
    #[Computed]
    public function archivedPockets(): Collection
    {
        return $this->user()->pockets()->onlyTrashed()->latest('deleted_at')->get();
    }

    /**
     * @return Collection<int, Loan>
     */
    #[Computed]
    public function loans(): Collection
    {
        return $this->user()->loans()->with('pockets')->orderByDesc('principal_balance')->get();
    }

    /**
     * Categories a pocket can pay for.
     *
     * @return Collection<int, \App\Models\Category>
     */
    #[Computed]
    public function spendCategories(): Collection
    {
        return $this->user()->categories()->whereIn('type', [LineType::Variable, LineType::Sinking])->orderBy('sort')->get();
    }

    #[Computed]
    public function currency(): Currency
    {
        return $this->user()->settings()->currency;
    }

    /**
     * Expected installment (with insurance) after the next prepayment from the loan's pocket.
     */
    public function nextInstallment(Loan $loan, Pocket $pocket): ?int
    {
        return app(\App\Services\LoanPlanner::class)->nextInstallment($loan, $pocket);
    }

    /**
     * When the loan is paid off with its prepayment pocket's monthly saving (Plusz), if the bank
     * shortens the term on prepayments; null otherwise (a lower installment keeps the end date).
     */
    public function loanFreeBy(Loan $loan): ?\Carbon\CarbonImmutable
    {
        $fund = $loan->pockets->first(fn (Pocket $pocket): bool => $pocket->prepay_step !== null);

        if (! $this->user()->hasPlusz() || $loan->prepay_mode !== PrepayMode::ReduceTerm || $fund === null || $loan->thm === null || $loan->remaining_months === null) {
            return null;
        }

        return app(\App\Services\LoanPlanner::class)->plan(
            principal: $loan->principal_balance,
            thm: $loan->thm,
            installment: $loan->installment,
            remainingMonths: $loan->remaining_months,
            monthlySaving: $this->monthlyDeposit($fund),
            step: (int) $fund->prepay_step,
            mode: $loan->prepay_mode,
            firstMonth: app(\App\Services\PeriodService::class)->today($this->user()->settings())->addMonth(),
            alreadySaved: max(0, $fund->balance),
        )->endWith;
    }

    /**
     * All investment accounts in the base currency at today's rate; null without any value.
     */
    #[Computed]
    public function investmentsTotal(): ?int
    {
        return app(\App\Services\InvestmentTotal::class)->forUser($this->user());
    }

    #[Computed]
    public function plusz(): bool
    {
        return $this->user()->hasPlusz();
    }

    /**
     * Pockets and loans are Plusz: on Alap they are kept but cannot be changed.
     */
    private function ensurePlusz(): void
    {
        abort_unless($this->plusz, 403);
    }

    public function monthlyDeposit(Pocket $pocket): int
    {
        return (int) $pocket->budgetLines->sum('amount');
    }

    /**
     * Roughly how long the pocket's monthly saving takes to reach the goal ("about 5 months"),
     * null when it is already there or nothing goes into it.
     */
    public function timeToGoal(Pocket $pocket, int $goal): ?string
    {
        $count = app(\App\Services\ForecastService::class)->periodsToGoal($pocket->balance, $goal, $this->monthlyDeposit($pocket));

        if ($count === null || $count === 0) {
            return null;
        }

        return $this->user()->settings()->period_mode === PeriodMode::Payday
            ? trans_choice('{1} about :count payday|[2,*] about :count paydays', $count, ['count' => $count])
            : trans_choice('{1} about :count month|[2,*] about :count months', $count, ['count' => $count]);
    }

    private function input(?int $amount): string
    {
        return $amount === null ? '' : str_replace('.', ',', Money::toInput($amount, $this->currency));
    }

    private function parse(mixed $value): ?int
    {
        return is_scalar($value) && (string) $value !== '' ? Money::parse((string) $value, $this->currency) : null;
    }

    private function moneyRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && $value !== '' && $this->parse($value) === null) {
                $fail(__('Enter a valid amount.'));
            }
        };
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}; ?>

@php
    $pockets = $this->pockets;
    $featured = $pockets->first(fn ($p) => $p->prepay_step !== null && ! $p->is_reserve);
    $reserve = $pockets->first(fn ($p) => $p->is_reserve);
    $others = $pockets->reject(fn ($p) => $p->is($featured) || $p->is($reserve))->values();
    $perPeriod = auth()->user()->settings()->period_mode === PeriodMode::Payday ? __('per payday') : __('per month');
    $loans = $this->loans;
    $decimals = $this->currency->decimals();
@endphp

@php
    $coverAmount = (int) request()->query('fedezes', 0);
    $cover = $coverAmount > 0 && $reserve ? ['pocketId' => $reserve->id, 'amount' => str_replace('.', ',', \App\Support\Money::toInput(min($coverAmount, max(0, $reserve->balance)), $this->currency))] : null;
@endphp
@php
    // ?hitel=ID opens that loan, ?hitel=uj a new one (links from the plan's repayment section).
    $loanQuery = request()->query('hitel');
    $openLoan = $loanQuery === 'uj' ? 'new' : (is_numeric($loanQuery) && $loans->contains('id', (int) $loanQuery) ? (int) $loanQuery : null);
    // Opened from the plan: closing the loan sheet (save or cancel) goes back there.
    $returnTo = $openLoan !== null && request()->query('vissza') === 'terv' ? route('plan') : null;
    // ?elotorlesztes=ID opens the prepayment sheet of that loan (from the loan page).
    $prepayQuery = request()->query('elotorlesztes');
    $openPrepay = is_numeric($prepayQuery) && $loans->contains('id', (int) $prepayQuery) ? (int) $prepayQuery : null;
    // ?uj-persely=ID opens a new prepayment pocket for that loan (from the loan page).
    $newPocketQuery = request()->query('uj-persely');
    $newPocketFor = is_numeric($newPocketQuery) && $loans->contains('id', (int) $newPocketQuery) ? (int) $newPocketQuery : null;
    if (! $this->plusz) {
        [$openLoan, $openPrepay, $newPocketFor, $cover, $returnTo] = [null, null, null, null, null];
    }
    $startTab = match (true) {
        request()->query('ful') === 'hitelek' || $openLoan !== null || $openPrepay !== null => 'loans',
        request()->query('ful') === 'befektetesek' => 'investments',
        default => 'pots',
    };
@endphp
<div x-on:pad-done="$event.detail === 'balance' && saveBalance()" x-data="pocketsPage({ decimals: {{ $decimals }}, locale: @js(str_replace('_', '-', app()->getLocale())), cover: @js($cover), openLoan: @js($openLoan), openPrepayFor: @js($openPrepay), newPocketFor: @js($newPocketFor), prepayName: @js(__('Prepayment fund')), prepayStep: @js($this->currency === \App\Enums\Currency::HUF ? '500000' : ''), returnTo: @js($returnTo), tab: @js($startTab) })">
    <div class="flex items-center justify-between px-4 pt-6">
        <h1 class="text-[30px] font-bold tracking-[-0.02em]">{{ __('My money') }}</h1>
        @if ($this->plusz)
        <button type="button" x-on:click="tab === 'investments' ? $dispatch('add-investment') : (tab === 'loans' ? openLoan(null) : openPocket(null))" class="press flex h-10 items-center gap-1.5 rounded-full bg-surface-2 pr-3.5 pl-2.5 text-sm font-semibold" data-test="add">
            <x-ui.icon name="add" :size="18" />
            <span x-text="{ loans: @js(__('Loan')), investments: @js(__('Account')) }[tab] ?? @js(__('Pocket'))">{{ __('Pocket') }}</span>
        </button>
        @endif
    </div>

    <div class="relative">
    @unless ($this->plusz)
        <div class="absolute inset-x-4 top-6 z-10 rounded-[28px] bg-surface-2 px-5 pt-6 pb-5 text-center shadow-[0_16px_40px_rgba(0,0,0,.5)]" data-test="plusz-lock">
            <span class="mx-auto flex size-[52px] items-center justify-center rounded-full bg-warn-tint text-warn"><x-ui.icon name="lock" :size="24" /></span>
            <h2 class="mt-3.5 text-[22px] font-bold tracking-[-0.01em]">{{ __('Pockets and loans are in Plusz') }}</h2>
            <p class="mt-2 text-[15px] leading-[1.45] text-ink-2">{{ __('Your pockets and loans are kept, nothing is deleted.') }}</p>
            <x-ui.button :href="route('subscription')" wire:navigate class="mt-[18px] w-full">{{ __('Switch to Plusz') }}</x-ui.button>
        </div>
    @endunless
    <div @class(['pointer-events-none select-none opacity-45 blur-[5px] grayscale' => ! $this->plusz]) @if (! $this->plusz) aria-hidden="true" inert @endif>

    <div role="tablist" aria-label="{{ __('Pockets, loans or investments') }}" class="num mx-4 mt-4 grid grid-cols-3 gap-1 rounded-[20px] bg-surface p-1">
        <button type="button" role="tab" x-on:click="tab = 'pots'" :aria-selected="tab === 'pots'" :class="tab === 'pots' ? 'bg-surface-3' : ''" class="h-14 min-w-0 rounded-2xl px-3 text-left" data-test="tab-pots">
            <span class="block truncate text-[13px]" :class="tab === 'pots' ? 'text-ink-2' : 'text-muted'">{{ __('Pockets') }}</span>
            <span class="mt-px block truncate text-[16px] font-bold">{{ money_number((int) $pockets->sum('balance')) }}</span>
        </button>
        <button type="button" role="tab" x-on:click="tab = 'loans'" :aria-selected="tab === 'loans'" :class="tab === 'loans' ? 'bg-surface-3' : ''" class="h-14 min-w-0 rounded-2xl px-3 text-left" data-test="tab-loans">
            <span class="block truncate text-[13px]" :class="tab === 'loans' ? 'text-ink-2' : 'text-muted'">{{ __('Loans') }}</span>
            <span class="mt-px block truncate text-[16px] font-bold">{{ money_number((int) $loans->sum('principal_balance')) }}</span>
        </button>
        <button type="button" role="tab" x-on:click="tab = 'investments'" :aria-selected="tab === 'investments'" :class="tab === 'investments' ? 'bg-surface-3' : ''" class="h-14 min-w-0 rounded-2xl px-3 text-left" data-test="tab-investments">
            <span class="block truncate text-[13px]" :class="tab === 'investments' ? 'text-ink-2' : 'text-muted'">{{ __('Investments') }}</span>
            <span class="mt-px block truncate text-[16px] font-bold" x-data="{ total: @js($this->investmentsTotal !== null ? money_number($this->investmentsTotal) : '–') }" x-on:investments-total.window="total = $event.detail.total" x-text="total"></span>
        </button>
    </div>

    <div x-show="tab === 'investments'" x-cloak>
        @if ($this->plusz)
            <livewire:investments />
        @endif
    </div>

    <div x-show="tab === 'pots'" data-test="pots">

    @if ($pockets->isEmpty())
        <x-ui.empty-state icon="savings" :title="__('No pockets yet')" class="mx-4 mt-5">
            {{ __('Pockets collect money for a goal: a reserve, a prepayment, a holiday. Link a plan line to a pocket and it fills up at every month end.') }}
        </x-ui.empty-state>
    @endif

    @if ($featured)
        @php
            $deposit = $this->monthlyDeposit($featured);
            $missing = max(0, $featured->prepay_step - $featured->balance);
        @endphp
        <button type="button" x-on:click="openPocket({{ $featured->id }})" class="press mx-4 mt-4 block w-[calc(100%-2rem)] rounded-[28px] bg-hero p-5 text-left" data-test="pocket-{{ $featured->id }}">
            <div class="flex items-center gap-2.5">
                <x-ui.icon name="trending_down" :size="20" class="text-accent" />
                <span class="min-w-0">
                    <span class="block truncate text-base font-semibold text-hero-ink">{{ $featured->name }}</span>
                    @if ($deposit > 0)<span class="num block text-[13px] text-hero-sub">+{{ money_number($deposit) }} {{ $perPeriod }}</span>@endif
                </span>
            </div>
            <div class="num mt-4 flex items-baseline gap-1.5"><span class="text-[40px] font-extrabold tracking-[-0.03em] text-hero-ink">{{ money_number($featured->balance) }}</span><span class="text-base text-hero-sub">/ {{ money_number($featured->prepay_step) }}</span></div>
            <div class="mt-3.5 h-3 overflow-hidden rounded-md bg-hero-2"><div class="tile-grow h-full rounded-md bg-accent" style="width: {{ min(100, round($featured->balance / max(1, $featured->prepay_step) * 100)) }}%"></div></div>
            <div class="num mt-2.5 flex justify-between text-sm text-hero-soft">
                @if ($missing > 0)
                    <span>{{ __(':amount to go', ['amount' => money($missing)]) }}</span>
                    @if ($toGoal = $this->timeToGoal($featured, $featured->prepay_step))<span data-test="time-to-goal">{{ $toGoal }}</span>@endif
                @else
                    <span class="font-medium text-warn">{{ __('Ready to prepay') }}</span>
                @endif
            </div>
        </button>
    @endif

    @if ($reserve)
        <button type="button" x-on:click="openPocket({{ $reserve->id }})" @class(['press mx-4 block w-[calc(100%-2rem)] rounded-[28px] bg-surface p-5 text-left', 'mt-3' => $featured, 'mt-4' => ! $featured]) data-test="pocket-{{ $reserve->id }}">
            <div class="flex items-center gap-3">
                <x-ui.icon-tile icon="shield" />
                <div>
                    <div class="text-[15px] font-semibold">{{ $reserve->name }}</div>
                    @php $reserveMonthly = $this->monthlyDeposit($reserve); @endphp
                    <div class="num mt-0.5 text-xs text-muted">{{ $reserveMonthly > 0 ? __(':amount a month and from the month-end leftover', ['amount' => money_number($reserveMonthly)]) : __('filled from the month-end leftover') }}</div>
                </div>
            </div>
            <div class="num mt-[18px] flex items-baseline gap-1.5">
                <span class="text-[30px] font-semibold tracking-[-0.02em]">{{ money_number($reserve->balance) }}</span>
                <span class="text-[15px] text-muted">{{ $reserve->target_amount ? '/ '.money($reserve->target_amount) : user_currency()->symbol() }}</span>
            </div>
            @if ($reserve->target_amount)
                <x-ui.bar :value="$reserve->balance / max(1, $reserve->target_amount)" :height="8" class="mt-3" />
                @php $reserveMissing = $reserve->target_amount - $reserve->balance; @endphp
                <div class="num mt-2.5 flex justify-between text-sm text-muted">
                    @if ($reserveMissing > 0)
                        <span>{{ __(':amount to go', ['amount' => money($reserveMissing)]) }}</span>
                        @if ($toGoal = $this->timeToGoal($reserve, $reserve->target_amount))<span data-test="time-to-goal">{{ $toGoal }}</span>@endif
                    @else
                        <span class="font-medium text-accent">{{ __('Target reached') }}</span>
                    @endif
                </div>
            @endif
        </button>
    @endif

    @if ($others->isNotEmpty())
        <div class="mx-4 mt-3 grid grid-cols-2 gap-3">
            @foreach ($others as $pocket)
                @php $goal = $pocket->target_amount ?? $pocket->prepay_step; @endphp
                <button type="button" x-on:click="openPocket({{ $pocket->id }})" wire:key="pocket-{{ $pocket->id }}" class="rounded-card bg-surface p-4 text-left" data-test="pocket-{{ $pocket->id }}">
                    <x-ui.icon-tile :icon="$pocket->is_shared ? 'group' : 'savings'" :size="36" />
                    <div class="mt-3 truncate text-sm font-semibold">{{ $pocket->name }}</div>
                    <div class="num mt-1.5 text-xl font-semibold">{{ money_number($pocket->balance) }}</div>
                    <div class="num text-xs text-muted">{{ $goal ? '/ '.money($goal) : user_currency()->symbol() }}</div>
                    @if ($goal)
                        <x-ui.bar :value="$pocket->balance / max(1, $goal)" class="mt-2.5" />
                        @if ($pocket->balance >= $goal)
                            <div class="mt-1.5 text-xs font-medium text-accent">{{ __('Target reached') }}</div>
                        @elseif ($toGoal = $this->timeToGoal($pocket, $goal))
                            <div class="num mt-1.5 text-xs text-muted" data-test="time-to-goal">{{ $toGoal }}</div>
                        @endif
                    @endif
                </button>
            @endforeach
        </div>
    @endif

    </div>

    <div x-show="tab === 'loans'" x-cloak data-test="loans">
        @forelse ($loans as $loan)
            @php
                $fund = $loan->pockets->first(fn ($p) => $p->prepay_step !== null);
                $next = $fund ? $this->nextInstallment($loan, $fund) : null;
                $freeBy = $this->loanFreeBy($loan);
            @endphp
            <a href="{{ route('loan', $loan) }}" wire:navigate class="press mx-4 mt-4 block rounded-[28px] bg-surface px-5 py-[18px]" wire:key="loan-{{ $loan->id }}" data-test="loan-{{ $loan->id }}">
                <div class="flex items-center gap-3">
                    <span class="flex size-10 items-center justify-center rounded-[14px] bg-surface-2 text-ink-2"><x-ui.icon name="account_balance" :size="20" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-base font-semibold">{{ $loan->name }}</span>
                        @if ($loan->lender)<span class="block text-[13px] text-muted">{{ $loan->lender }}</span>@endif
                    </span>
                    <x-ui.icon name="chevron_right" :size="20" class="text-faint" />
                </div>
                <div class="num mt-4 grid grid-cols-2 gap-4">
                    <div><div class="text-[13px] text-muted">{{ __('Owed') }}</div><div class="mt-0.5 text-xl font-bold">{{ money_number($loan->principal_balance) }}</div></div>
                    <div>
                        <div class="text-[13px] text-muted">{{ __('Monthly installment') }}</div>
                        <div class="mt-0.5 text-xl font-bold">{{ money_number($loan->monthlyPayment()) }}</div>
                    </div>
                </div>
                @if ($next !== null && $next < $loan->monthlyPayment())
                    <div class="mt-4 rounded-2xl bg-hero px-4 py-3.5" data-test="next-installment">
                        <div class="text-[13px] text-hero-soft">{{ __('Expected installment after the next prepayment:') }}</div>
                        <div class="num mt-1.5 flex items-center gap-2.5">
                            <span class="text-[15px] text-hero-sub line-through">{{ money_number($loan->monthlyPayment()) }}</span>
                            <x-ui.icon name="arrow_forward" :size="18" class="text-accent" />
                            <span class="text-2xl font-bold text-accent">~{{ money_number($next) }} <span class="text-base font-medium">{{ user_currency()->symbol() }}</span></span>
                        </div>
                        <div class="mt-1 text-xs text-hero-sub">{{ __('when :pocket reaches :step', ['pocket' => $fund->name, 'step' => money($fund->prepay_step)]) }}</div>
                    </div>
                @endif
                @if ($freeBy !== null)
                    <div class="mt-4 flex h-12 items-center justify-between rounded-2xl bg-hero px-3.5">
                        <span class="text-sm text-hero-soft">{{ __('Loan-free by') }}</span>
                        <span class="num text-base font-bold text-accent">{{ \App\Support\Dates::monthYear($freeBy) }}</span>
                    </div>
                @endif
            </a>
        @empty
            <x-ui.empty-state icon="account_balance" :title="__('No loans')" class="mx-4 mt-4">
                {{ __('Add a loan and its installment goes into the plan.') }}
            </x-ui.empty-state>
        @endforelse
    </div>

    @if ($this->archivedPockets->isNotEmpty())
        <details class="group mx-4 mb-3 mt-2" data-test="archived-pockets">
            <summary class="flex cursor-pointer list-none items-center justify-between px-3.5 py-2 text-xs font-semibold uppercase tracking-[0.06em] text-muted">
                {{ __('Archived pockets') }} · {{ $this->archivedPockets->count() }}
                <x-ui.icon name="expand_more" :size="18" class="transition group-open:rotate-180" />
            </summary>
            <div class="rounded-card bg-surface px-[18px]">
                @foreach ($this->archivedPockets as $archived)
                    <div wire:key="archived-{{ $archived->id }}" @class(['flex items-center gap-3 py-3', 'border-b border-line' => ! $loop->last])>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[15px] text-ink-2">{{ $archived->name }}</span>
                            <span class="num block text-xs text-muted">{{ money($archived->balance) }}</span>
                        </span>
                        <x-ui.button size="sm" variant="secondary" wire:click="restorePocket({{ $archived->id }})" data-test="restore-pocket-{{ $archived->id }}">{{ __('Restore') }}</x-ui.button>
                    </div>
                @endforeach
            </div>
        </details>
    @endif
    </div>
    </div>

    {{-- Pocket: money movements and settings --}}
    <x-ui.form-sheet show="sheet === 'pocket'" close="sheet = null" title="title()" data-test="pocket-sheet">
        <x-slot:action>
            <button type="button" x-show="form.id" x-on:click="removePocket()" class="text-danger" aria-label="{{ __('Delete') }}"><x-ui.icon name="delete" :size="22" /></button>
        </x-slot:action>

        <template x-if="form.id">
            <div>
                <button type="button" x-on:click="editBalance()" class="block w-full rounded-2xl bg-bg px-4 py-4 text-center" data-test="edit-balance">
                    <div class="text-xs font-semibold uppercase tracking-[0.06em] text-muted">{{ __('Balance') }}</div>
                    <div class="num mt-1 text-[34px] font-semibold tracking-[-0.03em]" :class="active === 'balance' && 'text-accent'" x-text="active === 'balance' && filled('balance') ? display('balance') : money(form.balance)"></div>
                    <div class="num mt-0.5 text-xs text-muted" x-show="form.target" x-text="@js(__('Target')) + ': ' + money(form.target)"></div>
                    <span class="mt-2.5 inline-flex h-8 items-center gap-1 rounded-full bg-surface-2 px-3 text-[13px] font-medium text-ink-2"><x-ui.icon name="edit" :size="14" />{{ __('Correct the balance') }}</span>
                    <span class="mt-2 block text-xs text-danger" x-show="errors.balance" x-text="errors.balance"></span>
                </button>
                <x-ui.segmented model="pocketTab" :options="['money' => __('Move money'), 'settings' => __('Settings')]" class="mt-3" />
            </div>
        </template>

        <div x-show="form.id && pocketTab === 'money'" class="pt-3">
            <x-ui.form-group :title="__('What do you want to do?')">
                <div class="p-3">
                    <x-ui.segmented model="moveMode" :options="['deposit' => __('Deposit'), 'budget' => __('Withdraw'), 'spend' => __('Pay a spending')]" />
                    <p class="mt-2.5 px-0.5 text-xs leading-snug text-muted" x-show="moveMode === 'deposit'">{{ __('Money into the pocket. The budget does not change.') }}</p>
                    <p class="mt-2.5 px-0.5 text-xs leading-snug text-muted" x-show="moveMode === 'budget'">{{ __('Taken out and counted as extra income this month: the month-end leftover grows by this much. Category budgets stay as they are.') }}</p>
                    <p class="mt-2.5 px-0.5 text-xs leading-snug text-muted" x-show="moveMode === 'spend'">{{ __('A spending paid by the pocket; it does not use up the budget.') }}</p>
                </div>
            </x-ui.form-group>
            <x-ui.form-group>
                <x-ui.amount-row name="move" :label="__('Amount')" fallback="0" error="move" data-test="field-move" />
                <template x-if="moveMode === 'spend'">
                    <div class="divide-y divide-line">
                        <x-ui.select-row :label="__('Category')" x-model.number="spendCategory" data-test="spend-category">
                            <option value="">{{ __('Choose a category') }}</option>
                            @foreach ($this->spendCategories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach
                        </x-ui.select-row>
                        <x-ui.text-row :label="__('Note')" x-model="spendNote" maxlength="255" :placeholder="__('Optional')" />
                    </div>
                </template>
            </x-ui.form-group>
            <p class="px-1.5 pt-2 text-xs text-danger" x-show="errors.category" x-text="errors.category"></p>

            <template x-if="form.movements?.length">
                <x-ui.form-group :title="__('Recent movements')">
                    <template x-for="movement in form.movements">
                        <div class="num flex justify-between gap-2 px-4 py-2.5 text-[13px]"><span class="truncate text-muted" x-text="movement.date + ' · ' + movement.label"></span><span class="shrink-0 font-medium" x-text="movement.amount"></span></div>
                    </template>
                </x-ui.form-group>
            </template>
        </div>

        <div x-show="! form.id || pocketTab === 'settings'" :class="form.id && 'pt-3'">
            <x-ui.form-group :title="__('Basics')">
                <x-ui.text-row :label="__('Name')" x-model="form.name" maxlength="80" :placeholder="__('e.g. Holiday')" error="name" data-test="pocket-name" />
                <x-ui.amount-row name="target" :label="__('Target')" />
            </x-ui.form-group>
            <x-ui.form-group :title="__('Loan prepayment')" :hint="__('When the pocket reaches the step, the loan card shows how much the installment drops.')">
                <x-ui.select-row :label="__('Prepays loan')" x-model.number="form.loanId">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($loans as $loan)<option value="{{ $loan->id }}">{{ $loan->name }}</option>@endforeach
                </x-ui.select-row>
                <x-ui.amount-row name="step" :label="__('Prepayment step')" x-show="form.loanId" />
            </x-ui.form-group>
            <x-ui.form-group :title="__('Role')">
                <x-ui.switch-row model="form.isReserve" :label="__('This is the reserve')" :hint="__('At closing the leftover goes here first, a deficit comes from here.')" />
                <x-ui.switch-row model="form.isShared" :label="__('Shared pocket')" :hint="__('Only a marker.')" />
            </x-ui.form-group>
        </div>

        <x-slot:footer>
            <x-ui.button x-show="form.id && pocketTab === 'money'" x-on:click="move()" ::disabled="saving" class="w-full" data-test="pocket-move">
                <span x-text="{ deposit: @js(__('Deposit')), budget: @js(__('Withdraw')), spend: @js(__('Pay from the pocket')) }[moveMode]"></span>
            </x-ui.button>
            <x-ui.button x-show="! form.id || pocketTab === 'settings'" x-on:click="submit()" ::disabled="saving" class="w-full" data-test="sheet-save">{{ __('Save') }}</x-ui.button>
        </x-slot:footer>
        <x-slot:pad><x-ui.amount-pad :decimal="$decimals > 0" /></x-slot:pad>
    </x-ui.form-sheet>

    {{-- Loan --}}
    <x-ui.form-sheet show="sheet === 'loan'" close="sheet = null" title="title()" data-test="loan-sheet">
        <x-slot:intro>{{ __('You find these on your loan statement.') }}</x-slot:intro>
        <x-ui.form-group :title="__('Basics')">
            <x-ui.text-row :label="__('Name')" x-model="form.name" maxlength="80" :placeholder="__('e.g. Home loan')" error="name" data-test="loan-name" />
            <x-ui.text-row :label="__('Lender')" x-model="form.lender" maxlength="80" :placeholder="__('Optional')" />
        </x-ui.form-group>
        <x-ui.form-group :title="__('Monthly payment')">
            <x-ui.amount-row name="installment" :label="__('Installment')" error="installment" data-test="loan-installment" />
            <x-ui.amount-row name="insurance" :label="__('Insurance')" error="insurance" data-test="loan-insurance" />
            <x-ui.amount-row name="dueDay" :label="__('Due day')" :hint="__('Day of the month; you get a reminder that morning')" error="dueDay" data-test="loan-due-day" />
        </x-ui.form-group>
        <x-ui.form-group :title="__('Balance')">
            <x-ui.amount-row name="principal" :label="__('Outstanding principal')" :hint="__('Without interest')" error="principal" data-test="loan-principal" />
            <x-ui.amount-row name="thm" :label="__('APR (%)')" error="thm" data-test="loan-thm" />
            <x-ui.amount-row name="months" :label="__('Months left')" error="months" data-test="loan-months" />
        </x-ui.form-group>
        <x-ui.form-group :title="__('After a prepayment')">
            <div class="p-3">
                <x-ui.segmented model="form.prepayMode" :options="collect(PrepayMode::cases())->mapWithKeys(fn ($mode) => [$mode->value => $mode->label()])->all()" />
            </div>
        </x-ui.form-group>
        <x-slot:footer>
            <x-ui.button x-on:click="submit()" ::disabled="saving" class="w-full" data-test="sheet-save">{{ __('Save') }}</x-ui.button>
        </x-slot:footer>
        <x-slot:pad><x-ui.amount-pad :decimal="true" /></x-slot:pad>
    </x-ui.form-sheet>

    {{-- Prepayment --}}
    <x-ui.form-sheet show="sheet === 'prepay'" close="sheet = null" title="title()" :full="false" data-test="prepay-sheet">
        <x-slot:intro>{{ __('If you paid it from a pocket, its balance goes down too.') }}</x-slot:intro>
        <div class="num py-2 text-center text-[48px] font-semibold tracking-[-0.04em]" :class="! filled('prepay') && 'text-faint'" x-text="display('prepay')"></div>
        <div class="mb-2 text-center text-xs text-danger" x-show="errors.prepay" x-text="errors.prepay"></div>
        <x-ui.form-group>
            <x-ui.select-row :label="__('From pocket')" x-model.number="form.pocketId">
                <option value="">{{ __('Not from a pocket') }}</option>
                @foreach ($pockets as $pocket)<option value="{{ $pocket->id }}">{{ $pocket->name }} ({{ money($pocket->balance) }})</option>@endforeach
            </x-ui.select-row>
        </x-ui.form-group>
        <div class="mt-3 mb-1.5 px-1 text-[15px] font-semibold">{{ __('What did the bank do with it?') }}</div>
        <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="{{ __('What did the bank do with it?') }}">
            @foreach ([PrepayMode::ReduceTerm->value => [__('Shorter term'), __('same installment')], PrepayMode::ReduceInstallment->value => [__('Lower installment'), __('same term')]] as $value => [$title, $hint])
                <button type="button" role="radio" x-on:click="form.mode = @js($value)" :aria-checked="form.mode === @js($value)"
                        :class="form.mode === @js($value) ? 'border-accent bg-picked' : 'border-transparent bg-surface-2'"
                        class="press rounded-2xl border-[1.5px] px-3.5 py-2.5 text-left" data-test="prepay-mode-{{ $value }}">
                    <span class="block text-[15px] font-semibold">{{ $title }}</span>
                    <span class="block text-xs text-muted">{{ $hint }}</span>
                </button>
            @endforeach
        </div>
        <x-ui.numpad :decimal="$decimals > 0" class="mt-3" />
        <x-slot:footer>
            <x-ui.button x-on:click="submit()" ::disabled="saving" class="w-full" data-test="sheet-save">{{ __('Record prepayment') }}</x-ui.button>
        </x-slot:footer>
    </x-ui.form-sheet>
</div>

@script
<script>
    Alpine.data('pocketsPage', ({ decimals, locale, cover, openLoan, openPrepayFor, newPocketFor, prepayName, prepayStep, returnTo, tab }) => ({
        sheet: null,
        tab,
        moveMode: 'deposit',
        pocketTab: 'money',
        activeLabel: '',
        spendCategory: '',
        spendNote: '',
        form: {},
        fields: {},
        active: null,
        errors: {},
        saving: false,
        decimals,
        formatter: new Intl.NumberFormat(locale, { maximumFractionDigits: 2, useGrouping: 'always' }),
        moneyFormatter: new Intl.NumberFormat(locale, { maximumFractionDigits: 0, useGrouping: 'always' }),

        init() {
            this.$watch('sheet', open => document.documentElement.classList.toggle('overflow-hidden', !! open))
            if (openLoan !== null) {
                this.openLoan(openLoan === 'new' ? null : openLoan).then(() => {
                    if (! returnTo) return
                    const stop = this.$watch('sheet', open => {
                        if (open) return
                        stop?.()
                        // Let the sheet slide away, then go back where the loan was opened from.
                        setTimeout(() => Livewire.navigate(returnTo), 200)
                    })
                })
                history.replaceState(null, '', location.pathname)
            }
            if (openPrepayFor !== null) {
                this.openPrepay(openPrepayFor)
                history.replaceState(null, '', location.pathname)
            }
            if (newPocketFor !== null) {
                this.openPocket(null).then(() => { this.form.name = prepayName; this.form.loanId = newPocketFor; this.fields.step = prepayStep })
                history.replaceState(null, '', location.pathname)
            }
            if (cover?.pocketId) {
                this.openPocket(cover.pocketId).then(() => { this.moveMode = 'budget'; this.fields.move = String(cover.amount) })
                history.replaceState(null, '', location.pathname)
            }
        },

        title() {
            return {
                new: @js(__('Add')),
                pocket: this.form.id ? this.form.name : @js(__('New pocket')),
                loan: this.form.id ? this.form.name : @js(__('New loan')),
                prepay: @js(__('Prepayment')) + (this.form.loanName ? ' · ' + this.form.loanName : ''),
            }[this.sheet] ?? ''
        },

        focus(name, label = '') { this.active = name; this.activeLabel = label },
        allowsDecimals(name) { return name === 'thm' ? 3 : (name === 'months' || name === 'dueDay' ? 0 : this.decimals) },
        press(key) {
            if (! this.active) return
            const places = this.allowsDecimals(this.active)
            let value = String(this.fields[this.active] ?? '')
            if (key === 'del') value = value.slice(0, -1)
            else if (key === ',') { if (places > 0 && ! value.includes(',')) value = (value || '0') + ',' }
            else if (key === '000') { if (value && ! value.includes(',') && this.active !== 'dueDay') value += '000' }
            else {
                const fraction = value.split(',')[1]
                if (fraction !== undefined && fraction.length >= places) return
                if (value === '0') value = ''
                value += key
                if (this.active === 'dueDay' && parseInt(value, 10) > 31) value = key
            }
            this.fields[this.active] = value.slice(0, 12)
        },
        display(name, fallback = '0') {
            const value = String(this.fields[name] ?? '')
            if (value === '') return fallback
            const [whole, fraction] = value.split(',')
            const formatted = this.formatter.format(parseInt(whole || '0', 10))
            return fraction !== undefined ? formatted + ',' + fraction : formatted
        },
        filled(name) { return String(this.fields[name] ?? '') !== '' },
        money(minor) { return this.moneyFormatter.format(minor / Math.pow(10, this.decimals)) },

        open(sheet, data, active) {
            this.form = data
            this.fields = { ...data.amounts }
            this.active = active
            this.errors = {}
            this.sheet = sheet
        },
        async openPocket(id) { const data = await $wire.pocketData(id); this.moveMode = 'deposit'; this.pocketTab = 'money'; this.open('pocket', data, null) },
        async openLoan(id) { const data = await $wire.loanData(id); this.open('loan', data, null) },
        async openPrepay(id) { const data = await $wire.prepayData(id); this.open('prepay', data, 'prepay') },

        editBalance() {
            this.fields.balance = ''
            this.errors = {}
            this.focus('balance', @js(__('How much is in it now?')))
        },
        // Only "Done" saves the new balance; tapping outside the numpad drops it.
        async saveBalance() {
            if (! this.filled('balance')) return
            const result = await $wire.setPocketBalance(this.form.id, this.fields.balance)
            this.errors = result.errors
            if (! result.ok) return
            const data = await $wire.pocketData(this.form.id)
            this.form.balance = data.balance
            this.form.movements = data.movements
        },
        async move() {
            const amount = this.fields.move || ''
            const result = this.moveMode === 'spend'
                ? await $wire.payFromPocket(this.form.id, amount, this.spendCategory || null, this.spendNote || null)
                : await $wire.movePocketMoney(this.form.id, this.moveMode === 'deposit' ? 1 : -1, amount, null, true)
            this.errors = result.errors
            if (result.ok) { this.sheet = null; this.spendNote = ''; this.spendCategory = '' }
        },
        async removePocket() {
            if (! await window.appConfirm({ title: @js(__('Delete this pocket?')), body: @js(__('It disappears from Pockets, the plan and closing, and no more money goes into it. Its monthly saving is removed from the plan. If the month-end leftover went here, closing no longer moves it anywhere: it stays on your bank account, and you can pick a new place at closing. Past months stay as they were: its deposits, withdrawals and the spending it paid for are kept. Its balance is not moved; you can restore the pocket under Archived pockets, but its monthly saving has to be added again.')), confirm: @js(__('Delete')), danger: true })) return
            await $wire.deletePocket(this.form.id)
            this.sheet = null
        },
        async submit() {
            this.saving = true
            try {
                let result
                if (this.sheet === 'pocket') result = await $wire.savePocket({ ...this.form, amounts: { ...this.fields } })
                else if (this.sheet === 'loan') result = await $wire.saveLoan({ ...this.form, amounts: { ...this.fields } })
                else if (this.sheet === 'prepay') result = await $wire.prepay(this.form.loanId, this.fields.prepay || '', this.form.pocketId || null, this.form.mode || null)
                this.errors = result?.errors ?? {}
                if (result?.ok) this.sheet = null
            } finally {
                this.saving = false
            }
        },
    }))
</script>
@endscript
