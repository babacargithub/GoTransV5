<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `price` stays what the customer paid. `fees` is the part of it the payment provider keeps (Wave's cut)
     * and `received_amount` is the money that actually reaches us (price - fees): every report sums that one.
     */
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedInteger('fees')->default(0)->after('price');
            $table->unsignedInteger('received_amount')->nullable()->after('fees');
        });

        // Wave charges the customer a 1% surcharge that Wave keeps: we receive price / 1.01.
        DB::statement("UPDATE tickets SET received_amount = ROUND(price / 1.01), fees = price - ROUND(price / 1.01) WHERE LOWER(TRIM(payment_method)) = 'wave'");
        DB::statement('UPDATE tickets SET received_amount = price, fees = 0 WHERE received_amount IS NULL');
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn(['fees', 'received_amount']);
        });
    }
};
