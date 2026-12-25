<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->foreignId('incident_type_id')->constrained('incident_types')->restrictOnDelete();

            // Legacy tables use signed int(11) ids, so the foreign keys are declared as plain integers.
            $table->integer('depart_id');
            $table->integer('bus_id')->nullable();

            $table->timestamp('occurred_at');
            $table->text('description')->nullable();

            // 'single_customer' | 'multiple_customers'
            $table->string('scope')->default('multiple_customers');

            // 'open' | 'resolved'
            $table->string('status')->default('open');
            $table->integer('reported_by_user_id')->nullable();

            $table->timestamps();

            $table->foreign('depart_id')->references('id')->on('departs')->cascadeOnDelete();
            $table->foreign('bus_id')->references('id')->on('buses')->nullOnDelete();
            $table->foreign('reported_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['status', 'occurred_at']);
            $table->index('scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents');
    }
};
