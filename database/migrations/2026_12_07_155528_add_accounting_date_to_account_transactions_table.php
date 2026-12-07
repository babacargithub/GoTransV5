<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_transactions', function (Blueprint $table): void {
            // Only set when an operation counts for another month than the one it was recorded in.
            // Null means it counts on its created_at date, so historical rows need no backfill.
            $table->date('accounting_date')->nullable()->after('expense_type_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('account_transactions', function (Blueprint $table): void {
            $table->dropIndex(['accounting_date']);
            $table->dropColumn('accounting_date');
        });
    }
};
