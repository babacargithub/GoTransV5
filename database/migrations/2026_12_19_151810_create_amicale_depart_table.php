<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amicale_depart', function (Blueprint $table): void {
            $table->foreignId('amicale_id')->constrained('amicales')->cascadeOnDelete();

            // departs.id is a legacy int(11), so no DB foreign key (same convention as amicale_trajet).
            $table->integer('depart_id')->index();

            // Name shown on the amicale's site instead of the départ's own name; null = keep the départ's name.
            $table->string('custom_name', 150)->nullable();

            $table->primary(['amicale_id', 'depart_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amicale_depart');
    }
};
