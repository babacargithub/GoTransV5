<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_discounts', function (Blueprint $table): void {
            // The incident customer this discount compensates (null for a discount created by hand).
            $table->foreignId('incident_customer_id')->nullable()->after('reason')->constrained('incident_customers')->nullOnDelete();
            // When the customer was sent the SMS announcing the discount (null when none was sent).
            $table->timestamp('notification_sent_at')->nullable()->after('applied_amount');
        });
    }

    public function down(): void
    {
        Schema::table('customer_discounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('incident_customer_id');
            $table->dropColumn('notification_sent_at');
        });
    }
};
