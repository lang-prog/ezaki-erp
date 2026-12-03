<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountingFoundationService;
use App\Services\AccountingService;
use App\Services\CompanyProvisioningService;
use App\Services\CompanyStructureService;
use App\Services\InventoryService;
use App\Services\OperationsService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PartyArchiveSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_archive_and_restore_customers_and_suppliers_without_removing_history(): void
    {
        $context = $this->tenant('archive-restore');
        $accounting = app(AccountingService::class);
        $sales = app(OperationsService::class)->saveSales($context['company'], $context['user'], $this->salesPayload($context, 'SALE-ORIGINAL'), true);
        $purchase = app(OperationsService::class)->savePurchase($context['company'], $context['user'], $this->purchasePayload($context, 'PURCHASE-ORIGINAL'), true);
        $receipt = $accounting->receive($context['company'], $context['user'], [
            'party_id' => $context['customer']->id, 'cashbox_id' => $context['cashbox']->id, 'receipt_date' => '2026-06-02', 'amount' => 25,
        ]);
        $voucher = $accounting->paySupplier($context['company'], $context['user'], [
            'party_id' => $context['supplier']->id, 'cashbox_id' => $context['cashbox']->id, 'voucher_date' => '2026-06-02', 'amount' => 25,
        ]);
        $customerAccountId = $context['customer']->account_id;
        $supplierAccountId = $context['supplier']->account_id;

        $this->actingAs($context['user']);
        $this->postJson("/api/v1/parties/{$context['customer']->id}/archive", ['reason' => 'No longer trading'])->assertOk();
        $this->postJson("/api/v1/parties/{$context['supplier']->id}/archive", ['reason' => 'Supplier relationship ended'])->assertOk();

        $this->assertDatabaseHas('customer_suppliers', ['id' => $context['customer']->id, 'status' => 'archived']);
        $this->assertDatabaseHas('customer_suppliers', ['id' => $context['supplier']->id, 'status' => 'archived']);
        $this->assertDatabaseHas('accounts', ['id' => $customerAccountId, 'company_id' => $context['company']->id]);
        $this->assertDatabaseHas('accounts', ['id' => $supplierAccountId, 'company_id' => $context['company']->id]);
        $this->assertDatabaseHas('sales_bills', ['id' => $sales->id, 'journal_entry_id' => $sales->journal_entry_id]);
        $this->assertDatabaseHas('purchase_bills', ['id' => $purchase->id, 'journal_entry_id' => $purchase->journal_entry_id]);
        $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'journal_entry_id' => $receipt->journal_entry_id]);
        $this->assertDatabaseHas('payment_vouchers', ['id' => $voucher->id, 'journal_entry_id' => $voucher->journal_entry_id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'parties.archived', 'company_id' => $context['company']->id, 'user_id' => $context['user']->id, 'reason' => 'No longer trading']);

        $this->getJson('/api/v1/parties?q=Customer%20Co')->assertOk()->assertJsonMissing(['name' => 'Customer Co']);
        $this->get('/operations/purchase/create')->assertOk()->assertInertia(fn ($page) => $page->where('parties', fn ($parties) => collect($parties)->doesntContain(fn ($party) => (int) $party['id'] === (int) $context['supplier']->id)));
        $this->get('/operations/sales/create')->assertOk()->assertInertia(fn ($page) => $page->where('parties', fn ($parties) => collect($parties)->doesntContain(fn ($party) => (int) $party['id'] === (int) $context['customer']->id)));
        $this->get('/reports/account-statement?account_id='.$customerAccountId)->assertOk();
        $this->assertSame(4, DB::table('journal_entries')->whereIn('id', [$sales->journal_entry_id, $purchase->journal_entry_id, $receipt->journal_entry_id, $voucher->journal_entry_id])->count());

        $this->postJson("/api/v1/parties/{$context['customer']->id}/restore", ['reason' => 'Relationship renewed'])->assertOk();
        $this->assertDatabaseHas('customer_suppliers', ['id' => $context['customer']->id, 'status' => 'active']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'parties.restored', 'company_id' => $context['company']->id, 'reason' => 'Relationship renewed']);
        $this->assertDatabaseHas('sales_bills', ['id' => $sales->id, 'journal_entry_id' => $sales->journal_entry_id]);
        $this->assertDatabaseHas('journal_entries', ['id' => $sales->journal_entry_id, 'status' => 'posted']);
    }

    public function test_archived_parties_cannot_be_used_in_new_bills_or_money_documents_and_other_users_are_forbidden(): void
    {
        $context = $this->tenant('archive-access');
        $draftSales = app(OperationsService::class)->saveSales($context['company'], $context['user'], $this->salesPayload($context, 'DRAFT-ARCH-SALE'));
        $draftPurchase = app(OperationsService::class)->savePurchase($context['company'], $context['user'], $this->purchasePayload($context, 'DRAFT-ARCH-PURCHASE'));
        $stockMovementsBefore = DB::table('stock_movements')->where('company_id', $context['company']->id)->count();
        $journalsBefore = DB::table('journal_entries')->where('company_id', $context['company']->id)->count();
        app(AccountingService::class)->archiveParty($context['company'], $context['customer'], $context['user']);
        app(AccountingService::class)->archiveParty($context['company'], $context['supplier'], $context['user']);
        $operations = app(OperationsService::class);
        $accounting = app(AccountingService::class);

        try {
            $operations->approveSales($context['company'], $context['user'], $draftSales);
            $this->fail('A draft sale must not be approved after its customer is archived.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseHas('sales_bills', ['id' => $draftSales->id, 'status' => 'draft']);
        }

        try {
            $operations->approvePurchase($context['company'], $context['user'], $draftPurchase);
            $this->fail('A draft purchase must not be approved after its supplier is archived.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseHas('purchase_bills', ['id' => $draftPurchase->id, 'status' => 'draft']);
        }

        try {
            $operations->saveSales($context['company'], $context['user'], $this->salesPayload($context, 'ARCH-BLOCKED-SALE'));
            $this->fail('Sales creation must reject an archived customer.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, DB::table('sales_bills')->where('customer_bill_number', 'ARCH-BLOCKED-SALE')->count());
        }

        try {
            $operations->savePurchase($context['company'], $context['user'], $this->purchasePayload($context, 'ARCH-BLOCKED-PURCHASE'));
            $this->fail('Purchase creation must reject an archived supplier.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, DB::table('purchase_bills')->where('supplier_bill_number', 'ARCH-BLOCKED-PURCHASE')->count());
        }

        try {
            $accounting->receive($context['company'], $context['user'], ['party_id' => $context['customer']->id, 'cashbox_id' => $context['cashbox']->id, 'receipt_date' => '2026-06-03', 'amount' => 10]);
            $this->fail('A receipt must reject an archived customer.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, DB::table('receipts')->where('party_id', $context['customer']->id)->count());
        }

        try {
            $accounting->paySupplier($context['company'], $context['user'], ['party_id' => $context['supplier']->id, 'cashbox_id' => $context['cashbox']->id, 'voucher_date' => '2026-06-03', 'amount' => 10]);
            $this->fail('A payment voucher must reject an archived supplier.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, DB::table('payment_vouchers')->where('party_id', $context['supplier']->id)->count());
        }

        $this->assertSame($stockMovementsBefore, DB::table('stock_movements')->where('company_id', $context['company']->id)->count());
        $this->assertSame($journalsBefore, DB::table('journal_entries')->where('company_id', $context['company']->id)->count());

        $limited = $this->limitedUser($context['company'], 'archive-forbidden');
        $this->actingAs($limited)->postJson("/api/v1/parties/{$context['customer']->id}/restore")->assertForbidden();
    }

    public function test_party_archive_routes_are_tenant_scoped(): void
    {
        $context = $this->tenant('archive-own');
        $foreign = $this->tenant('archive-foreign');

        $this->actingAs($context['user'])
            ->postJson("/api/v1/parties/{$foreign['customer']->id}/archive")
            ->assertNotFound();

        $this->assertDatabaseHas('customer_suppliers', ['id' => $foreign['customer']->id, 'company_id' => $foreign['company']->id, 'status' => 'active']);
    }

    public function test_party_search_supports_arabic_english_phone_status_and_query_preserving_pagination(): void
    {
        $context = $this->tenant('party-search');
        $accounting = app(AccountingService::class);
        $assets = Account::query()->where('company_id', $context['company']->id)->where('code', '1.2')->firstOrFail();
        $liabilities = Account::query()->where('company_id', $context['company']->id)->where('code', '2.1')->firstOrFail();
        $arabic = $accounting->createParty($context['company'], $context['user'], [
            'parent_account_id' => $assets->id, 'name' => 'عميل بحث عربي', 'is_customer' => true, 'is_supplier' => false, 'opening_balance' => 0,
        ]);
        $english = $accounting->createParty($context['company'], $context['user'], [
            'parent_account_id' => $liabilities->id, 'name' => 'Supplier Search English', 'phone' => '0119876543', 'is_customer' => false, 'is_supplier' => true, 'opening_balance' => 0,
        ]);
        $this->actingAs($context['user']);

        $this->get('/customers?q='.urlencode('بحث عربي').'&status=active')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('reportRows.data.0.name', $arabic->name));
        $this->get('/suppliers?q=0119876543&status=active')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('reportRows.data.0.name', $english->name));
        $this->get('/parties?q=Supplier%20Search%20English&status=active')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('reportRows.data.0.name', $english->name)
                ->where('reportRows.data.0.account.code', $english->account->code));

        for ($index = 1; $index <= 26; $index++) {
            $accounting->createParty($context['company'], $context['user'], [
                'parent_account_id' => $assets->id, 'name' => sprintf('Find Me Customer %02d', $index),
                'is_customer' => true, 'is_supplier' => false, 'opening_balance' => 0,
            ]);
        }
        $archived = $accounting->createParty($context['company'], $context['user'], [
            'parent_account_id' => $assets->id, 'name' => 'Find Me Archived Customer', 'is_customer' => true, 'is_supplier' => false, 'opening_balance' => 0,
        ]);
        $accounting->archiveParty($context['company'], $archived, $context['user']);
        $filters = 'q=Find%20Me&status=active&from=2026-01-01&to=2026-12-31';
        $this->get("/customers?{$filters}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('reportRows.total', 26)
                ->has('reportRows.data', 25)
                ->where('reportRows.links', fn ($links) => collect($links)->contains(fn ($link) => str_contains((string) ($link['url'] ?? ''), 'q=Find%20Me') && str_contains((string) $link['url'], 'status=active'))));
        $this->get('/customers?q=Find%20Me&status=archived&from=2026-01-01&to=2026-12-31')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('reportRows.total', 1)->where('reportRows.data.0.status', 'archived'));
    }

    public function test_operations_tables_and_bill_details_expose_both_original_and_internal_numbers(): void
    {
        $context = $this->tenant('invoice-numbers');
        $purchase = app(OperationsService::class)->savePurchase($context['company'], $context['user'], $this->purchasePayload($context, 'SUPPLIER-INVOICE-99'), true);
        $sales = app(OperationsService::class)->saveSales($context['company'], $context['user'], $this->salesPayload($context, 'CUSTOMER-INVOICE-77'), true);
        $this->actingAs($context['user']);

        $this->get('/operations')->assertOk()->assertInertia(fn ($page) => $page
            ->where('purchases.data.0.internal_number', $purchase->internal_number)
            ->where('purchases.data.0.supplier_bill_number', 'SUPPLIER-INVOICE-99')
            ->where('sales.data.0.internal_number', $sales->internal_number)
            ->where('sales.data.0.customer_bill_number', 'CUSTOMER-INVOICE-77'));
        $this->get("/operations/purchase/{$purchase->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('document.internal_number', $purchase->internal_number)
            ->where('document.supplier_bill_number', 'SUPPLIER-INVOICE-99'));
        $this->get("/operations/sales/{$sales->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('document.internal_number', $sales->internal_number)
            ->where('document.customer_bill_number', 'CUSTOMER-INVOICE-77'));

        $this->get("/operations/purchase/{$purchase->id}/print?mode=invoice")
            ->assertOk()
            ->assertSee('رقم فاتورة المشتريات')
            ->assertSee('—');
    }

    private function tenant(string $key): array
    {
        $company = Company::query()->create(['name' => "Party Archive {$key}", 'status' => 'active']);
        $plan = Plan::query()->create(['code' => "party-{$key}", 'name' => "Party {$key}", 'duration' => 'yearly', 'price' => 1, 'limits' => [], 'is_active' => true]);
        Subscription::query()->create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        app(AccountingFoundationService::class)->seedCompany($company);
        $user = User::query()->create(['name' => "Owner {$key}", 'email' => "owner-{$key}@example.test", 'password' => 'password', 'company_id' => $company->id, 'account_type' => 'company', 'status' => 'active', 'email_verified_at' => now()]);

        $provisioning = app(CompanyProvisioningService::class);
        $provisioning->ensurePermissionCatalog();
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $company->id);
        $role = Role::query()->create(['name' => 'Company Owner', 'guard_name' => 'web', 'company_id' => $company->id]);
        $role->syncPermissions(Permission::query()->get());
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);

        $branch = app(CompanyStructureService::class)->createBranch($company, $user, ['code' => 'HQ', 'name' => 'Main Branch']);
        $warehouse = $branch->warehouses()->firstOrFail();
        $accounting = app(AccountingService::class);
        $supplierParent = Account::query()->where('company_id', $company->id)->where('code', '2.1')->firstOrFail();
        $customerParent = Account::query()->where('company_id', $company->id)->where('code', '1.2')->firstOrFail();
        $supplier = $accounting->createParty($company, $user, ['parent_account_id' => $supplierParent->id, 'name' => "Supplier {$key}", 'is_customer' => false, 'is_supplier' => true, 'opening_balance' => 0]);
        $customer = $accounting->createParty($company, $user, ['parent_account_id' => $customerParent->id, 'name' => "Customer {$key}", 'is_customer' => true, 'is_supplier' => false, 'opening_balance' => 0]);
        $cashbox = $accounting->createCashbox($company, $user, 'Primary Cashbox');
        $product = app(InventoryService::class)->createProduct($company, $user, ['warehouse_id' => $warehouse->id, 'sku' => "SKU-{$key}", 'name' => 'Test product', 'unit' => 'ton', 'minimum_stock' => 0, 'opening_balance' => 500]);

        return compact('company', 'user', 'branch', 'warehouse', 'supplier', 'customer', 'cashbox', 'product');
    }

    private function limitedUser(Company $company, string $key): User
    {
        return User::query()->create(['name' => 'Limited '.$key, 'email' => "{$key}@example.test", 'password' => 'password', 'company_id' => $company->id, 'account_type' => 'company', 'status' => 'active', 'email_verified_at' => now()]);
    }

    private function salesPayload(array $context, string $invoiceNumber): array
    {
        return [
            'branch_id' => $context['branch']->id, 'warehouse_id' => $context['warehouse']->id, 'customer_id' => $context['customer']->id,
            'customer_bill_number' => $invoiceNumber, 'bill_date' => '2026-06-01', 'total_actual_weight' => 4, 'payment_method' => 'credit', 'due_date' => '2026-07-01',
            'lines' => [['product_id' => $context['product']->id, 'actual_weight' => 4, 'unit_price' => 100]],
        ];
    }

    private function purchasePayload(array $context, string $invoiceNumber): array
    {
        return [
            'branch_id' => $context['branch']->id, 'warehouse_id' => $context['warehouse']->id, 'supplier_id' => $context['supplier']->id,
            'supplier_bill_number' => $invoiceNumber, 'supplier_bill_date' => '2026-06-01', 'total_factory_weight' => 10, 'total_actual_weight' => 9, 'total_packages' => 2,
            'payment_method' => 'credit', 'due_date' => '2026-07-01',
            'lines' => [['product_id' => $context['product']->id, 'factory_weight' => 10, 'actual_weight' => 9, 'packages' => 2, 'unit_price' => 100]],
        ];
    }
}
