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
        Schema::create('free_ticket_batches', function (Blueprint $table): void {
            $table->id();
            $table->integer('agent_user_id')->index();
            $table->unsignedInteger('quantity');
            $table->integer('granted_by_user_id');
            $table->timestamps();
        });

        Schema::create('free_tickets', function (Blueprint $table): void {
            $table->id();
            $table->integer('offered_by_user_id')->index();
            $table->integer('booking_id')->index();
            $table->integer('ticket_id')->unique();
            $table->string('reason');
            $table->timestamp('returned_to_stock_at')->nullable();
            $table->timestamp('payment_alert_sent_at')->nullable();
            $table->timestamps();
        });

        // The stock page fails when its permissions are missing, so a deploy must not depend on a separate seed.
        // A stale permission cache would make the seeder try to insert permissions that already exist.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        (new PermissionCatalogueSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('free_tickets');
        Schema::dropIfExists('free_ticket_batches');
    }
};
