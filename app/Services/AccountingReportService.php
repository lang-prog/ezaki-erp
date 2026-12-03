<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\CustomerSupplier;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\PurchaseBill;
use App\Models\Receipt;
use App\Models\SalesBill;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AccountingReportService
{
    public function journal(Company $company, ?string $from = null, ?string $to = null): array
    {
        $entries = DB::table('journal_entries as entries')
            ->join('journal_lines as lines', 'lines.journal_entry_id', '=', 'entries.id')
            ->join('accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->when($from, fn ($query) => $query->whereDate('entries.entry_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('entries.entry_date', '<=', $to))
            ->select('entries.id', 'entries.entry_number', 'entries.entry_date', 'entries.description', 'entries.source_type', 'entries.source_id', 'accounts.code as account_code', 'accounts.name as account_name', 'lines.debit', 'lines.credit', 'lines.description as line_description')
            ->orderBy('entries.entry_date')->orderBy('entries.id')->orderBy('lines.id')->paginate(50);
        $entries->setCollection($entries->getCollection()->map(function ($row) {
            $row->source_url = $this->sourceUrl($row->source_type, $row->source_id);

            return $row;
        }));

        return ['entries' => $entries];
    }

    public function ledger(Company $company, ?string $from = null, ?string $to = null): array
    {
        return $this->journal($company, $from, $to);
    }

    public function trialBalance(Company $company, ?string $to = null): array
    {
        $totals = $this->lineTotals($company, null, $to);
        $rows = Account::query()->where('accounts.company_id', $company->id)->where('accounts.is_active', true)
            ->leftJoinSub($totals, 'account_totals', fn ($join) => $join->on('account_totals.account_id', '=', 'accounts.id'))
            ->select('accounts.id', 'accounts.code', 'accounts.name', 'accounts.account_type')
            ->selectRaw('COALESCE(account_totals.debit_total, 0) as debit_total')
            ->selectRaw('COALESCE(account_totals.credit_total, 0) as credit_total')
            ->orderBy('accounts.code')->get();

        return [
            'rows' => $rows,
            'debit_total' => (float) $rows->sum(fn ($row) => (float) $row->debit_total),
            'credit_total' => (float) $rows->sum(fn ($row) => (float) $row->credit_total),
        ];
    }

    public function accountStatement(Company $company, Account $account, ?string $from = null, ?string $to = null, ?string $view = null): array
    {
        abort_unless((int) $account->company_id === (int) $company->id, 404);
        $accountIds = $this->descendantIds($company, $account->id);

        $party = CustomerSupplier::query()
            ->where('company_id', $company->id)
            ->whereIn('account_id', $accountIds)
            ->first();

        $viewMode = $view ?: (string) request()->query('view', 'operational');
        $isOperational = ($viewMode !== 'detailed' && $viewMode !== 'audit' && $viewMode !== 'ledger');

        $technicalRevisionEntryIds = [];
        if ($isOperational) {
            $revisions = DB::table('bill_revisions')
                ->where('company_id', $company->id)
                ->get(['id', 'original_journal_entry_id', 'reversal_journal_entry_id', 'before_data']);
            foreach ($revisions as $rev) {
                $origId = $rev->original_journal_entry_id;
                $revId = $rev->reversal_journal_entry_id;
                if (! $origId && $rev->before_data) {
                    $before = is_string($rev->before_data) ? json_decode($rev->before_data, true) : (array) $rev->before_data;
                    $origId = $before['journal_entry_id'] ?? null;
                }
                if ($origId) {
                    $technicalRevisionEntryIds[] = (int) $origId;
                    if (! $revId) {
                        $revId = DB::table('journal_entries')
                            ->where('company_id', $company->id)
                            ->where('source_type', JournalEntry::class)
                            ->where('source_id', $origId)
                            ->value('id');
                    }
                }
                if ($revId) {
                    $technicalRevisionEntryIds[] = (int) $revId;
                }
            }
            $technicalRevisionEntryIds = array_values(array_unique(array_filter($technicalRevisionEntryIds)));
        }

        $legacyPartyOpening = 0.0;
        $legacyParties = CustomerSupplier::query()
            ->where('company_id', $company->id)
            ->whereIn('account_id', $accountIds)
            ->whereNull('opening_balance_journal_entry_id')
            ->get(['id', 'opening_balance', 'opening_balance_direction', 'opening_balance_date']);
        foreach ($legacyParties as $lp) {
            $amt = (float) $lp->opening_balance;
            if ($amt <= 0) {
                continue;
            }
            $dir = $lp->opening_balance_direction ?? 'debit';
            $signed = $dir === 'credit' ? -$amt : $amt;
            $opDate = $lp->opening_balance_date?->toDateString();
            if ($from === null || ($opDate !== null && $opDate < $from)) {
                $legacyPartyOpening += $signed;
            }
        }

        $journalOpening = 0.0;
        if ($from !== null) {
            $journalOpening = (float) DB::table('journal_lines as lines')
                ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
                ->where('entries.company_id', $company->id)
                ->whereIn('entries.status', ['posted', 'reversed'])
                ->where('lines.company_id', $company->id)
                ->whereIn('lines.account_id', $accountIds)
                ->when($isOperational && ! empty($technicalRevisionEntryIds), fn ($query) => $query->whereNotIn('entries.id', $technicalRevisionEntryIds))
                ->whereDate('entries.entry_date', '<', $from)
                ->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) as balance')
                ->value('balance');
        }
        $openingBalance = round($journalOpening + $legacyPartyOpening, 2);

        $periodQuery = DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->where('lines.company_id', $company->id)
            ->whereIn('lines.account_id', $accountIds)
            ->when($isOperational && ! empty($technicalRevisionEntryIds), fn ($query) => $query->whereNotIn('entries.id', $technicalRevisionEntryIds))
            ->when($from, fn ($query) => $query->whereDate('entries.entry_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('entries.entry_date', '<=', $to));

        $totals = (clone $periodQuery)
            ->selectRaw('COALESCE(SUM(lines.debit), 0) as total_debit')
            ->selectRaw('COALESCE(SUM(lines.credit), 0) as total_credit')
            ->selectRaw('COUNT(lines.id) as total_count')
            ->first();

        $periodDebit = round((float) ($totals?->total_debit ?? 0), 2);
        $periodCredit = round((float) ($totals?->total_credit ?? 0), 2);
        $periodNet = round($periodDebit - $periodCredit, 2);
        $closingBalance = round($openingBalance + $periodNet, 2);
        $transactionCount = (int) ($totals?->total_count ?? 0);

        $lines = (clone $periodQuery)
            ->select([
                'lines.id',
                'lines.journal_entry_id',
                'lines.account_id',
                'accounts.code as account_code',
                'accounts.name as account_name',
                'entries.entry_number',
                'entries.entry_date',
                'entries.description',
                'entries.status as entry_status',
                'entries.source_type',
                'entries.source_id',
                'entries.reversed_by_id',
                'lines.description as line_description',
                'lines.debit',
                'lines.credit',
            ])
            ->orderBy('entries.entry_date')
            ->orderBy('entries.id')
            ->orderBy('lines.id')
            ->paginate(50)
            ->withQueryString();

        $lines->setCollection($lines->getCollection()->map(function ($line) {
            $line->source_url = $this->sourceUrl($line->source_type, $line->source_id);

            return $line;
        }));

        $this->attachSourceDetails($company, $lines);

        if ($lines->count()) {
            $first = $lines->first();
            $priorMovement = $this->movementBeforeLine(
                $company,
                $accountIds,
                $first->entry_date,
                (int) $first->journal_entry_id,
                (int) $first->id,
                $from,
                $isOperational ? $technicalRevisionEntryIds : []
            );
            $running = $openingBalance + (float) $priorMovement;
            $lines->setCollection($lines->getCollection()->map(function ($line) use (&$running) {
                $running += (float) $line->debit - (float) $line->credit;
                $line->running_balance = round($running, 2);

                return $line;
            }));
        }

        $partyType = $party ? ($party->is_customer && $party->is_supplier ? 'both' : ($party->is_customer ? 'customer' : 'supplier')) : null;

        return [
            'account' => $account,
            'account_ids' => $accountIds,
            'opening_balance' => $openingBalance,
            'lines' => $lines,
            'from' => $from,
            'to' => $to,
            'meta' => [
                'account_id' => $account->id,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'party_id' => $party?->id,
                'party_name' => $party?->name,
                'party_type' => $partyType,
                'from' => $from,
                'to' => $to,
                'date_filter_mode' => $from ? 'filtered' : 'all_activity',
                'view_mode' => $isOperational ? 'operational' : 'detailed',
                'has_revisions' => ! empty($technicalRevisionEntryIds),
            ],
            'summary' => [
                'opening_balance' => $openingBalance,
                'period_debit' => $periodDebit,
                'period_credit' => $periodCredit,
                'period_net' => $periodNet,
                'closing_balance' => $closingBalance,
                'transaction_count' => $transactionCount,
                'view_mode' => $isOperational ? 'operational' : 'detailed',
                'has_revisions' => ! empty($technicalRevisionEntryIds),
            ],
            'closing_balance' => $closingBalance,
            'period_debit' => $periodDebit,
            'period_credit' => $periodCredit,
            'period_net' => $periodNet,
            'transaction_count' => $transactionCount,
        ];
    }

    public function incomeStatement(Company $company, ?string $from = null, ?string $to = null): array
    {
        return ['rows' => $this->balancesByType($company, ['revenue', 'expense'], $from, $to)];
    }

    public function balanceSheet(Company $company, ?string $to = null): array
    {
        $rows = $this->balancesByType($company, ['asset', 'liability', 'equity'], null, $to);
        $profitAndLoss = $this->balancesByType($company, ['revenue', 'expense'], null, $to);
        $currentEarnings = round(
            (float) $profitAndLoss->where('account_type', 'revenue')->sum('balance')
            - (float) $profitAndLoss->where('account_type', 'expense')->sum('balance'),
            2,
        );
        $rows->push((object) [
            'id' => null,
            'code' => '3.CURRENT-EARNINGS',
            'name' => 'current_period_earnings',
            'account_type' => 'equity',
            'debit_total' => $currentEarnings < 0 ? abs($currentEarnings) : 0.0,
            'credit_total' => $currentEarnings > 0 ? $currentEarnings : 0.0,
            'balance' => $currentEarnings,
            'is_virtual' => true,
        ]);
        $assets = (float) $rows->where('account_type', 'asset')->sum('balance');
        $liabilities = (float) $rows->where('account_type', 'liability')->sum('balance');
        $equity = (float) $rows->where('account_type', 'equity')->sum('balance');

        return ['rows' => $rows, 'current_earnings' => $currentEarnings, 'reconciliation_difference' => round($assets - $liabilities - $equity, 2)];
    }

    public function debtors(Company $company, float $threshold = 50, ?string $from = null, ?string $to = null): array
    {
        return $this->partyAging($company, true, $threshold, $from, $to);
    }

    public function receivables(Company $company, float $threshold = 0, ?string $from = null, ?string $to = null): array
    {
        return $this->partyAging($company, true, $threshold, $from, $to);
    }

    public function payables(Company $company, float $threshold = 0, ?string $from = null, ?string $to = null): array
    {
        return $this->partyAging($company, false, $threshold, $from, $to);
    }

    public function creditors(Company $company, float $threshold = 0, ?string $from = null, ?string $to = null): array
    {
        return $this->payables($company, $threshold, $from, $to);
    }

    public function partySummary(Company $company, ?string $kind, string $from, string $to, string $status = 'active', ?string $search = null): array
    {
        $parties = CustomerSupplier::query()
            ->where('company_id', $company->id)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($kind === 'customer', fn ($query) => $query->where('is_customer', true))
            ->when($kind === 'supplier', fn ($query) => $query->where('is_supplier', true))
            ->when($search !== null && $search !== '', fn ($query) => $query->where(function ($matches) use ($search): void {
                $matches->where('name', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhereHas('account', fn ($account) => $account->where('code', 'like', '%'.$search.'%'));
            }))
            ->with('account:id,code,name')->orderBy('name')->get();
        $before = Carbon::parse($from)->subDay()->toDateString();
        $salesPeriod = $this->partyBillTotals($company, 'sales_bills', 'sales_bill_lines', 'customer_id', 'bill_date', $from, $to);
        $salesBefore = $this->partyBillTotals($company, 'sales_bills', 'sales_bill_lines', 'customer_id', 'bill_date', null, $before);
        $purchasesPeriod = $this->partyBillTotals($company, 'purchase_bills', 'purchase_bill_lines', 'supplier_id', 'supplier_bill_date', $from, $to);
        $purchasesBefore = $this->partyBillTotals($company, 'purchase_bills', 'purchase_bill_lines', 'supplier_id', 'supplier_bill_date', null, $before);
        $receiptsPeriod = $this->partyPaymentTotals($company, 'receipts', 'receipt_date', $from, $to);
        $receiptsBefore = $this->partyPaymentTotals($company, 'receipts', 'receipt_date', null, $before);
        $vouchersPeriod = $this->partyPaymentTotals($company, 'payment_vouchers', 'voucher_date', $from, $to);
        $vouchersBefore = $this->partyPaymentTotals($company, 'payment_vouchers', 'voucher_date', null, $before);
        $openingByParty = $this->partyControlBalances($company, $parties, null, $before);
        $movementByParty = $this->partyControlBalances($company, $parties, $from, $to);

        $rows = $parties->map(function (CustomerSupplier $party) use ($kind, $salesPeriod, $salesBefore, $purchasesPeriod, $purchasesBefore, $receiptsPeriod, $receiptsBefore, $vouchersPeriod, $vouchersBefore, $openingByParty, $movementByParty): CustomerSupplier {
            $customer = $kind === 'customer' || ($kind === null && (bool) $party->is_customer);
            $supplier = $kind === 'supplier' || ($kind === null && (bool) $party->is_supplier);
            $periodSales = $customer ? ($salesPeriod[(int) $party->id] ?? []) : [];
            $beforeSales = $customer ? ($salesBefore[(int) $party->id] ?? []) : [];
            $periodPurchases = $supplier ? ($purchasesPeriod[(int) $party->id] ?? []) : [];
            $beforePurchases = $supplier ? ($purchasesBefore[(int) $party->id] ?? []) : [];
            $periodReceipts = $customer ? ($receiptsPeriod[(int) $party->id] ?? []) : [];
            $beforeReceipts = $customer ? ($receiptsBefore[(int) $party->id] ?? []) : [];
            $periodVouchers = $supplier ? ($vouchersPeriod[(int) $party->id] ?? []) : [];
            $beforeVouchers = $supplier ? ($vouchersBefore[(int) $party->id] ?? []) : [];
            $opening = (float) ($openingByParty[$party->id] ?? 0);
            $invoiceTotal = $this->number($periodSales, 'invoice_total') + $this->number($periodPurchases, 'invoice_total');
            $goodsValue = $this->number($periodSales, 'goods_value') + $this->number($periodPurchases, 'goods_value');
            $weight = $this->number($periodSales, 'weight') + $this->number($periodPurchases, 'weight');
            $payments = $this->number($periodSales, 'bill_paid') + $this->number($periodPurchases, 'bill_paid') + $this->number($periodReceipts, 'amount') + $this->number($periodVouchers, 'amount');
            $balance = $opening + (float) ($movementByParty[$party->id] ?? 0);
            $party->setAttribute('party_kind', $customer && $supplier ? 'both' : ($customer ? 'customer' : 'supplier'));
            $party->setAttribute('weight', round($weight, 3));
            $party->setAttribute('goods_value', round($goodsValue, 2));
            $party->setAttribute('invoice_total', round($invoiceTotal, 2));
            $party->setAttribute('payments', round($payments, 2));
            $party->setAttribute('opening_balance_due', round($opening, 2));
            $party->setAttribute('balance', round($balance, 2));
            $party->setAttribute('balance_due', round(max($balance, 0), 2));

            return $party;
        })->sortByDesc(fn (CustomerSupplier $party) => (float) $party->balance_due)->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $rowsPaginator = new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]);

        return [
            'rows' => $rowsPaginator,
            'summary' => [
                'weight' => round((float) $rows->sum('weight'), 3),
                'goods_value' => round((float) $rows->sum('goods_value'), 2),
                'invoice_total' => round((float) $rows->sum('invoice_total'), 2),
                'payments' => round((float) $rows->sum('payments'), 2),
                'balance' => round((float) $rows->sum('balance'), 2),
            ],
        ];
    }

    private function partyBillTotals(Company $company, string $billsTable, string $linesTable, string $partyColumn, string $dateColumn, ?string $from, ?string $to): array
    {
        $bills = DB::table($billsTable)->where('company_id', $company->id)->where('status', 'approved')
            ->when($from, fn ($query) => $query->whereDate($dateColumn, '>=', $from))
            ->when($to, fn ($query) => $query->whereDate($dateColumn, '<=', $to))
            ->groupBy($partyColumn)->select($partyColumn)->selectRaw('SUM(total) as invoice_total, SUM(subtotal) as goods_value, SUM(paid_amount) as bill_paid')->get()->keyBy($partyColumn)->map(fn ($row) => (array) $row)->all();
        $weightExpression = $billsTable === 'purchase_bills' ? 'COALESCE(lines.actual_weight, lines.factory_weight, 0)' : 'COALESCE(lines.actual_weight, 0)';
        $weights = DB::table($linesTable.' as lines')->join($billsTable.' as bills', 'bills.id', '=', 'lines.'.($billsTable === 'sales_bills' ? 'sales_bill_id' : 'purchase_bill_id'))
            ->where('bills.company_id', $company->id)->where('bills.status', 'approved')
            ->when($from, fn ($query) => $query->whereDate('bills.'.$dateColumn, '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('bills.'.$dateColumn, '<=', $to))
            ->groupBy('bills.'.$partyColumn)->select('bills.'.$partyColumn.' as party_id')->selectRaw('SUM('.$weightExpression.') as weight')->pluck('weight', 'party_id');
        foreach ($bills as $partyId => &$row) {
            $row['weight'] = (float) ($weights[(int) $partyId] ?? 0);
        }

        return $bills;
    }

    private function partyPaymentTotals(Company $company, string $table, string $dateColumn, ?string $from, ?string $to): array
    {
        $query = DB::table($table.' as payments')
            ->leftJoin('journal_entries as reversals', 'reversals.id', '=', 'payments.reversal_journal_entry_id')
            ->where('payments.company_id', $company->id)
            ->whereIn('payments.status', ['posted', 'reversed']);
        if ($from || $to) {
            $query->where(function ($range) use ($dateColumn, $from, $to): void {
                $range->where(function ($original) use ($dateColumn, $from, $to): void {
                    if ($from) {
                        $original->whereDate('payments.'.$dateColumn, '>=', $from);
                    }
                    if ($to) {
                        $original->whereDate('payments.'.$dateColumn, '<=', $to);
                    }
                })->orWhere(function ($reversal) use ($from, $to): void {
                    $reversal->whereNotNull('reversals.id');
                    if ($from) {
                        $reversal->whereDate('reversals.entry_date', '>=', $from);
                    }
                    if ($to) {
                        $reversal->whereDate('reversals.entry_date', '<=', $to);
                    }
                });
            });
        }
        $originalAmount = "CASE WHEN payments.status IN ('posted', 'reversed')";
        $originalBindings = [];
        if ($from) {
            $originalAmount .= ' AND DATE(payments.'.$dateColumn.') >= ?';
            $originalBindings[] = $from;
        }
        if ($to) {
            $originalAmount .= ' AND DATE(payments.'.$dateColumn.') <= ?';
            $originalBindings[] = $to;
        }
        $originalAmount .= ' THEN payments.amount ELSE 0 END';
        $reversedAmount = 'CASE WHEN reversals.id IS NOT NULL';
        $reversalBindings = [];
        if ($from) {
            $reversedAmount .= ' AND DATE(reversals.entry_date) >= ?';
            $reversalBindings[] = $from;
        }
        if ($to) {
            $reversedAmount .= ' AND DATE(reversals.entry_date) <= ?';
            $reversalBindings[] = $to;
        }
        $reversedAmount .= ' THEN payments.amount ELSE 0 END';

        return $query->groupBy('payments.party_id')
            ->select('payments.party_id')
            ->selectRaw('SUM('.$originalAmount.' - '.$reversedAmount.') as amount', [...$originalBindings, ...$reversalBindings])
            ->get()->keyBy('party_id')->map(fn ($row) => (array) $row)->all();
    }

    private function partyControlBalances(Company $company, Collection $parties, ?string $from, ?string $to): array
    {
        $totals = DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.company_id', $company->id)
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->whereIn('lines.account_id', $parties->pluck('account_id')->all())
            ->when($from, fn ($query) => $query->whereDate('entries.entry_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('entries.entry_date', '<=', $to))
            ->groupBy('lines.account_id')
            ->select('lines.account_id')
            ->selectRaw('SUM(lines.debit - lines.credit) as balance')
            ->pluck('balance', 'account_id');

        $balances = [];
        foreach ($parties as $party) {
            $balance = (float) ($totals[$party->account_id] ?? 0);
            $openingDate = $party->opening_balance_date?->toDateString();
            $openingIsInRange = ! $party->opening_balance_journal_entry_id
                && $openingDate !== null
                && (! $from || $openingDate >= $from)
                && (! $to || $openingDate <= $to);
            if ($openingIsInRange) {
                $direction = $party->opening_balance_direction ?? ($party->is_customer ? 'debit' : 'credit');
                $balance += $direction === 'debit' ? (float) $party->opening_balance : -(float) $party->opening_balance;
            }
            $balances[$party->id] = $balance;
        }

        return $balances;
    }

    private function number(array $values, string $key): float
    {
        return (float) ($values[$key] ?? 0);
    }

    private function partyAging(Company $company, bool $customer, float $threshold, ?string $from, ?string $to): array
    {
        $parties = CustomerSupplier::query()
            ->where('company_id', $company->id)
            ->where($customer ? 'is_customer' : 'is_supplier', true)
            ->where('status', 'active')
            ->get(['id', 'account_id', 'name', 'opening_balance', 'opening_balance_direction', 'opening_balance_date', 'opening_balance_journal_entry_id']);
        $asOf = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        $partyIds = $parties->modelKeys();
        $partyBalances = DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.company_id', $company->id)
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->whereIn('lines.account_id', $parties->pluck('account_id')->all())
            ->when($to, fn ($query) => $query->whereDate('entries.entry_date', '<=', $to))
            ->groupBy('lines.account_id')
            ->select('lines.account_id')
            ->selectRaw('SUM(lines.debit - lines.credit) as balance')
            ->pluck('balance', 'account_id');
        $billType = $customer ? 'sales' : 'purchase';
        $billTable = $customer ? 'sales_bills' : 'purchase_bills';
        $partyColumn = $customer ? 'customer_id' : 'supplier_id';
        $billDateColumn = $customer ? 'bill_date' : 'supplier_bill_date';
        $paymentType = $customer ? 'receipt' : 'voucher';
        $paymentTable = $customer ? 'receipts' : 'payment_vouchers';
        $paymentDateColumn = $customer ? 'receipt_date' : 'voucher_date';
        $bills = DB::table($billTable)
            ->where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereIn($partyColumn, $partyIds ?: [0])
            ->whereDate($billDateColumn, '<=', $asOf->toDateString())
            ->orderBy($billDateColumn)
            ->orderBy('id')
            ->get(['id', $partyColumn.' as party_id', 'total', 'paid_amount', 'due_date', $billDateColumn.' as bill_date']);
        $billIds = $bills->pluck('id')->all();
        $billAllocations = DB::table('party_payment_allocations')
            ->where('company_id', $company->id)
            ->where('bill_type', $billType)
            ->where('status', 'posted')
            ->whereIn('bill_id', $billIds ?: [0])
            ->groupBy('bill_id')
            ->select('bill_id')
            ->selectRaw('SUM(amount) as amount')
            ->pluck('amount', 'bill_id');
        $payments = DB::table($paymentTable)
            ->where('company_id', $company->id)
            ->where('status', 'posted')
            ->whereIn('party_id', $partyIds ?: [0])
            ->whereDate($paymentDateColumn, '<=', $asOf->toDateString())
            ->groupBy('party_id')
            ->select('party_id')
            ->selectRaw('SUM(amount) as amount')
            ->pluck('amount', 'party_id');
        $paymentIds = DB::table($paymentTable)
            ->where('company_id', $company->id)
            ->where('status', 'posted')
            ->whereIn('party_id', $partyIds ?: [0])
            ->whereDate($paymentDateColumn, '<=', $asOf->toDateString())
            ->pluck('id');
        $allocatedPayments = DB::table('party_payment_allocations')
            ->where('company_id', $company->id)
            ->where('payment_type', $paymentType)
            ->where('status', 'posted')
            ->whereIn('payment_id', $paymentIds->all() ?: [0])
            ->groupBy('party_id')
            ->select('party_id')
            ->selectRaw('SUM(amount) as amount')
            ->pluck('amount', 'party_id');
        $billsByParty = $bills->groupBy('party_id');
        $parties = $parties->map(function (CustomerSupplier $party) use ($partyBalances, $customer, $asOf, $payments, $allocatedPayments, $billsByParty, $billAllocations): CustomerSupplier {
            $balance = (float) ($partyBalances[$party->account_id] ?? 0);
            $openingDate = $party->opening_balance_date?->toDateString();
            if (! $party->opening_balance_journal_entry_id && $openingDate && $openingDate <= $asOf->toDateString()) {
                $direction = $party->opening_balance_direction ?? ($customer ? 'debit' : 'credit');
                $balance += $direction === 'debit' ? (float) $party->opening_balance : -(float) $party->opening_balance;
            }
            $due = $customer ? $balance : -$balance;
            $openInvoices = [];
            foreach ($billsByParty->get($party->id, collect()) as $bill) {
                $outstanding = round(max(0, (float) $bill->total - (float) $bill->paid_amount - (float) ($billAllocations[$bill->id] ?? 0)), 2);
                if ($outstanding > 0) {
                    $openInvoices[] = ['due' => $outstanding, 'date' => $bill->due_date ?? $bill->bill_date];
                }
            }
            $unallocated = round(max(0, (float) ($payments[$party->id] ?? 0) - (float) ($allocatedPayments[$party->id] ?? 0)), 2);
            foreach ($openInvoices as &$invoice) {
                if ($unallocated <= 0) {
                    break;
                }
                $applied = min($invoice['due'], $unallocated);
                $invoice['due'] = round($invoice['due'] - $applied, 2);
                $unallocated = round($unallocated - $applied, 2);
            }
            unset($invoice);
            $aging = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, '90_plus' => 0.0];
            foreach ($openInvoices as $invoice) {
                if ($invoice['due'] <= 0) {
                    continue;
                }
                $days = max(0, Carbon::parse($invoice['date'])->diffInDays($asOf, false));
                $bucket = $days <= 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : '90_plus')));
                $aging[$bucket] += $invoice['due'];
            }
            $grossDue = array_sum($aging);
            $aging['current'] = round($aging['current'] + $due - $grossDue, 2);
            $aging['unallocated_credit'] = round(max(-$due, 0), 2);
            $aging['total'] = round(array_sum(array_intersect_key($aging, array_flip(['current', '1_30', '31_60', '61_90', '90_plus']))), 2);
            $party->setAttribute('balance_due', round(max($due, 0), 2));
            $party->setAttribute('balance_signed', round($due, 2));
            $party->setAttribute('unallocated_credit', round(max(-$due, 0), 2));
            $party->setAttribute('aging', $aging);

            return $party;
        })
            ->filter(fn (CustomerSupplier $party) => (float) $party->balance_due > 0)
            ->sortByDesc('balance_due')
            ->values();
        $totalOutstanding = round((float) $parties->sum('balance_due'), 2);
        $qualified = $parties->filter(fn (CustomerSupplier $party) => (float) $party->balance_due >= $threshold)->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $rows = new LengthAwarePaginator(
            $qualified->forPage($page, 50)->values(),
            $qualified->count(),
            50,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()],
        );

        return ['rows' => $rows, 'threshold' => $threshold, 'total_outstanding' => $totalOutstanding, 'total_debt' => $totalOutstanding, 'qualified_total' => round((float) $qualified->sum('balance_due'), 2), 'party_type' => $customer ? 'customer' : 'supplier'];
    }

    private function balancesByType(Company $company, array $types, ?string $from, ?string $to): Collection
    {
        $totals = $this->lineTotals($company, $from, $to);

        return Account::query()->where('accounts.company_id', $company->id)->whereIn('accounts.account_type', $types)
            ->leftJoinSub($totals, 'account_totals', fn ($join) => $join->on('account_totals.account_id', '=', 'accounts.id'))
            ->select('accounts.id', 'accounts.code', 'accounts.name', 'accounts.account_type')
            ->selectRaw('COALESCE(account_totals.debit_total, 0) as debit_total')
            ->selectRaw('COALESCE(account_totals.credit_total, 0) as credit_total')
            ->orderBy('accounts.code')->get()
            ->map(function ($row) {
                $debit = (float) $row->debit_total;
                $credit = (float) $row->credit_total;
                $row->balance = in_array($row->account_type, ['asset', 'expense'], true) ? $debit - $credit : $credit - $debit;

                return $row;
            });
    }

    private function descendantIds(Company $company, int $accountId): array
    {
        $accounts = Account::query()->where('company_id', $company->id)->get(['id', 'parent_id']);
        $children = $accounts->groupBy('parent_id');
        $ids = [$accountId];
        $stack = [$accountId];
        while ($stack) {
            $parent = array_pop($stack);
            foreach ($children->get($parent, collect()) as $child) {
                if (! in_array((int) $child->id, $ids, true)) {
                    $ids[] = (int) $child->id;
                    $stack[] = (int) $child->id;
                }
            }
        }

        return $ids;
    }

    private function balanceForAccounts(Company $company, array $accountIds, ?string $before): float
    {
        return (float) DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->where('lines.company_id', $company->id)
            ->whereIn('lines.account_id', $accountIds)
            ->when($before, fn ($query) => $query->whereDate('entries.entry_date', '<', $before))
            ->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) as balance')
            ->value('balance');
    }

    private function balanceBeforeLine(Company $company, array $accountIds, string $date, int $lineId, ?string $from = null): float
    {
        return $this->movementBeforeLine($company, $accountIds, $date, 0, $lineId, $from);
    }

    private function movementBeforeLine(Company $company, array $accountIds, string $date, int $entryId, int $lineId, ?string $from = null): float
    {
        $date = Carbon::parse($date)->toDateString();

        return (float) DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->where('lines.company_id', $company->id)
            ->whereIn('lines.account_id', $accountIds)
            ->when($from, fn ($query) => $query->whereDate('entries.entry_date', '>=', $from))
            ->where(function ($query) use ($date, $entryId, $lineId): void {
                $query->whereDate('entries.entry_date', '<', $date)
                    ->orWhere(function ($sameDay) use ($date, $entryId, $lineId): void {
                        $sameDay->whereDate('entries.entry_date', '=', $date);
                        if ($entryId > 0) {
                            $sameDay->where(function ($entryOrder) use ($entryId, $lineId): void {
                                $entryOrder->where('entries.id', '<', $entryId)
                                    ->orWhere(function ($sameEntry) use ($entryId, $lineId): void {
                                        $sameEntry->where('entries.id', '=', $entryId)->where('lines.id', '<', $lineId);
                                    });
                            });
                        } else {
                            $sameDay->where('lines.id', '<', $lineId);
                        }
                    });
            })
            ->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) as balance')
            ->value('balance');
    }

    private function attachSourceDetails(Company $company, LengthAwarePaginator $lines): void
    {
        $salesIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === SalesBill::class)->pluck('source_id')->filter()->unique();
        $purchaseIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === PurchaseBill::class)->pluck('source_id')->filter()->unique();
        $receiptIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === Receipt::class)->pluck('source_id')->filter()->unique();
        $voucherIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === PaymentVoucher::class)->pluck('source_id')->filter()->unique();
        $partyOpeningIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === CustomerSupplier::class)->pluck('source_id')->filter()->unique();
        $reversalIds = $lines->getCollection()->filter(fn ($line) => $line->source_type === JournalEntry::class)->pluck('source_id')->filter()->unique();

        $sales = $salesIds->isNotEmpty()
            ? SalesBill::query()->where('company_id', $company->id)->whereIn('id', $salesIds)->with(['lines.product:id,name', 'customer:id,name', 'cashbox:id,name', 'bank:id,name', 'revisions.user:id,name'])->get()->keyBy('id')
            : collect();
        $purchases = $purchaseIds->isNotEmpty()
            ? PurchaseBill::query()->where('company_id', $company->id)->whereIn('id', $purchaseIds)->with(['lines.product:id,name', 'supplier:id,name', 'cashbox:id,name', 'bank:id,name', 'revisions.user:id,name'])->get()->keyBy('id')
            : collect();
        $receipts = $receiptIds->isNotEmpty()
            ? Receipt::query()->where('company_id', $company->id)->whereIn('id', $receiptIds)->with(['party:id,name', 'cashbox:id,name', 'bank:id,name', 'createdBy:id,name'])->get()->keyBy('id')
            : collect();
        $vouchers = $voucherIds->isNotEmpty()
            ? PaymentVoucher::query()->where('company_id', $company->id)->whereIn('id', $voucherIds)->with(['party:id,name', 'cashbox:id,name', 'bank:id,name', 'createdBy:id,name'])->get()->keyBy('id')
            : collect();
        $parties = $partyOpeningIds->isNotEmpty()
            ? CustomerSupplier::query()->where('company_id', $company->id)->whereIn('id', $partyOpeningIds)->get(['id', 'name', 'is_customer', 'is_supplier'])->keyBy('id')
            : collect();
        $reversalEntries = $reversalIds->isNotEmpty()
            ? JournalEntry::query()->where('company_id', $company->id)->whereIn('id', $reversalIds)->get(['id', 'entry_number', 'description'])->keyBy('id')
            : collect();

        $salesAllocations = $salesIds->isNotEmpty() ? DB::table('party_payment_allocations as ppa')
            ->leftJoin('receipts as r', fn ($j) => $j->on('r.id', '=', 'ppa.payment_id')->where('ppa.payment_type', '=', 'receipt'))
            ->where('ppa.company_id', $company->id)
            ->where('ppa.bill_type', 'sales')
            ->whereIn('ppa.bill_id', $salesIds->all())
            ->where('ppa.status', 'posted')
            ->select('ppa.bill_id', 'ppa.amount', 'ppa.allocated_at', 'r.receipt_number as payment_number', 'r.id as receipt_id')
            ->get()
            ->groupBy('bill_id') : collect();

        $purchaseAllocations = $purchaseIds->isNotEmpty() ? DB::table('party_payment_allocations as ppa')
            ->leftJoin('payment_vouchers as pv', fn ($j) => $j->on('pv.id', '=', 'ppa.payment_id')->where('ppa.payment_type', '=', 'voucher'))
            ->where('ppa.company_id', $company->id)
            ->where('ppa.bill_type', 'purchase')
            ->whereIn('ppa.bill_id', $purchaseIds->all())
            ->where('ppa.status', 'posted')
            ->select('ppa.bill_id', 'ppa.amount', 'ppa.allocated_at', 'pv.voucher_number as payment_number', 'pv.id as voucher_id')
            ->get()
            ->groupBy('bill_id') : collect();

        $receiptAllocations = $receiptIds->isNotEmpty() ? DB::table('party_payment_allocations as ppa')
            ->leftJoin('sales_bills as sb', 'sb.id', '=', 'ppa.bill_id')
            ->where('ppa.company_id', $company->id)
            ->where('ppa.payment_type', 'receipt')
            ->whereIn('ppa.payment_id', $receiptIds->all())
            ->where('ppa.status', 'posted')
            ->select('ppa.payment_id', 'ppa.amount', 'ppa.allocated_at', 'sb.internal_number as invoice_number', 'sb.id as bill_id', 'sb.bill_date')
            ->get()
            ->groupBy('payment_id') : collect();

        $voucherAllocations = $voucherIds->isNotEmpty() ? DB::table('party_payment_allocations as ppa')
            ->leftJoin('purchase_bills as pb', 'pb.id', '=', 'ppa.bill_id')
            ->where('ppa.company_id', $company->id)
            ->where('ppa.payment_type', 'voucher')
            ->whereIn('ppa.payment_id', $voucherIds->all())
            ->where('ppa.status', 'posted')
            ->select('ppa.payment_id', 'ppa.amount', 'ppa.allocated_at', 'pb.internal_number as invoice_number', 'pb.id as bill_id', 'pb.supplier_bill_date as bill_date')
            ->get()
            ->groupBy('payment_id') : collect();

        $lines->setCollection($lines->getCollection()->map(function ($line) use (
            $company, $sales, $purchases, $receipts, $vouchers, $parties, $reversalEntries,
            $salesAllocations, $purchaseAllocations, $receiptAllocations, $voucherAllocations
        ) {
            $type = null;
            $document = null;
            $particulars = null;
            $particularsAr = null;
            $docNumber = $line->entry_number;
            $docAmount = null;
            $settledAmount = null;
            $remainingAmount = null;
            $paymentSource = null;
            $partyName = null;
            $status = $line->entry_status ?? 'posted';
            $reversalReason = null;
            $details = [];
            $allocations = [];
            $date = $line->entry_date;
            $viewUrl = null;
            $printUrl = null;

            $isRevised = false;
            $revisionsList = [];
            $firstRevision = null;
            $originalDate = null;
            $originalAmount = null;
            $revisionDelta = 0.0;
            $revisionChainId = null;
            $sourceJournalId = $line->journal_entry_id;
            $reversalJournalId = null;
            $replacementJournalId = $line->journal_entry_id;

            if ($line->source_type === SalesBill::class) {
                $document = $sales->get($line->source_id);
                if ($document) {
                    $type = 'sales';
                    $docNumber = $document->internal_number;
                    $partyName = $document->customer?->name;
                    $date = $document->bill_date?->toDateString() ?? $line->entry_date;
                    $docAmount = (float) $document->total;
                    $allocs = $salesAllocations->get($document->id, collect())->all();
                    $allocations = array_map(fn ($a) => (array) $a, $allocs);
                    $allocatedSum = array_sum(array_column($allocations, 'amount'));
                    $settledAmount = round((float) $document->paid_amount + $allocatedSum, 2);
                    $remainingAmount = round(max(0, $docAmount - $settledAmount), 2);
                    $paymentSource = $document->cashbox?->name ?? $document->bank?->name;
                    $status = $document->status;
                    $reversalReason = $document->reversal_reason ?? null;

                    $isRevised = $document->revisions->isNotEmpty();
                    if ($isRevised) {
                        $firstRevision = $document->revisions->first();
                        $revisionsList = $document->revisions->map(function ($rev) use ($company) {
                            $before = is_string($rev->before_data) ? json_decode($rev->before_data, true) : (array) ($rev->before_data ?? []);
                            $after = is_string($rev->after_data) ? json_decode($rev->after_data, true) : (array) ($rev->after_data ?? []);
                            $origJournal = $rev->original_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->original_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;
                            $revJournal = $rev->reversal_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->reversal_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;
                            $replJournal = $rev->replacement_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->replacement_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;

                            $origAmt = (float) ($rev->original_amount ?? $before['total'] ?? 0);
                            $revAmt = (float) ($rev->revised_amount ?? $after['total'] ?? 0);
                            $delta = (float) ($rev->delta_amount ?? round($revAmt - $origAmt, 2));

                            return [
                                'id' => $rev->id,
                                'revision_chain_id' => $rev->revision_chain_id,
                                'reason' => $rev->reason,
                                'created_at' => $rev->created_at?->toDateTimeString(),
                                'user_name' => $rev->user?->name ?? '—',
                                'original_amount' => $origAmt,
                                'revised_amount' => $revAmt,
                                'delta_amount' => $delta,
                                'original_journal_number' => $origJournal?->entry_number,
                                'reversal_journal_number' => $revJournal?->entry_number,
                                'replacement_journal_number' => $replJournal?->entry_number,
                            ];
                        })->values()->all();

                        $revisionChainId = $document->revision_chain_id ?: ('sales:'.$document->id);
                        $originalAmount = (float) ($firstRevision->original_amount ?? ($firstRevision->before_data['total'] ?? $docAmount));
                        $revisionDelta = round($docAmount - $originalAmount, 2);
                        $originalDate = $firstRevision->before_data['bill_date'] ?? $date;
                        $reversalJournalId = $document->revisions->last()?->reversal_journal_entry_id;
                    }

                    $particulars = ($isRevised ? 'Sales invoice (Amended) · ' : 'Sales invoice · ').$docNumber.($partyName ? ' · '.$partyName : '');
                    $particularsAr = ($isRevised ? 'فاتورة بيع (معدلة) · ' : 'فاتورة بيع · ').$docNumber.($partyName ? ' · '.$partyName : '');
                    $viewUrl = route('company.sales.show', ['bill' => $document->id]);
                    $printUrl = route('company.sales.print', ['bill' => $document->id, 'mode' => 'invoice']);

                    $details = $document->lines->map(fn ($item) => [
                        'product' => $item->product?->name,
                        'weight' => (float) ($item->actual_weight ?? $item->factory_weight ?? 0),
                        'factory_weight' => (float) ($item->factory_weight ?? 0),
                        'actual_weight' => (float) ($item->actual_weight ?? 0),
                        'unit_price' => (float) ($item->unit_price ?? 0),
                        'value' => (float) ($item->line_total ?? 0),
                        'packages' => (float) ($item->packages ?? 0),
                    ])->values()->all();
                    $line->weight = round(array_sum(array_column($details, 'weight')), 3);
                    $line->unit_price = count($details) === 1 ? $details[0]['unit_price'] : null;
                    $line->value = round(array_sum(array_column($details, 'value')), 2);
                }
            } elseif ($line->source_type === PurchaseBill::class) {
                $document = $purchases->get($line->source_id);
                if ($document) {
                    $type = 'purchase';
                    $docNumber = $document->internal_number;
                    $partyName = $document->supplier?->name;
                    $date = $document->supplier_bill_date?->toDateString() ?? $line->entry_date;
                    $docAmount = (float) $document->total;
                    $allocs = $purchaseAllocations->get($document->id, collect())->all();
                    $allocations = array_map(fn ($a) => (array) $a, $allocs);
                    $allocatedSum = array_sum(array_column($allocations, 'amount'));
                    $settledAmount = round((float) $document->paid_amount + $allocatedSum, 2);
                    $remainingAmount = round(max(0, $docAmount - $settledAmount), 2);
                    $paymentSource = $document->cashbox?->name ?? $document->bank?->name;
                    $status = $document->status;
                    $reversalReason = $document->reversal_reason ?? null;

                    $isRevised = $document->revisions->isNotEmpty();
                    if ($isRevised) {
                        $firstRevision = $document->revisions->first();
                        $revisionsList = $document->revisions->map(function ($rev) use ($company) {
                            $before = is_string($rev->before_data) ? json_decode($rev->before_data, true) : (array) ($rev->before_data ?? []);
                            $after = is_string($rev->after_data) ? json_decode($rev->after_data, true) : (array) ($rev->after_data ?? []);
                            $origJournal = $rev->original_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->original_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;
                            $revJournal = $rev->reversal_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->reversal_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;
                            $replJournal = $rev->replacement_journal_entry_id ? DB::table('journal_entries')->where('company_id', $company->id)->where('id', $rev->replacement_journal_entry_id)->first(['id', 'entry_number', 'entry_date']) : null;

                            $origAmt = (float) ($rev->original_amount ?? $before['total'] ?? 0);
                            $revAmt = (float) ($rev->revised_amount ?? $after['total'] ?? 0);
                            $delta = (float) ($rev->delta_amount ?? round($revAmt - $origAmt, 2));

                            return [
                                'id' => $rev->id,
                                'revision_chain_id' => $rev->revision_chain_id,
                                'reason' => $rev->reason,
                                'created_at' => $rev->created_at?->toDateTimeString(),
                                'user_name' => $rev->user?->name ?? '—',
                                'original_amount' => $origAmt,
                                'revised_amount' => $revAmt,
                                'delta_amount' => $delta,
                                'original_journal_number' => $origJournal?->entry_number,
                                'reversal_journal_number' => $revJournal?->entry_number,
                                'replacement_journal_number' => $replJournal?->entry_number,
                            ];
                        })->values()->all();

                        $revisionChainId = $document->revision_chain_id ?: ('purchase:'.$document->id);
                        $originalAmount = (float) ($firstRevision->original_amount ?? ($firstRevision->before_data['total'] ?? $docAmount));
                        $revisionDelta = round($docAmount - $originalAmount, 2);
                        $originalDate = $firstRevision->before_data['supplier_bill_date'] ?? $date;
                        $reversalJournalId = $document->revisions->last()?->reversal_journal_entry_id;
                    }

                    $particulars = ($isRevised ? 'Purchase bill (Amended) · ' : 'Purchase bill · ').$docNumber.($partyName ? ' · '.$partyName : '');
                    $particularsAr = ($isRevised ? 'فاتورة شراء (معدلة) · ' : 'فاتورة شراء · ').$docNumber.($partyName ? ' · '.$partyName : '');
                    $viewUrl = route('company.purchase.show', ['bill' => $document->id]);
                    $printUrl = route('company.purchase.print', ['bill' => $document->id, 'mode' => 'invoice']);

                    $details = $document->lines->map(fn ($item) => [
                        'product' => $item->product?->name,
                        'weight' => (float) ($item->actual_weight ?? $item->factory_weight ?? 0),
                        'factory_weight' => (float) ($item->factory_weight ?? 0),
                        'actual_weight' => (float) ($item->actual_weight ?? 0),
                        'unit_price' => (float) ($item->unit_price ?? 0),
                        'value' => (float) ($item->line_total ?? 0),
                        'packages' => (float) ($item->packages ?? 0),
                    ])->values()->all();
                    $line->weight = round(array_sum(array_column($details, 'weight')), 3);
                    $line->unit_price = count($details) === 1 ? $details[0]['unit_price'] : null;
                    $line->value = round(array_sum(array_column($details, 'value')), 2);
                }
            } elseif ($line->source_type === Receipt::class) {
                $document = $receipts->get($line->source_id);
                if ($document) {
                    $type = 'receipt';
                    $docNumber = $document->receipt_number;
                    $partyName = $document->party?->name;
                    $date = $document->receipt_date?->toDateString() ?? $line->entry_date;
                    $docAmount = (float) $document->amount;
                    $allocs = $receiptAllocations->get($document->id, collect())->all();
                    $allocations = array_map(fn ($a) => (array) $a, $allocs);
                    $settledAmount = round(array_sum(array_column($allocations, 'amount')), 2);
                    $remainingAmount = round(max(0, $docAmount - $settledAmount), 2);
                    $paymentSource = $document->cashbox?->name ?? $document->bank?->name;
                    $status = $document->status;
                    $reversalReason = $document->reversal_reason ?? null;
                    $particulars = 'Customer receipt · '.$docNumber.($partyName ? ' · '.$partyName : '');
                    $particularsAr = 'إيصال تحصيل · '.$docNumber.($partyName ? ' · '.$partyName : '');
                    $viewUrl = route('company.receipt.show', ['document' => $document->id]);
                    $printUrl = route('company.receipt.print', ['document' => $document->id]);
                    $line->value = $docAmount;
                }
            } elseif ($line->source_type === PaymentVoucher::class) {
                $document = $vouchers->get($line->source_id);
                if ($document) {
                    $type = 'voucher';
                    $docNumber = $document->voucher_number;
                    $partyName = $document->party?->name;
                    $date = $document->voucher_date?->toDateString() ?? $line->entry_date;
                    $docAmount = (float) $document->amount;
                    $allocs = $voucherAllocations->get($document->id, collect())->all();
                    $allocations = array_map(fn ($a) => (array) $a, $allocs);
                    $settledAmount = round(array_sum(array_column($allocations, 'amount')), 2);
                    $remainingAmount = round(max(0, $docAmount - $settledAmount), 2);
                    $paymentSource = $document->cashbox?->name ?? $document->bank?->name;
                    $status = $document->status;
                    $reversalReason = $document->reversal_reason ?? null;
                    $particulars = 'Supplier payment · '.$docNumber.($partyName ? ' · '.$partyName : '');
                    $particularsAr = 'سند صرف · '.$docNumber.($partyName ? ' · '.$partyName : '');
                    $viewUrl = route('company.voucher.show', ['document' => $document->id]);
                    $printUrl = route('company.voucher.print', ['document' => $document->id]);
                    $line->value = $docAmount;
                }
            } elseif ($line->source_type === CustomerSupplier::class) {
                $partyDoc = $parties->get($line->source_id);
                $type = 'opening_balance';
                $partyName = $partyDoc?->name;
                $docAmount = max((float) $line->debit, (float) $line->credit);
                $particulars = 'Opening balance · '.($partyName ?? $line->entry_number);
                $particularsAr = 'رصيد افتتاحي · '.($partyName ?? $line->entry_number);
                $line->value = $docAmount;
            } elseif ($line->source_type === JournalEntry::class || str_starts_with((string) $line->description, 'Reversal of')) {
                $revDoc = $reversalEntries->get($line->source_id);
                $type = 'reversal';
                $docAmount = max((float) $line->debit, (float) $line->credit);
                $revReason = null;
                $linkedRev = DB::table('bill_revisions')
                    ->where('company_id', $company->id)
                    ->where('reversal_journal_entry_id', $line->journal_entry_id)
                    ->first();
                if ($linkedRev) {
                    $revReason = $linkedRev->reason;
                    $particulars = 'Reversal of '.($revDoc?->entry_number ?? 'journal').' (Amended: '.$linkedRev->reason.')';
                    $particularsAr = 'عكس قيد '.($revDoc?->entry_number ?? 'قيد').' (تعديل: '.$linkedRev->reason.')';
                } else {
                    $particulars = (string) ($line->description ?: ('Reversal of '.($revDoc?->entry_number ?? 'journal')));
                    $particularsAr = 'عكس قيد · '.($line->description ?: ($revDoc?->entry_number ?? 'قيد'));
                }
                $reversalReason = $revReason;
                $line->value = $docAmount;
            } else {
                $type = 'journal';
                $docAmount = max((float) $line->debit, (float) $line->credit);
                $note = $line->line_description ? ' · '.$line->line_description : ($line->description ? ' · '.$line->description : '');
                $particulars = 'Journal entry · '.$line->entry_number.$note;
                $particularsAr = 'قيد يومية · '.$line->entry_number.$note;
                $line->value = $docAmount;
            }

            if ($particulars === null) {
                $type = $type ?? 'journal';
                $docAmount = max((float) $line->debit, (float) $line->credit);
                $note = $line->line_description ? ' · '.$line->line_description : ($line->description ? ' · '.$line->description : '');
                $particulars = (string) ($line->description ?: ('Journal entry · '.$line->entry_number.$note));
                $particularsAr = (string) ($line->description ?: ('قيد يومية · '.$line->entry_number.$note));
                $line->value = $docAmount;
            }

            $line->particulars = $particulars;
            $line->particulars_ar = $particularsAr;
            $line->document_type = $type;
            $line->document_number = $docNumber;
            $line->document_amount = $docAmount;
            $line->settled_amount = $settledAmount;
            $line->remaining_amount = $remainingAmount;
            $line->details = $details;
            $line->invoice_details = $details;

            $line->is_revised = $isRevised;
            $line->revision_chain_id = $revisionChainId;
            $line->revision_count = count($revisionsList);
            $line->original_amount = $originalAmount;
            $line->current_amount = $docAmount;
            $line->revision_delta = $revisionDelta;
            $line->original_date = $originalDate;
            $line->current_date = $date;
            $line->revisions = $revisionsList;
            $line->logical_document_id = $document ? ($type.':'.$document->id) : null;
            $line->current_document_id = $document?->id;
            $line->source_journal_id = $sourceJournalId;
            $line->reversal_journal_id = $reversalJournalId;
            $line->replacement_journal_id = $replacementJournalId;

            $line->source_document = [
                'kind' => $type,
                'title' => $docNumber,
                'date' => $date,
                'amount' => $docAmount,
                'paid_amount' => $settledAmount,
                'remaining_amount' => $remainingAmount,
                'payment_source' => $paymentSource,
                'party' => $partyName,
                'status' => $status,
                'notes' => $document?->notes ?? $line->description,
                'reversal_reason' => $reversalReason,
                'weight' => $line->weight ?? null,
                'unit_price' => $line->unit_price ?? null,
                'value' => $line->value ?? $docAmount,
                'view_url' => $viewUrl,
                'print_url' => $printUrl,
                'details' => $details,
                'allocations' => $allocations,
                'is_revised' => $isRevised,
                'revision_chain_id' => $revisionChainId,
                'revision_count' => count($revisionsList),
                'original_amount' => $originalAmount,
                'current_amount' => $docAmount,
                'revision_delta' => $revisionDelta,
                'original_date' => $originalDate,
                'current_date' => $date,
                'revisions' => $revisionsList,
                'logical_document_id' => $document ? ($type.':'.$document->id) : null,
                'current_document_id' => $document?->id,
                'source_journal_id' => $sourceJournalId,
                'reversal_journal_id' => $reversalJournalId,
                'replacement_journal_id' => $replacementJournalId,
            ];

            return $line;
        }));
    }

    private function lineTotals(Company $company, ?string $from = null, ?string $to = null): Builder
    {
        return DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.company_id', $company->id)
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->when($from, fn ($query) => $query->whereDate('entries.entry_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('entries.entry_date', '<=', $to))
            ->groupBy('lines.account_id')
            ->select('lines.account_id')
            ->selectRaw('SUM(lines.debit) as debit_total')
            ->selectRaw('SUM(lines.credit) as credit_total');
    }

    private function sourceUrl(?string $sourceType, mixed $sourceId): ?string
    {
        if (! $sourceType || ! $sourceId) {
            return null;
        }

        return match ($sourceType) {
            Receipt::class => route('company.receipt.show', ['document' => $sourceId]),
            PaymentVoucher::class => route('company.voucher.show', ['document' => $sourceId]),
            PurchaseBill::class => route('company.purchase.show', ['bill' => $sourceId]),
            SalesBill::class => route('company.sales.show', ['bill' => $sourceId]),
            default => null,
        };
    }
}
