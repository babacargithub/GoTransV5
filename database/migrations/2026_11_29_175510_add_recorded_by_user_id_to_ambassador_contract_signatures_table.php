<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassador_contract_signatures', function (Blueprint $table): void {
            // Set only when a back-office user marked the contract as signed on the ambassador's behalf (paper or
            // verbal signature): null means the ambassador signed online. users.id is a legacy int(11), so no DB foreign key.
            $table->integer('recorded_by_user_id')->nullable()->after('user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('ambassador_contract_signatures', function (Blueprint $table): void {
            $table->dropColumn('recorded_by_user_id');
        });
    }
};
