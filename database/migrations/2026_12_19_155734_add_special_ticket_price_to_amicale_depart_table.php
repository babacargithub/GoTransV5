<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('amicale_depart', function (Blueprint $table): void {
            // FCFA base ticket price (before payment fees) for bookings made on the amicale's site; null = the départ's standard price.
            $table->unsignedInteger('special_ticket_price')->nullable()->after('custom_name');
        });
    }

    public function down(): void
    {
        Schema::table('amicale_depart', function (Blueprint $table): void {
            $table->dropColumn('special_ticket_price');
        });
    }
};
