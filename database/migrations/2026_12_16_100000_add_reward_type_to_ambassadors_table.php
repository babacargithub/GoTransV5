<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassadors', function (Blueprint $table): void {
            // Every existing ambassador keeps being paid a commission per customer / booking.
            $table->string('reward_type')->default('commission')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('ambassadors', function (Blueprint $table): void {
            $table->dropColumn('reward_type');
        });
    }
};
