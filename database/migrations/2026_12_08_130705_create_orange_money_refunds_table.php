<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orange_money_refunds', function (Blueprint $table): void {
            $table->id();

            // Unique: a booking can only ever have one refund. No foreign keys, so that the record of
            // money sent survives the deletion of a booking or a départ.
            $table->unsignedBigInteger('booking_id')->unique();
            $table->unsignedBigInteger('ticket_id')->unique();
            $table->string('original_transaction_id')->nullable()->index();
            $table->string('recipient_phone_number', 20);
            $table->unsignedInteger('amount');
            $table->string('reference')->unique();
            $table->string('status', 20);
            $table->string('cash_in_transaction_id')->nullable();
            $table->text('failure_reason')->nullable();

            // Not a DB-level foreign key: users.id is a legacy int(11) column.
            $table->integer('requested_by_user_id')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orange_money_refunds');
    }
};
