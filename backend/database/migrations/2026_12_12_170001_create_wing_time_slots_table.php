<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wing_time_slots')) {
            Schema::create('wing_time_slots', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
                $table->string('label', 64)->nullable();
                $table->string('start_time', 5);
                $table->string('end_time', 5);
                $table->unsignedSmallInteger('sort_order')->default(50);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['campus_id', 'start_time', 'end_time'], 'wing_time_slots_campus_window_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('wing_time_slots')) {
            Schema::drop('wing_time_slots');
        }
    }
};
