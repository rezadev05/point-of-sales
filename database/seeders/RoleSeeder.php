<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    // Refactor the RoleSeeder to improve readability and avoid repetitive code
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->normalizeLegacyPermissionRole();

        $this->createRoleWithPermissions('dashboard-payment-methods-access', 'dashboard-payment-methods-access');
        $this->createRoleWithPermissions('users-access', '%users%');
        $this->createRoleWithPermissions('roles-access', '%roles%');
        $this->createRoleWithPermissions('permissions-access', '%permissions%');
        $this->createRoleWithPermissions('categories-access', '%categories%');
        $this->createRoleWithPermissions('products-access', '%products%');
        $this->createRoleWithPermissions('pricing-rules-access', '%pricing-rules%');
        $this->createRoleWithPermissions('customers-access', '%customers%');
        $this->createRoleWithPermissions('regions-access', '%regions%');
        $this->createRoleWithPermissions('customer-vouchers-access', '%customer-vouchers%');
        $this->createRoleWithPermissions('customer-segments-access', '%customer-segments%');
        $this->createRoleWithPermissions('crm-campaigns-access', '%crm-campaigns%');
        $this->createRoleWithPermissions('crm-reminders-access', '%crm-reminders%');
        $this->createRoleWithPermissions('transactions-access', '%transactions%');
        $this->createRoleWithPermissions('transactions-confirm-payment', 'transactions-confirm-payment');
        $this->createRoleWithPermissions('receivables-access', '%receivables%');
        $this->createRoleWithPermissions('payables-access', '%payables%');
        $this->createRoleWithPermissions('suppliers-access', '%suppliers%');
        $this->createRoleWithPermissions('reports-access', '%reports%');
        $this->createRoleWithPermissions('insights-payment-methods-access', 'insights-payment-methods-access');
        $this->createRoleWithPermissions('insights-financial-breakdown-access', 'insights-financial-breakdown-access');
        $this->createRoleWithPermissions('profits-access', '%profits%');
        $this->createRoleWithPermissions('payment-settings-access', '%payment-settings%');
        $this->createRoleWithPermissions('payment-settings-update', 'payment-settings-update');
        $this->createRoleWithPermissions('settings-qris-access', '%settings-qris%');
        $this->createRoleWithPermissions('settings-branding-access', '%settings-branding%');
        $this->createRoleWithPermissions('settings-quick-nominals-access', '%settings-quick-nominals%');
        $this->createRoleWithPermissions('settings-transaction-id-access', '%settings-transaction-id%');
        $this->createRoleWithPermissions('settings-timezone-access', '%settings-timezone%');
        $this->createRoleWithPermissions('receipt-access', '%receipt%');
        $this->createRoleWithPermissions('transaction-fields-access', '%transaction-fields%');
        $this->createRoleWithPermissions('settings-financial-flow-access', '%settings-financial-flow%');
        $this->createRoleWithPermissions('stock-opnames-access', '%stock-opnames%');
        $this->createRoleWithPermissions('stock-mutations-access', '%stock-mutations%');
        $this->createRoleWithPermissions('sales-returns-access', '%sales-returns%');
        $this->createRoleWithPermissions('cashier-shifts-access', '%cashier-shifts%');
        $this->createRoleWithPermissions('audit-logs-access', '%audit-logs%');
        $this->createRoleWithPermissions('purchase-orders-access', '%purchase-orders%');
        $this->createRoleWithPermissions('goods-receivings-access', '%goods-receivings%');
        $this->createRoleWithPermissions('supplier-returns-access', '%supplier-returns%');
        $this->createRoleWithPermissions('stock-transfers-access', '%stock-transfers%');
        $this->createRoleWithPermissions('products-import', '%products-import%');
        $this->createRoleWithPermissions('products-export', '%products-export%');
        $this->createRoleWithPermissions('customers-import', '%customers-import%');
        $this->createRoleWithPermissions('customers-export', '%customers-export%');
        $this->createRoleWithPermissions('sales-report-export', 'sales-report-export');
        $this->createRoleWithPermissions('transactions-history-export', 'transactions-history-export');
        $this->createRoleWithPermissions('discounts-approve', 'discounts-approve');
        $this->createRoleWithPermissions('price-lists-access', '%price-lists%');
        $this->createRoleWithPermissions('warehouses-access', '%warehouses%');
        $this->createRoleWithPermissions('units-access', '%units%');

        $this->createRoleWithPermissions('dine-tables-access', '%dine-tables%');
        $this->createRoleWithPermissions('dine-orders-access', '%dine-orders%');
        $this->createRoleWithPermissions('dine-bills-access', '%dine-bills%');

        $kitchenRole = Role::firstOrCreate(['name' => 'kitchen']);
        $kitchenRole->syncPermissions(Permission::whereIn('name', [
            'kitchen-access',
            'kitchen-process',
        ])->get());

        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin']);
        $superAdminRole->syncPermissions(Permission::all());

        // Create cashier role with basic permissions for public registration
        $cashierRole = Role::firstOrCreate(['name' => 'cashier']);
        $cashierPermissions = Permission::whereIn('name', [
            'dashboard-access',
            'transactions-access',
            'transactions-print-bluetooth',
            'pos-access',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'customers-access',
            'customers-create',
            'receivables-access',
            'receivables-pay',
            'payables-access',
            'payables-pay',
            'suppliers-access',
            'dine-orders-access',
            'dine-orders-process',
            'dine-tables-access',
            'dine-bills-access',
            'dine-bills-process',
        ])->get();
        $cashierRole->syncPermissions($cashierPermissions);

        $this->createManagerRole();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Manager: full operational scope across assigned outlets, but no
     * user/role/permission/outlet administration or gateway secrets.
     */
    private function createManagerRole(): void
    {
        $managerRole = Role::firstOrCreate(['name' => 'manager']);

        $excluded = Permission::where(function ($query) {
            // Pengaturan umum (branding/nominal/prefix/zona waktu):
            // manager hanya access, perubahan khusus super-admin.
            foreach (['users-%', 'roles-%', 'permissions-%', 'outlets-%', 'whatsapp-settings-%', 'payment-settings-update', 'settings-qris-update', 'settings-branding-update', 'settings-quick-nominals-create', 'settings-quick-nominals-update', 'settings-quick-nominals-delete', 'settings-quick-nominals-reorder', 'settings-transaction-id-update', 'settings-timezone-update'] as $pattern) {
                $query->orWhere('name', 'like', $pattern);
            }
        })->pluck('id');

        $managerRole->syncPermissions(Permission::whereNotIn('id', $excluded)->get());
    }

    private function normalizeLegacyPermissionRole(): void
    {
        $legacyRole = Role::where('name', 'permission-access')->first();

        if (! $legacyRole) {
            return;
        }

        $finalRole = Role::firstOrCreate([
            'name' => 'permissions-access',
            'guard_name' => $legacyRole->guard_name,
        ]);

        if (DB::getSchemaBuilder()->hasTable('model_has_roles')) {
            DB::table('model_has_roles')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        if (DB::getSchemaBuilder()->hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        $legacyRole->delete();
    }

    private function createRoleWithPermissions($roleName, $permissionNamePattern)
    {
        $permissions = Permission::where('name', 'like', $permissionNamePattern)->get();
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->syncPermissions($permissions);
    }
}
