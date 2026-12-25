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
        // customers, users, bookings and tickets are legacy tables with int(11) ids, hence plain integers + explicit foreign keys.
        Schema::create('customer_discounts', function (Blueprint $table): void {
            $table->id();
            $table->integer('customer_id');
            $table->unsignedInteger('amount');
            $table->string('reason');
            $table->integer('created_by_user_id')->nullable()->index();

            // Set once the discount has been deducted from a paid ticket (single use).
            $table->timestamp('used_at')->nullable();
            $table->integer('used_on_booking_id')->nullable()->index();
            $table->integer('used_on_ticket_id')->nullable()->index();
            $table->unsignedInteger('applied_amount')->nullable();

            // Set when staff withdraws an unused discount.
            $table->timestamp('cancelled_at')->nullable();
            $table->integer('cancelled_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->index(['customer_id', 'used_at', 'cancelled_at']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        (new PermissionCatalogueSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_discounts');
    }
};
