<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reserve_movements', function (Blueprint $table): void {
            $table->id();
            $table->string('movement_type', 20);

            // First day of the month whose profit this money is.
            $table->date('month')->index();

            $table->unsignedInteger('amount');

            // Free text: where the money is physically kept.
            $table->string('location');

            // Snapshot of the caisses the money left (or came back to).
            $table->json('caisse_breakdown');

            $table->string('reason')->nullable();

            // For a return: the set-aside the money is taken back from.
            $table->foreignId('returned_from_id')->nullable()->constrained('reserve_movements');

            // Not a DB-level foreign key: users.id is a legacy int(11) column.
            $table->integer('user_id')->nullable()->index();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reserve_movements');
    }
};
