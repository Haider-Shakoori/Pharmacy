<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\JournalLine;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class BranchFinancialReport
{
    public const METRICS = ['revenue', 'cogs', 'gross_profit', 'expenses', 'net_income', 'cash_balance', 'physical_stock_value', 'in_transit_value', 'total_stock_value', 'sale_receivables'];

    public function __construct(private readonly BranchAccessPolicy $policy, private readonly BranchInventoryValuation $valuation, private readonly TenantContext $tenant) {}

    public function report(int $actorId, string $from, string $to, ?string $branchId = null, ?array $authorizedLocations = null): array
    {
        $this->tenant->tenant();

        return DB::connection('tenant')->transaction(function () use ($actorId, $from, $to, $branchId, $authorizedLocations): array {
            $actor = User::query()->whereKey($actorId)->where('is_active', true)->lockForUpdate()->firstOrFail();
            if (! $actor->hasPermission('reports.view') || ! in_array($actor->branch_access_mode, ['all', 'assigned'], true)) {
                throw new AuthorizationException('Branch report access denied.');
            }
            $wide = $actor->branch_access_mode === 'all';
            // Owners retain historical access to inactive branches; assigned users
            // receive only currently authorized locations, never global journals.
            $branches = $wide ? Branch::query() : $this->policy->branches($actor);
            $choices = (clone $branches)->orderBy('name')->get(['id', 'name', 'code']);
            if ($branchId !== null && ! $choices->contains('id', $branchId)) {
                throw new AuthorizationException('Branch report is outside your scope.');
            }
            $selected = $choices->filter(fn ($branch) => $branchId === null || $branch->id === $branchId);
            $rows = [];
            foreach ($selected as $branch) {
                $locations = $wide ? StockLocation::query() : $this->policy->locations($actor);
                $ids = $locations->where('branch_id', $branch->id)
                    ->when($authorizedLocations !== null, fn ($q) => $q->whereIn('id', $authorizedLocations))
                    ->pluck('id')->all();
                $rows[] = ['branch_id' => $branch->id, 'branch_name' => $branch->name, 'kind' => 'branch', ...$this->metrics($ids, false, $from, $to)];
            }
            if ($wide && $branchId === null && $authorizedLocations === null) {
                $rows[] = ['branch_id' => null, 'branch_name' => null, 'kind' => 'unallocated', ...$this->metrics([], true, $from, $to)];
            }
            $total = [];
            foreach (self::METRICS as $key) {
                $total[$key] = $this->decimal(collect($rows)->reduce(fn ($sum, $row) => $sum->plus($row[$key]), BigDecimal::zero()));
            }
            $total['unvalued_transfer_lines'] = array_sum(array_column($rows, 'unvalued_transfer_lines'));
            $total['unposted_sales'] = array_sum(array_column($rows, 'unposted_sales'));
            $total['non_afn_lines'] = array_sum(array_column($rows, 'non_afn_lines'));
            // Payable attribution is not reliable on the old purchase ledger.
            // Expose a pharmacy-wide balance only for an unrestricted consolidated report.
            $payables = null;
            if ($wide && $branchId === null && $authorizedLocations === null) {
                $payables = BigDecimal::zero();
                foreach (JournalLine::query()->with('account')->whereHas('account', fn ($q) => $q->where('system_key', 'accounts_payable'))->whereHas('entry', fn ($q) => $q->whereIn('status', ['posted', 'reversed'])->where('currency', 'AFN')->whereDate('business_date', '<=', $to))->lazyById(500) as $line) {
                    $payables = $payables->plus(BigDecimal::of($line->credit)->minus($line->debit));
                }
                $payables = $this->decimal($payables);
            }

            return ['choices' => $choices, 'rows' => $rows, 'total' => $total, 'consolidated' => $wide && $branchId === null && $authorizedLocations === null, 'payables' => $payables, 'from' => $from, 'to' => $to, 'branch_id' => $branchId];
        });
    }

    private function metrics(array $ids, bool $unallocated, string $from, string $to): array
    {
        $revenue = $cogs = $expenses = $cash = BigDecimal::zero();
        $query = JournalLine::query()->with(['account', 'entry'])
            ->when($unallocated, fn ($q) => $q->whereNull('stock_location_id'), fn ($q) => $q->whereIn('stock_location_id', $ids))
            ->whereHas('entry', fn ($q) => $q->whereIn('status', ['posted', 'reversed'])->whereDate('business_date', '<=', $to));
        $nonAfn = 0;
        foreach ($query->lazyById(500) as $line) {
            if ($line->entry->currency !== 'AFN') {
                $nonAfn++;

                continue;
            }
            $net = BigDecimal::of($line->debit)->minus($line->credit);
            $account = $line->account;
            if ($account->system_key === 'cash_on_hand') {
                $cash = $cash->plus($net);
            }
            if ($line->entry->business_date->toDateString() < $from) {
                continue;
            }
            if ($account->type === 'revenue') {
                $revenue = $revenue->minus($net);
            } elseif ($account->system_key === 'cost_of_goods_sold') {
                $cogs = $cogs->plus($net);
            } elseif ($account->type === 'expense') {
                $expenses = $expenses->plus($net);
            }
        }
        $sales = Sale::query()->where('status', 'completed')->where('currency', 'AFN')->whereIn('stock_location_id', $ids);
        $receivables = BigDecimal::zero();
        foreach ((clone $sales)->where('due_total', '>', 0)->select(['id', 'due_total'])->lazyById(500) as $sale) {
            $receivables = $receivables->plus($sale->due_total);
        }
        $unposted = (clone $sales)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries')->whereColumn('journal_entries.source_id', 'sales.id')->where('source_type', Sale::class)->where('source_event', 'completed')->whereIn('status', ['posted', 'reversed']))->count();

        return [
            'revenue' => $this->decimal($revenue),
            'cogs' => $this->decimal($cogs),
            'gross_profit' => $this->decimal($revenue->minus($cogs)),
            'expenses' => $this->decimal($expenses),
            'net_income' => $this->decimal($revenue->minus($cogs)->minus($expenses)),
            'cash_balance' => $this->decimal($cash),
            'sale_receivables' => $this->decimal($receivables),
            'unposted_sales' => $unposted,
            'non_afn_lines' => $nonAfn,
            ...$this->valuation->values($ids),
        ];
    }

    private function decimal(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::HalfUp);
    }
}
