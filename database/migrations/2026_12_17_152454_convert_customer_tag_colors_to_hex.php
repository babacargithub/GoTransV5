<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, string> */
    private const COLOR_NAME_TO_HEX = [
        'zinc' => '#71717a', 'red' => '#ef4444', 'orange' => '#f97316', 'amber' => '#f59e0b',
        'yellow' => '#eab308', 'lime' => '#84cc16', 'green' => '#22c55e', 'teal' => '#14b8a6',
        'cyan' => '#06b6d4', 'sky' => '#0ea5e9', 'blue' => '#3b82f6', 'indigo' => '#6366f1',
        'violet' => '#8b5cf6', 'purple' => '#a855f7', 'pink' => '#ec4899', 'rose' => '#f43f5e',
    ];

    public function up(): void
    {
        foreach (self::COLOR_NAME_TO_HEX as $colorName => $hexColor) {
            DB::table('customer_tags')->where('color', $colorName)->update(['color' => $hexColor]);
        }

        Schema::table('customer_tags', function ($table): void {
            $table->string('color', 7)->default('#71717a')->change();
        });
    }

    public function down(): void
    {
        Schema::table('customer_tags', function ($table): void {
            $table->string('color', 20)->default('zinc')->change();
        });

        foreach (self::COLOR_NAME_TO_HEX as $colorName => $hexColor) {
            DB::table('customer_tags')->where('color', $hexColor)->update(['color' => $colorName]);
        }
    }
};
