<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\BillRevision;
use App\Models\Company;
use App\Models\CustomerSupplier;
use App\Models\Driver;
use App\Models\FleetExpense;
use App\Models\JournalEntry;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\PurchaseBill;
use App\Models\SalesBill;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationsService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly AccountingFoundationService $foundation,
        private readonly CompanyAccountingPolicyService $policies,
        private readonly InventoryValuationService $valuation,
        private readonly AuditRecorder $audit,
        private readonly InventoryProductResolver $productResolver,
    ) {}

    public function savePurchase(Company $company, User $actor, array $data, bool $approve = false): PurchaseBill
    {
        return DB::transaction(function () use ($company, $actor, $data, $approve): PurchaseBill {
            $supplier = CustomerSupplier::query()->where('company_id', $company->id)->where('is_supplier', true)->where('status', 'active')->lockForUpdate()->findOrFail((int) $data['supplier_id']);
            $this->validateHeader($data, true);
            $this->assertWarehouseBelongsToBranch($company, (int) $data['branch_id'], (int) $data['warehouse_id']);
            $this->duplicateCheck($company, 'purchase', $data, $data['id'] ?? null);
            $lines = $this->purchaseLines($company, $data['lines']);
            $totals = $this->purchaseTotals($company, $lines, $data);
            $payment = $this->paymentFields($company, $data, (float) $totals['total'], 'purchase');
            $bill = isset($data['id'])
                ? PurchaseBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($data['id'])
                : new PurchaseBill(['company_id' => $company->id, 'created_by' => $actor->id, 'internal_number' => $this->nextNumber($company, 'purchase_bills', 'PB')]);
            abort_if($bill->exists && $bill->status !== 'draft', 409, 'Only draft purchase bills can be edited.');
            $bill->fill([
                ...$totals, ...$payment,
                'branch_id' => $this->ownedId('branches', $company, (int) $data['branch_id']),
                'warehouse_id' => $this->ownedId('warehouses', $company, (int) $data['warehouse_id']),
                'supplier_id' => $supplier->id,
                'supplier_bill_number' => $data['supplier_bill_number'],
                'supplier_bill_date' => $data['supplier_bill_date'],
                'warehouse_entry_date' => $data['warehouse_entry_date'] ?? null,
                'vehicle_id' => $this->vehicleId($company, $data),
                ...$this->billTripFields($company, $data),
                'external_vehicle_plate' => $data['external_vehicle_plate'] ?? null,
                'external_driver_name' => $data['external_driver_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'draft',
            ]);
            $bill->save();
            if (! $bill->revision_chain_id) {
                $bill->forceFill(['revision_chain_id' => 'purchase:'.$bill->id])->save();
            }
            $bill->lines()->delete();
            foreach ($lines as $line) {
                $bill->lines()->create(['company_id' => $company->id, ...$line]);
            }
            $this->audit->record('purchase_bills.saved', $bill, $company->id, $actor->id);

            return $approve ? $this->approvePurchase($company, $actor, $bill) : $bill->load('lines');
        });
    }

    public function saveSales(Company $company, User $actor, array $data, bool $approve = false): SalesBill
    {
        return DB::transaction(function () use ($company, $actor, $data, $approve): SalesBill {
            $customer = CustomerSupplier::query()->where('company_id', $company->id)->where('is_customer', true)->where('status', 'active')->lockForUpdate()->findOrFail((int) $data['customer_id']);
            $this->validateHeader($data, false);
            $this->assertWarehouseBelongsToBranch($company, (int) $data['branch_id'], (int) $data['warehouse_id']);
            $this->duplicateCheck($company, 'sales', $data, $data['id'] ?? null);
            $lines = $this->salesLines($company, $data['lines']);
            $totals = $this->salesTotals($company, $lines, $data);
            if ((float) ($totals['discount'] ?? 0) > 0 && ! $this->canDiscount($actor)) {
                throw ValidationException::withMessages(['discount' => 'Discounts require owner or accounts manager authorization.']);
            }
            $payment = $this->paymentFields($company, $data, (float) $totals['total'], 'sales');
            $this->creditCheck($company, $customer, $payment, (float) $totals['total']);
            $bill = isset($data['id'])
                ? SalesBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($data['id'])
                : new SalesBill(['company_id' => $company->id, 'created_by' => $actor->id, 'internal_number' => $this->nextNumber($company, 'sales_bills', 'SB')]);
            abort_if($bill->exists && $bill->status !== 'draft', 409, 'Only draft sales bills can be edited.');
            $bill->fill([
                ...$totals, ...$payment,
                'branch_id' => $this->ownedId('branches', $company, (int) $data['branch_id']),
                'warehouse_id' => $this->ownedId('warehouses', $company, (int) $data['warehouse_id']),
                'customer_id' => $customer->id,
                'customer_bill_number' => $data['customer_bill_number'],
                'bill_date' => $data['bill_date'],
                'vehicle_id' => $this->vehicleId($company, $data),
                ...$this->billTripFields($company, $data),
                'external_vehicle_plate' => $data['external_vehicle_plate'] ?? null,
                'external_driver_name' => $data['external_driver_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'draft',
            ]);
            $bill->save();
            if (! $bill->revision_chain_id) {
                $bill->forceFill(['revision_chain_id' => 'sales:'.$bill->id])->save();
            }
            $bill->lines()->delete();
            foreach ($lines as $line) {
                $bill->lines()->create(['company_id' => $company->id, ...$line]);
            }
            $this->audit->record('sales_bills.saved', $bill, $company->id, $actor->id);

            return $approve ? $this->approveSales($company, $actor, $bill) : $bill->load('lines');
        });
    }

    public function approvePurchase(Company $company, User $actor, PurchaseBill $bill): PurchaseBill
    {
        return DB::transaction(function () use ($company, $actor, $bill): PurchaseBill {
            $bill = PurchaseBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($bill->id);
            if ($bill->status === 'approved') {
                return $bill->load('lines');
            }
            $this->assertBill($company, $bill, 'draft');
            $bill->load('lines', 'supplier');
            CustomerSupplier::query()->where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->findOrFail($bill->supplier_id);
            $this->assertHeaderReconciles($company, $bill, true);
            $inventoryTotal = round((float) $bill->total - (float) $bill->vat_amount, 2);
            $allocated = 0.0;
            foreach ($bill->lines as $index => $line) {
                $lineValue = $index === $bill->lines->count() - 1
                    ? round($inventoryTotal - $allocated, 2)
                    : round($inventoryTotal * ((float) $line->line_total / max(0.01, (float) $bill->subtotal)), 2);
                $allocated += $lineValue;
                $quantity = $this->purchaseInventoryQuantity($company, $line);
                $this->valuation->receive($company, $actor, $bill->warehouse_id, $line->product_id, $quantity, $lineValue, PurchaseBill::class, $bill->id, 'purchase_in');
                $line->forceFill(['inventory_value' => $lineValue])->save();
            }
            $lines = $this->purchaseJournalLines($company, $bill);
            $entry = $this->accounting->postOperationalJournal($company, $actor, $bill->supplier_bill_date->toDateString(), 'Purchase '.$bill->internal_number, PurchaseBill::class, $bill->id, $lines);
            $bill->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'journal_entry_id' => $entry->id])->save();
            $this->recordPaymentAllocation($bill, 'purchase', $entry->id);
            $this->createTrip($company, $actor, $bill, 'purchase');
            $this->audit->record('purchase_bills.approved', $bill, $company->id, $actor->id, ['journal_entry_id' => $entry->id]);

            return $bill->fresh('lines');
        });
    }

    public function approveSales(Company $company, User $actor, SalesBill $bill): SalesBill
    {
        return DB::transaction(function () use ($company, $actor, $bill): SalesBill {
            $bill = SalesBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($bill->id);
            if ($bill->status === 'approved') {
                return $bill->load('lines');
            }
            $this->assertBill($company, $bill, 'draft');
            $bill->load('lines', 'customer');
            CustomerSupplier::query()->where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->findOrFail($bill->customer_id);
            $this->assertHeaderReconciles($company, $bill, false);
            $cost = 0.0;
            foreach ($bill->lines as $line) {
                $lineCost = $this->valuation->issue($company, $actor, $bill->warehouse_id, $line->product_id, (float) $line->actual_weight, SalesBill::class, $bill->id, 'sale_out');
                $line->forceFill(['inventory_cost' => $lineCost])->save();
                $cost += $lineCost;
            }
            $lines = $this->salesJournalLines($company, $bill, round($cost, 2));
            $entry = $this->accounting->postOperationalJournal($company, $actor, $bill->bill_date->toDateString(), 'Sale '.$bill->internal_number, SalesBill::class, $bill->id, $lines);
            $bill->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'journal_entry_id' => $entry->id])->save();
            $this->recordPaymentAllocation($bill, 'sales', $entry->id);
            $this->createTrip($company, $actor, $bill, 'sales');
            $this->audit->record('sales_bills.approved', $bill, $company->id, $actor->id, ['journal_entry_id' => $entry->id, 'inventory_cost' => round($cost, 2)]);

            return $bill->fresh('lines');
        });
    }

    public function reversePurchase(Company $company, User $actor, PurchaseBill $bill, string $date): PurchaseBill
    {
        return $this->reverse($company, $actor, $bill, PurchaseBill::class, $date, true);
    }

    public function reverseSales(Company $company, User $actor, SalesBill $bill, string $date): SalesBill
    {
        return $this->reverse($company, $actor, $bill, SalesBill::class, $date, false);
    }

    public function updateVehicle(Company $company, User $actor, Vehicle $vehicle, array $data): Vehicle
    {
        abort_unless((int) $vehicle->company_id === (int) $company->id, 404);
        $data['branch_id'] = $this->fleetRelationId('branches', $company, $data['branch_id'] ?? null, true);
        $vehicle->fill($data)->save();
        $this->audit->record('vehicles.updated', $vehicle, $company->id, $actor->id);

        return $vehicle->fresh();
    }

    public function updateDriver(Company $company, User $actor, Driver $driver, array $data): Driver
    {
        abort_unless((int) $driver->company_id === (int) $company->id, 404);
        $driver->fill($data)->save();
        $this->audit->record('drivers.updated', $driver, $company->id, $actor->id);

        return $driver->fresh();
    }

    public function updateExpense(Company $company, User $actor, FleetExpense $expense, array $data): FleetExpense
    {
        abort_unless((int) $expense->company_id === (int) $company->id, 404);
        abort_if($expense->status !== 'draft', 409, 'Only draft expenses can be edited.');
        $data = $this->expenseRelations($company, $data);
        $expense->fill($data)->save();
        $this->audit->record('fleet_expenses.updated', $expense, $company->id, $actor->id);

        return $expense->fresh();
    }

    public function updateMaintenance(Company $company, User $actor, MaintenanceRecord $record, array $data): MaintenanceRecord
    {
        abort_unless((int) $record->company_id === (int) $company->id, 404);
        abort_if($record->status !== 'draft', 409, 'Only draft maintenance records can be edited.');
        $data['vehicle_id'] = $this->fleetRelationId('vehicles', $company, $data['vehicle_id']);
        $data = $this->settlementRelations($company, $data);
        $record->fill($data)->save();
        $this->audit->record('maintenance.updated', $record, $company->id, $actor->id);

        return $record->fresh();
    }

    public function createManualTrip(Company $company, User $actor, array $data): Trip
    {
        $data = $this->tripRelations($company, $data);
        $trip = Trip::query()->create(['company_id' => $company->id, ...$data, 'status' => 'draft']);
        $this->audit->record('trips.created', $trip, $company->id, $actor->id);

        return $trip;
    }

    public function approveTrip(Company $company, User $actor, Trip $trip): Trip
    {
        return DB::transaction(function () use ($company, $actor, $trip): Trip {
            $trip = Trip::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($trip->id);
            if ($trip->status === 'approved') {
                return $trip;
            }
            abort_if($trip->status !== 'draft', 409, 'Only draft trips can be approved.');
            $trip->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()])->save();
            $this->audit->record('trips.approved', $trip, $company->id, $actor->id);

            return $trip->fresh();
        });
    }

    public function reverseTrip(Company $company, User $actor, Trip $trip): Trip
    {
        return DB::transaction(function () use ($company, $actor, $trip): Trip {
            $trip = Trip::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($trip->id);
            if ($trip->status === 'reversed') {
                return $trip;
            }
            abort_if($trip->status !== 'approved', 409, 'Only approved trips can be reversed.');
            $trip->forceFill(['status' => 'reversed', 'reversed_by' => $actor->id, 'reversed_at' => now()])->save();
            $this->audit->record('trips.reversed', $trip, $company->id, $actor->id);

            return $trip->fresh();
        });
    }

    public function cancelTrip(Company $company, User $actor, Trip $trip): Trip
    {
        return DB::transaction(function () use ($company, $actor, $trip): Trip {
            $trip = Trip::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($trip->id);
            if ($trip->status === 'cancelled') {
                return $trip;
            }
            abort_if($trip->status !== 'draft', 409, 'Only draft trips can be cancelled.');
            $trip->forceFill(['status' => 'cancelled', 'cancelled_by' => $actor->id, 'cancelled_at' => now()])->save();
            $this->audit->record('trips.cancelled', $trip, $company->id, $actor->id);

            return $trip->fresh();
        });
    }

    public function updateTrip(Company $company, User $actor, Trip $trip, array $data): Trip
    {
        abort_unless((int) $trip->company_id === (int) $company->id, 404);
        abort_if($trip->status === 'approved', 409, 'Approved trips cannot be edited.');
        $data = $this->tripRelations($company, $data);
        $trip->fill($data)->save();
        $this->audit->record('trips.updated', $trip, $company->id, $actor->id);

        return $trip->fresh();
    }

    public function reverseExpense(Company $company, User $actor, FleetExpense $expense, string $date): FleetExpense
    {
        return DB::transaction(function () use ($company, $actor, $expense, $date): FleetExpense {
            $expense = FleetExpense::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($expense->id);
            if ($expense->status === 'reversed') {
                return $expense;
            }
            abort_if($expense->status !== 'approved' || ! $expense->journal_entry_id, 409, 'Only approved expenses can be reversed.');
            $reversal = $this->accounting->reverseJournal($company, $actor, JournalEntry::query()->where('company_id', $company->id)->findOrFail($expense->journal_entry_id), $date, true);
            $expense->forceFill(['status' => 'reversed'])->save();
            $this->audit->record('fleet_expenses.reversed', $expense, $company->id, $actor->id, ['reversal_entry_id' => $reversal->id]);

            return $expense->fresh();
        });
    }

    public function reverseMaintenance(Company $company, User $actor, MaintenanceRecord $record, string $date): MaintenanceRecord
    {
        return DB::transaction(function () use ($company, $actor, $record, $date): MaintenanceRecord {
            $record = MaintenanceRecord::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($record->id);
            if ($record->status === 'reversed') {
                return $record;
            }
            abort_if($record->status !== 'approved' || ! $record->journal_entry_id, 409, 'Only approved maintenance can be reversed.');
            $reversal = $this->accounting->reverseJournal($company, $actor, JournalEntry::query()->where('company_id', $company->id)->findOrFail($record->journal_entry_id), $date, true);
            $record->forceFill(['status' => 'reversed'])->save();
            $this->audit->record('maintenance.reversed', $record, $company->id, $actor->id, ['reversal_entry_id' => $reversal->id]);

            return $record->fresh();
        });
    }

    public function revise(Company $company, User $actor, string $type, int $id, array $data): mixed
    {
        return DB::transaction(function () use ($company, $actor, $type, $id, $data): mixed {
            $bill = $type === 'purchase'
                ? PurchaseBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($id)
                : SalesBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
            $this->assertBill($company, $bill, 'approved');
            throw_if(empty(trim((string) ($data['revision_reason'] ?? ''))), ValidationException::withMessages(['revision_reason' => 'A revision reason is required.']));

            $date = $type === 'purchase' ? $bill->supplier_bill_date->toDateString() : $bill->bill_date->toDateString();
            $this->foundation->openPeriodFor($company, $date);

            $before = $bill->load('lines')->toArray();
            $originalJournalId = $bill->journal_entry_id;
            $origTotal = (float) ($before['total'] ?? 0);

            $reversal = $this->unpostBill($company, $actor, $bill, $type === 'purchase', $date);
            $bill->forceFill(['status' => 'draft', 'journal_entry_id' => null, 'approved_at' => null, 'approved_by' => null])->save();

            $payload = [...$data, 'id' => $bill->id];
            $updated = $type === 'purchase'
                ? $this->savePurchase($company, $actor, $payload, true)
                : $this->saveSales($company, $actor, $payload, true);

            $revisedTotal = (float) $updated->total;
            $delta = round($revisedTotal - $origTotal, 2);
            $chainId = $bill->revision_chain_id ?: ($type.':'.$bill->id);

            // Reconcile payment allocations: check if paid + allocations exceed new total
            $activeAllocations = (float) DB::table('party_payment_allocations')
                ->where('company_id', $company->id)
                ->where('bill_type', $type)
                ->where('bill_id', $bill->id)
                ->where('status', 'posted')
                ->sum('amount');
            $maxAllowableOutstanding = round($revisedTotal - (float) $updated->paid_amount, 2);
            throw_if(
                $maxAllowableOutstanding < round($activeAllocations, 2),
                ValidationException::withMessages(['total' => 'Revised bill total cannot be less than already allocated payments ('.number_format($activeAllocations, 2).' EGP). Adjust payment allocations first.'])
            );

            $updated->forceFill([
                'revision_chain_id' => $chainId,
                'is_revised' => true,
                'revision_count' => (int) $bill->revision_count + 1,
            ])->save();

            $revision = BillRevision::query()->create([
                'company_id' => $company->id,
                'document_type' => $type,
                'document_id' => $id,
                'user_id' => $actor->id,
                'reason' => $data['revision_reason'],
                'before_data' => $before,
                'after_data' => $updated->load('lines')->toArray(),
                'revision_chain_id' => $chainId,
                'original_journal_entry_id' => $originalJournalId,
                'reversal_journal_entry_id' => $reversal->id,
                'replacement_journal_entry_id' => $updated->journal_entry_id,
                'original_amount' => $origTotal,
                'revised_amount' => $revisedTotal,
                'delta_amount' => $delta,
            ]);

            $this->audit->record('bills.revised', $revision, $company->id, $actor->id, [
                'document_type' => $type,
                'document_id' => $id,
                'reposted' => true,
                'revision_chain_id' => $chainId,
                'original_journal_id' => $originalJournalId,
                'reversal_journal_id' => $reversal->id,
                'replacement_journal_id' => $updated->journal_entry_id,
                'delta' => $delta,
            ]);

            return $updated;
        });
    }

    public function createVehicle(Company $company, User $actor, array $data): Vehicle
    {
        return DB::transaction(function () use ($company, $actor, $data): Vehicle {
            $data['branch_id'] = $this->fleetRelationId('branches', $company, $data['branch_id'] ?? null, true);
            $vehicle = Vehicle::query()->create(['company_id' => $company->id, ...$data]);
            $this->audit->record('vehicles.created', $vehicle, $company->id, $actor->id);

            return $vehicle;
        });
    }

    public function createDriver(Company $company, User $actor, array $data): Driver
    {
        $driver = Driver::query()->create(['company_id' => $company->id, ...$data]);
        $this->audit->record('drivers.created', $driver, $company->id, $actor->id);

        return $driver;
    }

    public function createExpense(Company $company, User $actor, array $data, bool $approve = false): FleetExpense
    {
        $data = $this->expenseRelations($company, $data);
        $expense = FleetExpense::query()->create(['company_id' => $company->id, 'created_by' => $actor->id, ...$data, 'status' => 'draft']);
        $this->audit->record('fleet_expenses.created', $expense, $company->id, $actor->id);
        if ($approve) {
            return $this->approveExpense($company, $actor, $expense);
        }

        return $expense;
    }

    public function approveExpense(Company $company, User $actor, FleetExpense $expense): FleetExpense
    {
        return DB::transaction(function () use ($company, $actor, $expense): FleetExpense {
            $expense = FleetExpense::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($expense->id);
            if ($expense->status === 'approved') {
                return $expense;
            }
            abort_if($expense->status !== 'draft', 409);
            $debitAccount = $expense->expense_account_id
                ? $this->postableAccount($company, (int) $expense->expense_account_id, 'expense')
                : $this->foundation->systemAccount($company, 'fleet_expense');
            $creditAccount = $this->fleetSettlementAccount($company, $expense->toArray());
            $entry = $this->accounting->postOperationalJournal($company, $actor, $expense->expense_date->toDateString(), 'Fleet expense '.$expense->category, FleetExpense::class, $expense->id, [['account_id' => $debitAccount->id, 'debit' => $expense->amount, 'credit' => 0, 'description' => $expense->category], ['account_id' => $creditAccount->id, 'debit' => 0, 'credit' => $expense->amount, 'description' => 'Fleet expense payment']]);
            $expense->forceFill(['status' => 'approved', 'journal_entry_id' => $entry->id])->save();
            $this->audit->record('fleet_expenses.approved', $expense, $company->id, $actor->id, ['journal_entry_id' => $entry->id]);

            return $expense;
        });
    }

    public function createMaintenance(Company $company, User $actor, array $data, bool $approve = false): MaintenanceRecord
    {
        $data['vehicle_id'] = $this->fleetRelationId('vehicles', $company, $data['vehicle_id']);
        $data = $this->settlementRelations($company, $data);
        $record = MaintenanceRecord::query()->create(['company_id' => $company->id, ...$data, 'status' => 'draft']);
        $this->audit->record('maintenance.created', $record, $company->id, $actor->id);
        if ($approve) {
            return $this->approveMaintenance($company, $actor, $record);
        }

        return $record;
    }

    public function approveMaintenance(Company $company, User $actor, MaintenanceRecord $record): MaintenanceRecord
    {
        return DB::transaction(function () use ($company, $actor, $record): MaintenanceRecord {
            $record = MaintenanceRecord::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($record->id);
            if ($record->status === 'approved') {
                return $record;
            }
            abort_if($record->status !== 'draft', 409);
            $creditAccount = $this->fleetSettlementAccount($company, $record->toArray());
            $entry = $this->accounting->postOperationalJournal($company, $actor, $record->starts_on->toDateString(), 'Vehicle maintenance '.$record->issue, MaintenanceRecord::class, $record->id, [['account_id' => $this->foundation->systemAccount($company, 'maintenance_expense')->id, 'debit' => $record->cost, 'credit' => 0, 'description' => 'Maintenance'], ['account_id' => $creditAccount->id, 'debit' => 0, 'credit' => $record->cost, 'description' => 'Maintenance settlement']]);
            $record->forceFill(['status' => 'approved', 'journal_entry_id' => $entry->id])->save();
            $this->audit->record('maintenance.approved', $record, $company->id, $actor->id, ['journal_entry_id' => $entry->id]);

            return $record;
        });
    }

    public function nearDuplicates(Company $company, string $type, int $partyId, string $date, ?int $ignore = null): array
    {
        $table = $type === 'purchase' ? 'purchase_bills' : 'sales_bills';
        $party = $type === 'purchase' ? 'supplier_id' : 'customer_id';
        $query = DB::table($table)->where('company_id', $company->id)->where($party, $partyId)->whereBetween($type === 'purchase' ? 'supplier_bill_date' : 'bill_date', [date('Y-m-d', strtotime($date.' -7 days')), date('Y-m-d', strtotime($date.' +7 days'))]);
        if ($ignore) {
            $query->where('id', '<>', $ignore);
        }

        return $query->orderByDesc('id')->limit(5)->get(['id', 'internal_number', $type === 'purchase' ? 'supplier_bill_number' : 'customer_bill_number', 'status'])->all();
    }

    public function transportAllocation(Company $company, string $type, int $id): array
    {
        $bill = $type === 'purchase' ? PurchaseBill::query()->where('company_id', $company->id)->with('lines')->findOrFail($id) : SalesBill::query()->where('company_id', $company->id)->with('lines')->findOrFail($id);
        $weight = $type === 'purchase' ? (float) $bill->total_factory_weight : (float) $bill->total_actual_weight;
        $extras = (float) $bill->transport_cost + (float) $bill->loading_cost + (float) $bill->extra_cost;
        $lines = $bill->lines->values();
        if ($extras > 0 && $weight <= 0) {
            throw ValidationException::withMessages(['transport_cost' => 'Extra costs require a positive allocation weight.']);
        }
        $allocated = 0.0;
        $allocations = [];
        foreach ($lines as $index => $line) {
            $lineWeight = (float) ($type === 'purchase' ? $line->factory_weight : $line->actual_weight);
            $amount = $index === $lines->count() - 1
                ? round($extras - $allocated, 2)
                : ($weight > 0 ? round($extras * $lineWeight / $weight, 2) : 0.0);
            $allocated += $amount;
            $allocations[] = ['line_id' => $line->id, 'weight' => $lineWeight, 'allocated_extra_cost' => $amount];
        }

        return ['total_extra_cost' => $extras, 'basis_weight' => $weight, 'lines' => $allocations];
    }

    private function validateHeader(array $data, bool $purchase): void
    {
        throw_if(empty($data['lines']), ValidationException::withMessages(['lines' => 'At least one bill line is required.']));
        if (! $purchase && ($data['payment_method'] ?? null) === 'credit') {
            throw_if(empty($data['due_date']), ValidationException::withMessages(['due_date' => 'A due date is required for credit sales.']));
        }
    }

    private function purchaseLines(Company $company, array $lines): array
    {
        $usesActual = $this->policies->purchaseInventoryBasis($company) === CompanyAccountingPolicyService::ACTUAL_WEIGHT;

        return collect($lines)->map(function (array $line) use ($company, $usesActual): array {
            $product = $this->lineProduct($company, $line);
            $factory = (float) $line['factory_weight'];
            throw_if($factory <= 0, ValidationException::withMessages(['lines' => 'Every purchase line needs a factory weight greater than zero.']));
            $actual = $usesActual ? (float) ($line['actual_weight'] ?? 0) : null;
            if ($usesActual && $actual <= 0) {
                throw ValidationException::withMessages(['lines' => 'Actual weight is required for every purchase line under the selected company policy.']);
            }
            $price = (float) $line['unit_price'];

            return ['product_id' => $product->id, 'factory_weight' => $factory, 'actual_weight' => $actual, 'packages' => (float) ($line['packages'] ?? 0), 'unit_price' => $price, 'line_total' => round($factory * $price, 2), 'inventory_value' => 0, 'notes' => $line['notes'] ?? null];
        })->all();
    }

    private function salesLines(Company $company, array $lines): array
    {
        return collect($lines)->map(function (array $line) use ($company): array {
            $product = $this->lineProduct($company, $line);
            $weight = (float) $line['actual_weight'];
            throw_if($weight <= 0, ValidationException::withMessages(['lines' => 'Every sales line needs a weight greater than zero.']));
            $price = (float) $line['unit_price'];

            return ['product_id' => $product->id, 'actual_weight' => $weight, 'packages' => isset($line['packages']) && $line['packages'] !== '' ? (float) $line['packages'] : null, 'unit_price' => $price, 'line_total' => round($weight * $price, 2), 'notes' => $line['notes'] ?? null];
        })->all();
    }

    private function purchaseTotals(Company $company, array $lines, array $data): array
    {
        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $this->match($data, 'total_factory_weight', array_column($lines, 'factory_weight'));
        $this->match($data, 'total_packages', array_column($lines, 'packages'));
        if ($this->policies->purchaseInventoryBasis($company) === CompanyAccountingPolicyService::ACTUAL_WEIGHT) {
            $this->match($data, 'total_actual_weight', array_column($lines, 'actual_weight'));
        }

        return $this->totals($company, $data, $subtotal) + ['total_factory_weight' => (float) $data['total_factory_weight'], 'total_actual_weight' => isset($data['total_actual_weight']) ? (float) $data['total_actual_weight'] : null, 'total_packages' => (float) $data['total_packages']];
    }

    private function salesTotals(Company $company, array $lines, array $data): array
    {
        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $this->match($data, 'total_actual_weight', array_column($lines, 'actual_weight'));
        $packages = array_column($lines, 'packages');
        $hasHeaderPackages = isset($data['total_packages']) && $data['total_packages'] !== '';
        if ($hasHeaderPackages) {
            $this->match($data, 'total_packages', $packages);
        }

        return $this->totals($company, $data, $subtotal) + ['total_actual_weight' => (float) $data['total_actual_weight'], 'total_packages' => $hasHeaderPackages ? (float) $data['total_packages'] : $this->fromScaled($this->sumScaled($packages))];
    }

    private function totals(Company $company, array $data, float $subtotal): array
    {
        $discount = (float) ($data['discount'] ?? 0);
        $extras = (float) ($data['transport_cost'] ?? 0) + (float) ($data['loading_cost'] ?? 0) + (float) ($data['extra_cost'] ?? 0);
        $base = round($subtotal - $discount + $extras, 2);
        $vatRate = $this->policies->vatRate($company);
        $vat = round($base * $vatRate / 100, 2);

        return ['subtotal' => $subtotal, 'discount' => $discount, 'transport_cost' => (float) ($data['transport_cost'] ?? 0), 'loading_cost' => (float) ($data['loading_cost'] ?? 0), 'extra_cost' => (float) ($data['extra_cost'] ?? 0), 'vat_rate' => $vatRate > 0 ? $vatRate : null, 'vat_amount' => $vat, 'total' => round($base + $vat, 2)];
    }

    /** Compares at three decimals using integers, never float equality. */
    private function match(array $data, string $field, array $lineValues): void
    {
        $expected = $this->sumScaled($lineValues);
        $entered = $this->scaled($data[$field] ?? 0);
        throw_if($entered !== $expected, ValidationException::withMessages([$field => sprintf('Header total does not match the lines: calculated %s, entered %s.', number_format($this->fromScaled($expected), 3, '.', ''), number_format($this->fromScaled($entered), 3, '.', ''))]));
    }

    private function scaled(mixed $value): int
    {
        return (int) round(((float) $value) * 1000);
    }

    private function sumScaled(array $values): int
    {
        return array_sum(array_map(fn ($value): int => $this->scaled($value), $values));
    }

    private function fromScaled(int $value): float
    {
        return $value / 1000;
    }

    private function assertHeaderReconciles(Company $company, mixed $bill, bool $purchase): void
    {
        $lines = $bill->lines;
        $errors = [];
        $check = function (string $field, mixed $header, iterable $values) use (&$errors): void {
            $expected = $this->sumScaled(collect($values)->all());
            $entered = $this->scaled($header);
            if ($expected !== $entered) {
                $errors[$field] = sprintf('Header total does not match the lines: calculated %s, entered %s.', number_format($this->fromScaled($expected), 3, '.', ''), number_format($this->fromScaled($entered), 3, '.', ''));
            }
        };
        if ($purchase) {
            $check('total_factory_weight', $bill->total_factory_weight, $lines->pluck('factory_weight'));
            $check('total_packages', $bill->total_packages, $lines->pluck('packages'));
            if ($this->policies->purchaseInventoryBasis($company) === CompanyAccountingPolicyService::ACTUAL_WEIGHT) {
                $check('total_actual_weight', $bill->total_actual_weight, $lines->pluck('actual_weight'));
            }
        } else {
            $check('total_actual_weight', $bill->total_actual_weight, $lines->pluck('actual_weight'));
            if ($bill->total_packages !== null) {
                $check('total_packages', $bill->total_packages, $lines->pluck('packages'));
            }
        }
        throw_if($errors !== [], ValidationException::withMessages($errors));
    }

    private function duplicateCheck(Company $company, string $type, array $data, mixed $ignore): void
    {
        $table = $type === 'purchase' ? 'purchase_bills' : 'sales_bills';
        $column = $type === 'purchase' ? 'supplier_bill_number' : 'customer_bill_number';
        $query = DB::table($table)->where('company_id', $company->id)->where($column, $data[$column]);
        if ($ignore) {
            $query->where('id', '<>', $ignore);
        } throw_if($query->exists(), ValidationException::withMessages([$column => 'Duplicate bill number.']));
    }

    private function creditCheck(Company $company, CustomerSupplier $customer, array $data, float $total): void
    {
        if (! in_array($data['payment_method'] ?? null, ['credit', 'partial'], true) || $customer->credit_limit === null) {
            return;
        }

        $balance = (float) DB::table('journal_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.company_id', $company->id)
            ->where('entries.company_id', $company->id)
            ->whereIn('entries.status', ['posted', 'reversed'])
            ->where('lines.account_id', $customer->account_id)
            ->sum(DB::raw('lines.debit - lines.credit'));
        if (! $customer->opening_balance_journal_entry_id) {
            $opening = (float) $customer->opening_balance;
            $balance += ($customer->opening_balance_direction ?? 'debit') === 'debit' ? $opening : -$opening;
        }
        throw_if(round($balance, 2) + max(0, $total - (float) ($data['paid_amount'] ?? 0)) > (float) $customer->credit_limit, ValidationException::withMessages(['customer_id' => 'Customer credit limit exceeded.']));
    }

    private function adjustStock(Company $company, User $actor, int $warehouseId, int $productId, float $delta, string $source, int $sourceId, string $type): void
    {
        $balance = StockBalance::query()->where('company_id', $company->id)->where('warehouse_id', $this->ownedId('warehouses', $company, $warehouseId))->where('product_id', $productId)->lockForUpdate()->first();
        if (! $balance) {
            $balance = StockBalance::query()->create(['company_id' => $company->id, 'warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => 0, 'minimum_stock' => Product::query()->whereKey($productId)->value('minimum_stock') ?? 0]);
        } throw_if((float) $balance->quantity + $delta < 0, ValidationException::withMessages(['lines' => 'Insufficient stock for sale.']));
        $balance->increment('quantity', $delta);
        StockMovement::query()->create(['company_id' => $company->id, 'warehouse_id' => $warehouseId, 'product_id' => $productId, 'user_id' => $actor->id, 'movement_type' => $type, 'quantity_delta' => $delta, 'source_type' => $source, 'source_id' => $sourceId]);
    }

    private function reverse(Company $company, User $actor, mixed $bill, string $class, string $date, bool $purchase): mixed
    {
        return DB::transaction(function () use ($company, $actor, $bill, $class, $date, $purchase) {
            $bill = $class === PurchaseBill::class
                ? PurchaseBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($bill->id)
                : SalesBill::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($bill->id);
            if ($bill->status === 'reversed') {
                return $bill->load('lines');
            }
            $this->assertBill($company, $bill, 'approved');
            $reversal = $this->unpostBill($company, $actor, $bill, $purchase, $date);
            $bill->forceFill(['status' => 'reversed', 'reversal_journal_entry_id' => $reversal->id, 'reversed_by' => $actor->id, 'cancelled_at' => now()])->save();
            $this->audit->record('bills.reversed', $bill, $company->id, $actor->id, ['reversal_journal_entry_id' => $reversal->id]);

            return $bill->fresh('lines');
        });
    }

    private function unpostBill(Company $company, User $actor, mixed $bill, bool $purchase, string $date): JournalEntry
    {
        $bill->load('lines');
        foreach ($bill->lines as $line) {
            if ($purchase) {
                $this->valuation->reverseReceipt($company, $actor, $bill->warehouse_id, $line->product_id, $this->purchaseInventoryQuantity($company, $line), (float) $line->inventory_value, PurchaseBill::class, $bill->id, 'purchase_reverse');
            } else {
                $this->valuation->receive($company, $actor, $bill->warehouse_id, $line->product_id, (float) $line->actual_weight, (float) $line->inventory_cost, SalesBill::class, $bill->id, 'sale_reverse');
            }
        }
        $reversal = $this->accounting->reverseJournal($company, $actor, JournalEntry::query()->where('company_id', $company->id)->findOrFail($bill->journal_entry_id), $date, true);
        DB::table('bill_payment_allocations')->where('company_id', $company->id)->where('bill_type', $purchase ? 'purchase' : 'sales')->where('bill_id', $bill->id)->where('status', 'posted')->update(['status' => 'reversed', 'updated_at' => now()]);
        Trip::query()->where('company_id', $company->id)->where('bill_type', $purchase ? 'purchase' : 'sales')->where('bill_id', $bill->id)->where('status', 'approved')->get()->each(function (Trip $trip) use ($company, $actor): void {
            $trip->forceFill(['status' => 'reversed', 'reversed_by' => $actor->id, 'reversed_at' => now()])->save();
            $this->audit->record('trips.reversed_from_bill', $trip, $company->id, $actor->id);
        });

        return $reversal;
    }

    private function purchaseInventoryQuantity(Company $company, mixed $line): float
    {
        return $this->policies->purchaseInventoryBasis($company) === CompanyAccountingPolicyService::ACTUAL_WEIGHT
            ? (float) $line->actual_weight
            : (float) $line->factory_weight;
    }

    private function paymentFields(Company $company, array $data, float $total, string $type): array
    {
        $method = (string) ($data['payment_method'] ?? 'credit');
        abort_unless(in_array($method, ['cash', 'credit', 'partial'], true), 422, 'Invalid payment method.');
        $paid = match ($method) {
            'cash' => $total,
            'credit' => 0.0,
            default => round((float) ($data['paid_amount'] ?? 0), 2),
        };
        if ($paid < 0 || $paid > $total || ($method === 'partial' && ($paid <= 0 || $paid >= $total))) {
            throw ValidationException::withMessages(['paid_amount' => 'Partial payment must be greater than zero and less than the invoice total.']);
        }
        if (($method === 'partial' || ($type === 'sales' && $method === 'credit')) && empty($data['due_date'])) {
            throw ValidationException::withMessages(['due_date' => 'A due date is required for deferred payment.']);
        }
        if ($paid > 0) {
            $this->accounting->paymentSourceAccount($company, $data);
        }

        return [
            'payment_method' => $method,
            'cashbox_id' => $paid > 0 ? ($data['cashbox_id'] ?? null) : null,
            'bank_id' => $paid > 0 ? ($data['bank_id'] ?? null) : null,
            'paid_amount' => $paid,
            'due_date' => $method === 'cash' ? null : ($data['due_date'] ?? null),
        ];
    }

    private function purchaseJournalLines(Company $company, PurchaseBill $bill): array
    {
        $base = round((float) $bill->total - (float) $bill->vat_amount, 2);
        $outstanding = round((float) $bill->total - (float) $bill->paid_amount, 2);
        $lines = [[
            'account_id' => $this->foundation->systemAccount($company, 'inventory_asset')->id,
            'party_id' => $bill->supplier_id,
            'debit' => $base,
            'credit' => 0,
            'description' => 'Inventory purchase',
        ]];
        if ((float) $bill->vat_amount > 0) {
            $lines[] = ['account_id' => $this->foundation->systemAccount($company, 'input_vat')->id, 'party_id' => $bill->supplier_id, 'debit' => (float) $bill->vat_amount, 'credit' => 0, 'description' => 'Recoverable input VAT'];
        }
        if ((float) $bill->paid_amount > 0) {
            $source = $this->accounting->paymentSourceAccount($company, $bill->toArray());
            $lines[] = ['account_id' => $source->id, 'party_id' => $bill->supplier_id, 'debit' => 0, 'credit' => (float) $bill->paid_amount, 'description' => 'Purchase payment'];
        }
        if ($outstanding > 0) {
            $lines[] = ['account_id' => $bill->supplier->account_id, 'party_id' => $bill->supplier_id, 'debit' => 0, 'credit' => $outstanding, 'description' => 'Supplier payable'];
        }

        return $lines;
    }

    private function salesJournalLines(Company $company, SalesBill $bill, float $cost): array
    {
        $base = round((float) $bill->total - (float) $bill->vat_amount, 2);
        $outstanding = round((float) $bill->total - (float) $bill->paid_amount, 2);
        $lines = [];
        if ((float) $bill->paid_amount > 0) {
            $source = $this->accounting->paymentSourceAccount($company, $bill->toArray());
            $lines[] = ['account_id' => $source->id, 'party_id' => $bill->customer_id, 'debit' => (float) $bill->paid_amount, 'credit' => 0, 'description' => 'Sale receipt'];
        }
        if ($outstanding > 0) {
            $lines[] = ['account_id' => $bill->customer->account_id, 'party_id' => $bill->customer_id, 'debit' => $outstanding, 'credit' => 0, 'description' => 'Customer receivable'];
        }
        $lines[] = ['account_id' => $this->accountId($company, '5.1'), 'party_id' => $bill->customer_id, 'debit' => 0, 'credit' => $base, 'description' => 'Sales revenue'];
        if ((float) $bill->vat_amount > 0) {
            $lines[] = ['account_id' => $this->foundation->systemAccount($company, 'output_vat')->id, 'party_id' => $bill->customer_id, 'debit' => 0, 'credit' => (float) $bill->vat_amount, 'description' => 'Output VAT payable'];
        }
        if ($cost > 0) {
            $lines[] = ['account_id' => $this->foundation->systemAccount($company, 'cost_of_goods_sold')->id, 'party_id' => $bill->customer_id, 'debit' => $cost, 'credit' => 0, 'description' => 'Cost of goods sold'];
            $lines[] = ['account_id' => $this->foundation->systemAccount($company, 'inventory_asset')->id, 'party_id' => $bill->customer_id, 'debit' => 0, 'credit' => $cost, 'description' => 'Inventory issued'];
        }

        return $lines;
    }

    private function recordPaymentAllocation(mixed $bill, string $type, int $journalEntryId): void
    {
        if ((float) $bill->paid_amount <= 0) {
            return;
        }
        DB::table('bill_payment_allocations')->insert([
            'company_id' => $bill->company_id,
            'bill_type' => $type,
            'bill_id' => $bill->id,
            'cashbox_id' => $bill->cashbox_id,
            'bank_id' => $bill->bank_id,
            'journal_entry_id' => $journalEntryId,
            'amount' => $bill->paid_amount,
            'status' => 'posted',
            'allocated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertWarehouseBelongsToBranch(Company $company, int $branchId, int $warehouseId): void
    {
        $valid = DB::table('warehouses')
            ->where('warehouses.company_id', $company->id)
            ->where('warehouses.branch_id', $branchId)
            ->where('warehouses.id', $warehouseId)
            ->whereNull('warehouses.archived_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('branches')->whereColumn('branches.id', 'warehouses.branch_id')->where('branches.company_id', $company->id)->whereNull('branches.archived_at'))
            ->exists();
        abort_unless($valid, 422, 'The selected warehouse does not belong to the selected branch.');
    }

    private function assertBill(Company $company, mixed $bill, string $status): void
    {
        abort_unless((int) $bill->company_id === (int) $company->id, 404);
        abort_if($bill->status !== $status, 409, 'Invalid bill status.');
    }

    private function accountId(Company $company, string $code): int
    {
        return (int) DB::table('accounts')->where('company_id', $company->id)->where('code', $code)->value('id');
    }

    private function lineProduct(Company $company, array $line): Product
    {
        $product = $this->productResolver->resolve($company, $line);
        if (($product->quantity_basis ?? 'weight') !== 'weight') {
            throw ValidationException::withMessages(['lines' => "Product {$product->name} is quantified by {$product->quantity_basis}; weight-based bill lines would mix units."]);
        }

        return $product;
    }

    private function ownedId(string $table, Company $company, int $id): int
    {
        return (int) DB::table($table)->where('company_id', $company->id)->whereNull('archived_at')->where('id', $id)->value('id') ?: abort(404);
    }

    private function vehicleId(Company $company, array $data): ?int
    {
        return empty($data['vehicle_id']) ? null : (int) Vehicle::query()->where('company_id', $company->id)->where('status', 'active')->findOrFail((int) $data['vehicle_id'])->id;
    }

    private function tripRelations(Company $company, array $data): array
    {
        $data['vehicle_id'] = $this->fleetRelationId('vehicles', $company, $data['vehicle_id']);
        $data['driver_id'] = $this->fleetRelationId('drivers', $company, $data['driver_id'] ?? null, true);
        $data['branch_id'] = $this->fleetRelationId('branches', $company, $data['branch_id'] ?? null, true);

        return $data;
    }

    private function billTripFields(Company $company, array $data): array
    {
        $trip = is_array($data['trip'] ?? null) ? $data['trip'] : [];
        $value = static fn (string $key): mixed => array_key_exists($key, $data) ? $data[$key] : ($trip[$key] ?? null);

        return [
            'trip_driver_id' => $this->fleetRelationId('drivers', $company, $value('driver_id'), true),
            'trip_origin' => $value('origin'),
            'trip_destination' => $value('destination'),
            'trip_distance' => $value('distance'),
            'trip_odometer_in' => $value('odometer_in'),
            'trip_odometer_out' => $value('odometer_out'),
            'trip_fuel_cost' => (float) ($value('fuel_cost') ?? 0),
            'trip_road_fees' => (float) ($value('road_fees') ?? 0),
            'trip_loading_fees' => (float) ($value('loading_fees') ?? 0),
        ];
    }

    private function expenseRelations(Company $company, array $data): array
    {
        $data['vehicle_id'] = $this->fleetRelationId('vehicles', $company, $data['vehicle_id']);
        $data['trip_id'] = $this->fleetRelationId('trips', $company, $data['trip_id'] ?? null, true);
        if ($data['trip_id']) {
            $tripVehicle = (int) DB::table('trips')->where('id', $data['trip_id'])->value('vehicle_id');
            abort_unless($tripVehicle === (int) $data['vehicle_id'], 422, 'The selected trip does not belong to the selected vehicle.');
        }
        foreach (['cashbox_id' => 'cashboxes', 'bank_id' => 'banks', 'account_id' => 'accounts', 'expense_account_id' => 'accounts'] as $field => $table) {
            if (($data[$field] ?? null) !== null && ($data[$field] ?? '') !== '') {
                $query = DB::table($table)->where('company_id', $company->id)->where('id', (int) $data[$field]);
                if (in_array($field, ['cashbox_id', 'bank_id'], true)) {
                    $query->where('is_active', true);
                }
                abort_unless($query->exists(), 404);
            }
        }
        abort_if(! empty($data['account_id']) && (! empty($data['cashbox_id']) || ! empty($data['bank_id'])), 422, 'Choose one payment account, cashbox, or bank.');
        abort_if(! empty($data['cashbox_id']) && ! empty($data['bank_id']), 422, 'Choose exactly one cashbox or bank.');
        $data = $this->settlementRelations($company, $data);
        if (! empty($data['expense_account_id'])) {
            $data['expense_account_id'] = $this->postableAccount($company, (int) $data['expense_account_id'], 'expense')->id;
        }

        return $data;
    }

    private function settlementRelations(Company $company, array $data): array
    {
        $hasCashbox = ! empty($data['cashbox_id']);
        $hasBank = ! empty($data['bank_id']);
        $hasPayable = ! empty($data['account_id']);
        abort_if(($hasCashbox && $hasBank) || ($hasPayable && ($hasCashbox || $hasBank)), 422, 'Choose exactly one cashbox, bank, or payable account.');
        if ($hasCashbox) {
            $data['cashbox_id'] = (int) DB::table('cashboxes')->where('company_id', $company->id)->where('id', (int) $data['cashbox_id'])->where('is_active', true)->value('id') ?: abort(404);
        }
        if ($hasBank) {
            $data['bank_id'] = (int) DB::table('banks')->where('company_id', $company->id)->where('id', (int) $data['bank_id'])->where('is_active', true)->value('id') ?: abort(404);
        }
        if ($hasPayable) {
            $data['account_id'] = $this->postableAccount($company, (int) $data['account_id'], 'liability')->id;
        }

        return $data;
    }

    private function fleetSettlementAccount(Company $company, array $data): Account
    {
        $count = (int) ! empty($data['cashbox_id']) + (int) ! empty($data['bank_id']) + (int) ! empty($data['account_id']);
        throw_if($count !== 1, ValidationException::withMessages(['account_id' => 'Choose exactly one cashbox, bank, or payable account before approval.']));
        if (! empty($data['cashbox_id']) || ! empty($data['bank_id'])) {
            return $this->accounting->paymentSourceAccount($company, $data);
        }

        return $this->postableAccount($company, (int) $data['account_id'], 'liability');
    }

    private function postableAccount(Company $company, int $accountId, string $type): Account
    {
        $account = Account::query()->where('company_id', $company->id)->where('is_active', true)->findOrFail($accountId);
        abort_unless($account->account_type === $type, 422, 'The selected account has the wrong account type.');
        abort_if(Account::query()->where('company_id', $company->id)->where('parent_id', $account->id)->exists(), 422, 'Choose a posting account, not a header account.');

        return $account;
    }

    private function fleetRelationId(string $table, Company $company, mixed $id, bool $nullable = false): ?int
    {
        if ($nullable && ($id === null || $id === '')) {
            return null;
        }

        $query = DB::table($table)->where('company_id', $company->id)->where('id', (int) $id);
        if ($table === 'branches') {
            $query->whereNull('archived_at');
        }

        return ($resolved = $query->value('id')) ? (int) $resolved : abort(404);
    }

    private function createTrip(Company $company, User $actor, mixed $bill, string $type): void
    {
        if (! $bill->vehicle_id) {
            return;
        }
        $date = $type === 'sales' ? $bill->bill_date : $bill->supplier_bill_date;
        $trip = Trip::query()->create([
            'company_id' => $company->id,
            'vehicle_id' => $bill->vehicle_id,
            'driver_id' => $bill->trip_driver_id,
            'branch_id' => $bill->branch_id,
            'trip_type' => $type,
            'origin' => $bill->trip_origin,
            'destination' => $bill->trip_destination,
            'trip_at' => $date,
            'bill_type' => $type,
            'bill_id' => $bill->id,
            'distance' => $bill->trip_distance,
            'odometer_in' => $bill->trip_odometer_in,
            'odometer_out' => $bill->trip_odometer_out,
            'fuel_cost' => $bill->trip_fuel_cost,
            'road_fees' => $bill->trip_road_fees,
            'loading_fees' => $bill->trip_loading_fees,
            'revenue' => $type === 'sales' ? $bill->total : 0,
            'status' => 'approved',
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);
        $this->audit->record('trips.created_from_bill', $trip, $company->id, $actor->id);
    }

    private function nextNumber(Company $company, string $table, string $prefix): string
    {
        return sprintf('%s-%s-%06d', $prefix, now()->format('Y'), DB::table($table)->where('company_id', $company->id)->lockForUpdate()->count() + 1);
    }

    private function accountingPeriod(Company $company, string $date): void
    {
        app(AccountingFoundationService::class)->openPeriodFor($company, $date);
    }

    private function canDiscount(User $actor): bool
    {
        return $actor->hasRole('Company Owner') || $actor->hasRole('Accounts Manager') || $actor->can('sales.discount');
    }
}
