<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('p37_cohort_members', function (Blueprint $table): void {
            $table->id();
            // Local 9-digit number (no country code), the form customers are matched on everywhere.
            $table->string('phone_number', 9)->unique();
            $table->string('first_names');
            $table->string('last_name');
            $table->string('field_of_study')->nullable();
            $table->string('bac_region')->nullable();
            $table->string('bac_city')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('p37_cohort_members');
    }
};
