<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The types offered the first time; managers add, rename and remove types from the back office afterwards.
     *
     * @var array<int, string>
     */
    private const STARTING_TYPES = [
        'Client rate son bus',
        'Voyage annulé',
        'Voyage reporté',
        'Retard du bus',
        'Panne de bus',
        'Accident',
        'Mauvais Comportement  chauffeur',
        'Mauvais Comportement du personnel',
        'Bagage perdu',
        'Bagage endommagé',
        'Autre',
    ];

    public function up(): void
    {
        Schema::create('incident_types', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        DB::table('incident_types')->insert(array_map(
            fn (string $name): array => ['name' => $name, 'created_at' => now(), 'updated_at' => now()],
            self::STARTING_TYPES
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_types');
    }
};
