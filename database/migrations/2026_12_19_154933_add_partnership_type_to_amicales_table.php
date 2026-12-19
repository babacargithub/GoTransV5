<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('amicales', function (Blueprint $table): void {
            // What the amicale gets from the partnership: see App\Enums\AmicalePartnershipType. Existing amicales earn a commission.
            $table->string('partnership_type', 30)->default('commission')->after('logo_path');

            // FCFA of the fixed bonus, for the "bonus" partnership type only.
            $table->unsignedInteger('bonus_amount')->default(0)->after('commission_per_ticket');
        });
    }

    public function down(): void
    {
        Schema::table('amicales', function (Blueprint $table): void {
            $table->dropColumn(['partnership_type', 'bonus_amount']);
        });
    }
};
