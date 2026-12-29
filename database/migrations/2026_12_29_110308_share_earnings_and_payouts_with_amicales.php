<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Amicales earn commissions like ambassadors do, so they share the earnings ledger and the payouts: each line now
 * belongs either to an ambassador or to an amicale (never both, never neither). Payouts can also be recorded by
 * hand (paid outside the app, from a caisse and an account chosen when recording it), which needs no Wave phone number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassador_earnings', function (Blueprint $table): void {
            $table->unsignedBigInteger('ambassador_id')->nullable()->change();

            $table->foreignId('amicale_id')
                ->nullable()
                ->after('ambassador_id')
                ->constrained('amicales')
                ->restrictOnDelete();
        });

        Schema::table('ambassador_payouts', function (Blueprint $table): void {
            $table->unsignedBigInteger('ambassador_id')->nullable()->change();
            $table->unsignedBigInteger('wave_phone_number')->nullable()->change();

            $table->foreignId('amicale_id')
                ->nullable()
                ->after('ambassador_id')
                ->constrained('amicales')
                ->restrictOnDelete();

            // A manual payout was paid outside the app and only recorded here: it is never sent to Wave.
            $table->boolean('is_manual')->default(false)->after('status');

            // For a manual payout: the caisse the money left from and the account debited, both chosen by the person
            // recording it. Null for payouts sent through the Wave API (Wave caisse, commissions account).
            $table->foreignId('caisse_id')->nullable()->after('is_manual')->constrained('caisses')->restrictOnDelete();
            $table->foreignId('debited_account_id')->nullable()->after('caisse_id')->constrained('accounts')->restrictOnDelete();
            $table->string('payment_reference')->nullable()->after('debited_account_id');
            $table->text('payment_note')->nullable()->after('payment_reference');
        });

        // MySQL 5.7 parses CHECK constraints without enforcing them: the models enforce the same rule in code.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ambassador_earnings ADD CONSTRAINT ambassador_earnings_exactly_one_beneficiary CHECK ((ambassador_id IS NULL) <> (amicale_id IS NULL))');
            DB::statement('ALTER TABLE ambassador_payouts ADD CONSTRAINT ambassador_payouts_exactly_one_beneficiary CHECK ((ambassador_id IS NULL) <> (amicale_id IS NULL))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // MySQL 5.7 never enforced these constraints and does not know DROP CHECK: nothing to drop there.
            try {
                DB::statement('ALTER TABLE ambassador_earnings DROP CHECK ambassador_earnings_exactly_one_beneficiary');
                DB::statement('ALTER TABLE ambassador_payouts DROP CHECK ambassador_payouts_exactly_one_beneficiary');
            } catch (Throwable) {
            }
        }

        Schema::table('ambassador_payouts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('amicale_id');
            $table->dropConstrainedForeignId('caisse_id');
            $table->dropConstrainedForeignId('debited_account_id');
            $table->dropColumn(['is_manual', 'payment_reference', 'payment_note']);
        });

        Schema::table('ambassador_earnings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('amicale_id');
        });
    }
};
