<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('amicales', function (Blueprint $table): void {
            // Path of the amicale's logo on the public disk, shown on its website; null = no logo.
            $table->string('logo_path')->nullable()->after('welcome_message');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('amicales', function (Blueprint $table): void {
            $table->dropColumn('logo_path');
        });
    }
};
