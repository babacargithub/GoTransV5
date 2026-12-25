<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incident_id')->constrained('incidents')->cascadeOnDelete();

            $table->integer('customer_id');
            // The booking the customer was affected through; kept when the booking is cancelled later on.
            $table->integer('booking_id')->nullable();

            // 'ongoing_handling' | 'resolved' | 'no_solution' | 'solution_rejected_by_customer'
            $table->string('follow_up_status')->default('ongoing_handling');
            $table->text('notes')->nullable();
            // What the manager decided (discount, free ticket, refund...). Recorded only, never executed.
            $table->text('compensation_decision')->nullable();
            // Last time the manager changed the state of this customer's handling.
            $table->timestamp('status_updated_at')->nullable();

            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->foreign('booking_id')->references('id')->on('bookings')->nullOnDelete();

            $table->unique(['incident_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_customers');
    }
};
