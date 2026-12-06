<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\BankAccount\StoreBankAccountRequest;
use App\Http\Requests\BankAccount\UpdateBankAccountOrderRequest;
use App\Http\Requests\BankAccount\UpdateBankAccountRequest;
use App\Models\BankAccount;
use App\Queries\BankAccounts\BankAccountQuery;
use App\Services\AuditLogService;
use App\Services\OutletAccessService;
use App\Support\CurrentPasswordConfirmation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class BankAccountController extends Controller
{
    public function __construct(
        protected readonly AuditLogService $auditLogService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly BankAccountQuery $bankAccountQuery
    ) {}

    /**
     * Display listing of bank accounts
     */
    public function index()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $bankAccounts = BankAccount::forOutlet($outlet)->ordered()->get();

        return Inertia::render('Dashboard/Settings/BankAccounts', [
            'bankAccounts' => $bankAccounts,
            'flash' => $this->flash(),
        ]);
    }

    /**
     * Create form
     */
    public function create()
    {
        return Inertia::render('Dashboard/Settings/BankAccountForm', [
            'bankAccount' => null,
            'outlet' => $this->outletAccessService->activeOutlet(request()),
            'flash' => $this->flash(),
        ]);
    }

    /**
     * Edit form
     */
    public function edit(BankAccount $bankAccount)
    {
        $this->bankAccountQuery->ensureVisible(request()->user(), $bankAccount);

        return Inertia::render('Dashboard/Settings/BankAccountForm', [
            'bankAccount' => $bankAccount,
            'flash' => $this->flash(),
        ]);
    }

    /**
     * Store a new bank account
     */
    public function store(StoreBankAccountRequest $request)
    {
        $validated = $request->validated();

        if ($request->hasFile('logo')) {
            $validated['logo'] = $request->file('logo')->store('bank-logos', 'public');
        }

        $validated['is_active'] = $request->boolean('is_active');
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated['outlet_id'] = $outlet?->id;
        $validated['sort_order'] = BankAccount::forOutlet($outlet)->max('sort_order') + 1;

        $bankAccount = BankAccount::create($validated);

        $this->auditLogService->log(
            event: 'bank_account.created',
            module: 'bank_accounts',
            auditable: $bankAccount,
            description: 'Rekening bank ditambahkan.',
            after: $this->bankAccountQuery->payload($bankAccount)
        );

        return redirect()
            ->route('settings.bank-accounts.index')
            ->with('success', 'Rekening bank berhasil ditambahkan.');
    }

    /**
     * Update bank account
     */
    public function update(UpdateBankAccountRequest $request, BankAccount $bankAccount)
    {
        $this->bankAccountQuery->ensureVisible(request()->user(), $bankAccount);
        $before = $this->bankAccountQuery->payload($bankAccount);

        $validated = $request->validated();

        if ($request->hasFile('logo')) {
            if ($bankAccount->logo) {
                Storage::disk('public')->delete($bankAccount->logo);
            }
            $validated['logo'] = $request->file('logo')->store('bank-logos', 'public');
        }

        $validated['is_active'] = $request->boolean('is_active');

        $bankAccount->update($validated);

        $this->auditLogService->log(
            event: 'bank_account.updated',
            module: 'bank_accounts',
            auditable: $bankAccount,
            description: 'Rekening bank diperbarui.',
            before: $before,
            after: $this->bankAccountQuery->payload($bankAccount->fresh())
        );

        return redirect()
            ->route('settings.bank-accounts.index')
            ->with('success', 'Rekening bank berhasil diupdate.');
    }

    /**
     * Delete bank account
     */
    public function destroy(Request $request, BankAccount $bankAccount)
    {
        $this->bankAccountQuery->ensureVisible(request()->user(), $bankAccount);
        $before = $this->bankAccountQuery->payload($bankAccount);

        // Check if used in transactions
        if ($bankAccount->transactions()->exists()) {
            return redirect()
                ->route('settings.bank-accounts.index')
                ->with('error', 'Rekening bank tidak bisa dihapus karena sudah digunakan di transaksi.');
        }

        CurrentPasswordConfirmation::validate($request);

        // Delete logo
        if ($bankAccount->logo) {
            Storage::disk('public')->delete($bankAccount->logo);
        }

        $bankAccount->delete();

        $this->auditLogService->log(
            event: 'bank_account.deleted',
            module: 'bank_accounts',
            auditable: $bankAccount,
            description: 'Rekening bank dihapus.',
            before: $before
        );

        return redirect()
            ->route('settings.bank-accounts.index')
            ->with('success', 'Rekening bank berhasil dihapus.');
    }

    /**
     * Toggle active status
     */
    public function toggleActive(Request $request, BankAccount $bankAccount)
    {
        $this->bankAccountQuery->ensureVisible(request()->user(), $bankAccount);
        CurrentPasswordConfirmation::validate($request);

        $before = $this->bankAccountQuery->payload($bankAccount);

        $bankAccount->update([
            'is_active' => ! $bankAccount->is_active,
        ]);

        $status = $bankAccount->is_active ? 'diaktifkan' : 'dinonaktifkan';

        $this->auditLogService->log(
            event: 'bank_account.toggled',
            module: 'bank_accounts',
            auditable: $bankAccount,
            description: "Status rekening bank {$status}.",
            before: $before,
            after: $this->bankAccountQuery->payload($bankAccount->fresh())
        );

        return redirect()
            ->route('settings.bank-accounts.index')
            ->with('success', "Rekening {$bankAccount->bank_name} berhasil {$status}.");
    }

    /**
     * Update sort order
     */
    public function updateOrder(UpdateBankAccountOrderRequest $request)
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        $beforeOrder = BankAccount::forOutlet($outlet)->ordered()
            ->get(['id', 'bank_name', 'sort_order'])
            ->map(fn (BankAccount $account) => [
                'id' => $account->id,
                'bank_name' => $account->bank_name,
                'sort_order' => (int) $account->sort_order,
            ])
            ->all();

        DB::transaction(function () use ($outlet, $validated) {
            foreach ($validated['order'] as $index => $id) {
                BankAccount::forOutlet($outlet)->where('id', $id)->update(['sort_order' => $index]);
            }
        });

        $afterOrder = BankAccount::forOutlet($outlet)->ordered()
            ->get(['id', 'bank_name', 'sort_order'])
            ->map(fn (BankAccount $account) => [
                'id' => $account->id,
                'bank_name' => $account->bank_name,
                'sort_order' => (int) $account->sort_order,
            ])
            ->all();

        $this->auditLogService->log(
            event: 'bank_account.reordered',
            module: 'bank_accounts',
            auditable: ['target_label' => 'Bank Accounts'],
            description: 'Urutan rekening bank diperbarui.',
            before: ['order' => $beforeOrder],
            after: ['order' => $afterOrder]
        );

        return response()->json(['success' => true, 'message' => 'Urutan rekening bank berhasil disimpan.']);
    }

    /**
     * Flash sukses/gagal untuk toast di halaman rekening bank.
     * Dikirim eksplisit per halaman agar info tambah/edit/hapus/
     * toggle selalu sampai ke UI.
     */
    private function flash(): array
    {
        return [
            'success' => session('success'),
            'error' => session('error'),
        ];
    }
}
