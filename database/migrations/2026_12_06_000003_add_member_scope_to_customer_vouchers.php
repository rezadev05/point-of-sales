<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Voucher member_scope: 'specific_member' (terkunci satu member, perilaku
 * lama) atau 'any_member' (bisa dipakai member siapapun, sekali pakai
 * global). Voucher lama tetap specific_member dengan customer_id pemiliknya;
 * customer_id hanya boleh null untuk any_member.
 *
 * Aman fresh install + database existing (plain migrate, guarded).
 * customer_id dibuat nullable via ->change() native Laravel (tanpa
 * doctrine/dbal): di MySQL hanya mengubah nullability kolom, FK cascade
 * tetap; di SQLite tabel dibangun ulang oleh Laravel dengan FK dipertahankan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_vouchers')) {
            return;
        }

        if (! Schema::hasColumn('customer_vouchers', 'member_scope')) {
            Schema::table('customer_vouchers', function (Blueprint $table) {
                $table->string('member_scope', 20)
                    ->default('specific_member')
                    ->after('customer_id');
                $table->index(['member_scope', 'is_active', 'is_used']);
            });
        }

        // Baris lama (atau baris tanpa scope) adalah voucher terkunci.
        DB::table('customer_vouchers')
            ->whereNull('member_scope')
            ->orWhere('member_scope', '')
            ->update(['member_scope' => 'specific_member']);

        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('customer_vouchers')) {
            return;
        }

        // Tidak reversibel bila sudah ada voucher any_member /
        // customer_id null: rollback dibiarkan tanpa perubahan skema
        // (member_scope + customer_id nullable dipertahankan) supaya
        // data voucher semua-member tidak rusak/kehilangan cakupannya.
        // Hapus/konversi voucher any_member dulu bila rollback penuh perlu.
        $hasAnyMember = Schema::hasColumn('customer_vouchers', 'member_scope')
            && DB::table('customer_vouchers')
                ->where(function ($query) {
                    $query->where('member_scope', 'any_member')
                        ->orWhereNull('customer_id');
                })
                ->exists();

        if ($hasAnyMember) {
            return;
        }

        Schema::table('customer_vouchers', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable(false)->change();
        });

        if (Schema::hasColumn('customer_vouchers', 'member_scope')) {
            Schema::table('customer_vouchers', function (Blueprint $table) {
                $table->dropIndex(['member_scope', 'is_active', 'is_used']);
                $table->dropColumn('member_scope');
            });
        }
    }
};
