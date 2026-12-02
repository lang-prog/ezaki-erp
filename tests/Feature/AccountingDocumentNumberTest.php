<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\User;
use App\Services\AccountingFoundationService;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountingDocumentNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_journal_numbers_use_highest_numeric_suffix_scoped_by_company_prefix_and_document_year(): void
    {
        [$company, $actor] = $this->companyAndActor('number-a');
        [$otherCompany, $otherActor] = $this->companyAndActor('number-b');
        $foundation = app(AccountingFoundationService::class);
        $foundation->seedCompany($company, $actor);
        $foundation->seedCompany($otherCompany, $otherActor);
        $period2026 = $this->periodFor($company, 2026);
        $period2025 = $foundation->createPeriod($company, '2025', '2025-01-01', '2025-12-31');
        $otherPeriod2026 = $this->periodFor($otherCompany, 2026);

        $importedEntries = [];
        for ($number = 1; $number <= 129; $number++) {
            if ($number === 25) {
                continue;
            }
            $importedEntries[] = $this->journalRow($company, $actor, $period2026, sprintf('JE-2026-%06d', $number));
        }
        DB::table('journal_entries')->insert($importedEntries);
        DB::table('journal_entries')->insert($this->journalRow(
            $company,
            $actor,
            $period2026,
            'JE-2026-000130',
            'Opening balance - ترانس سبلاي',
            'App\\Models\\CustomerSupplier',
            910,
            263,
        ));
        DB::table('journal_entries')->insert($this->journalRow(
            $company,
            $actor,
            $period2026,
            'JE-2026-IMPORTED',
        ));
        DB::table('journal_entries')->insert($this->journalRow($company, $actor, $period2025, 'JE-2025-000700'));
        DB::table('journal_entries')->where('company_id', $company->id)->where('entry_number', 'JE-2025-000700')->update(['status' => 'cancelled']);
        DB::table('journal_entries')->insert($this->journalRow($otherCompany, $otherActor, $otherPeriod2026, 'JE-2026-000999'));

        $debit = Account::query()->where('company_id', $company->id)->where('code', '1.2')->firstOrFail();
        $credit = Account::query()->where('company_id', $company->id)->where('code', '3.1')->firstOrFail();
        $accounting = app(AccountingService::class);
        $entry2026 = $accounting->postOperationalJournal($company, $actor, '2026-06-15', 'After imported opening balances', 'test', 1, [
            ['account_id' => $debit->id, 'debit' => 100, 'credit' => 0, 'description' => 'Debit'],
            ['account_id' => $credit->id, 'debit' => 0, 'credit' => 100, 'description' => 'Credit'],
        ]);
        $entry2025 = $accounting->postOperationalJournal($company, $actor, '2025-06-15', 'Prior fiscal year', 'test', 2, [
            ['account_id' => $debit->id, 'debit' => 100, 'credit' => 0, 'description' => 'Debit'],
            ['account_id' => $credit->id, 'debit' => 0, 'credit' => 100, 'description' => 'Credit'],
        ]);
        $otherDebit = Account::query()->where('company_id', $otherCompany->id)->where('code', '1.2')->firstOrFail();
        $otherCredit = Account::query()->where('company_id', $otherCompany->id)->where('code', '3.1')->firstOrFail();
        $otherEntry = $accounting->postOperationalJournal($otherCompany, $otherActor, '2026-06-15', 'Other company', 'test', 3, [
            ['account_id' => $otherDebit->id, 'debit' => 100, 'credit' => 0, 'description' => 'Debit'],
            ['account_id' => $otherCredit->id, 'debit' => 0, 'credit' => 100, 'description' => 'Credit'],
        ]);

        $this->assertSame('JE-2026-000131', $entry2026->entry_number);
        $this->assertSame('JE-2025-000701', $entry2025->entry_number);
        $this->assertSame('JE-2026-001000', $otherEntry->entry_number);
        $this->assertSame(100.0, (float) $entry2026->lines->sum('debit'));
        $this->assertSame(100.0, (float) $entry2026->lines->sum('credit'));
    }

    public function test_receipt_and_payment_voucher_numbers_use_their_own_table_and_document_date(): void
    {
        [$company, $actor] = $this->companyAndActor('payment-number');
        $foundation = app(AccountingFoundationService::class);
        $foundation->seedCompany($company, $actor);
        $foundation->createPeriod($company, '2025', '2025-01-01', '2025-12-31');
        $accounting = app(AccountingService::class);
        $asset = Account::query()->where('company_id', $company->id)->where('code', '1.2')->firstOrFail();
        $liability = Account::query()->where('company_id', $company->id)->where('code', '2.1')->firstOrFail();
        $customer = $accounting->createParty($company, $actor, [
            'name' => 'Number Test Customer', 'parent_account_id' => $asset->id,
            'is_customer' => true, 'is_supplier' => false, 'opening_balance' => 0,
        ]);
        $supplier = $accounting->createParty($company, $actor, [
            'name' => 'Number Test Supplier', 'parent_account_id' => $liability->id,
            'is_customer' => false, 'is_supplier' => true, 'opening_balance' => 0,
        ]);
        $cashbox = $accounting->createCashbox($company, $actor, 'Number test cashbox');

        $receipt = $accounting->receive($company, $actor, [
            'party_id' => $customer->id, 'cashbox_id' => $cashbox->id,
            'receipt_date' => '2025-06-15', 'amount' => 25,
        ]);
        $voucher = $accounting->paySupplier($company, $actor, [
            'party_id' => $supplier->id, 'cashbox_id' => $cashbox->id,
            'voucher_date' => '2025-06-15', 'amount' => 25,
        ]);

        $this->assertSame('RCT-2025-000001', $receipt->receipt_number);
        $this->assertSame('PV-2025-000001', $voucher->voucher_number);
        $this->assertSame('JE-2025-000001', DB::table('journal_entries')->where('id', $receipt->journal_entry_id)->value('entry_number'));
        $this->assertSame('JE-2025-000002', DB::table('journal_entries')->where('id', $voucher->journal_entry_id)->value('entry_number'));
    }

    private function companyAndActor(string $key): array
    {
        $company = Company::query()->create(['name' => "Document Number {$key}", 'status' => 'active']);
        $actor = User::query()->create([
            'name' => "Document Number Actor {$key}",
            'email' => "{$key}@example.test",
            'password' => 'password',
            'company_id' => $company->id,
            'account_type' => 'company',
            'status' => 'active',
        ]);

        return [$company, $actor];
    }

    private function periodFor(Company $company, int $year): FiscalPeriod
    {
        return FiscalPeriod::query()->firstOrCreate(
            ['company_id' => $company->id, 'name' => (string) $year],
            ['starts_on' => "{$year}-01-01", 'ends_on' => "{$year}-12-31", 'status' => 'open'],
        );
    }

    private function journalRow(
        Company $company,
        User $actor,
        FiscalPeriod $period,
        string $number,
        string $description = 'Imported opening balance',
        ?string $sourceType = 'App\\Models\\CustomerSupplier',
        ?int $sourceId = 1,
        ?int $id = null,
    ): array {
        $now = now();

        return array_filter([
            'id' => $id,
            'company_id' => $company->id,
            'fiscal_period_id' => $period->id,
            'created_by' => $actor->id,
            'entry_number' => $number,
            'entry_date' => $period->starts_on->toDateString(),
            'description' => $description,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'status' => 'posted',
            'posted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], fn ($value): bool => $value !== null);
    }
}
