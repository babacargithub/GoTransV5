<?php

use Database\Seeders\PermissionCatalogueSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        // users, bookings and tickets are legacy tables with int(11) ids, hence plain integers without foreign keys.
        Schema::create('discounted_tickets', function (Blueprint $table): void {
            $table->id();
            $table->integer('ticket_id')->unique();
            $table->integer('booking_id')->index();
            $table->unsignedInteger('standard_price');
            $table->unsignedInteger('sold_price');
            $table->string('reason');
            $table->integer('granted_by_user_id')->index();
            $table->timestamps();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        (new PermissionCatalogueSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('discounted_tickets');
    }
};
