<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Header struk/invoice/resi kini sepenuhnya dari Profil Toko;
        // kolom website/sosmed outlet tidak lagi dipakai.
        if (Schema::hasTable('outlets') && Schema::hasColumn('outlets', 'website')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->dropColumn('website');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outlets') && ! Schema::hasColumn('outlets', 'website')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->string('website')->nullable()->after('email');
            });
        }
    }
};
