<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campuses', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name', 120);
            $table->string('short_name', 32);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('buildings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('stream', 32)->default('ALL');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['campus_id', 'code'], 'uq_buildings_campus_code');
        });

        Schema::create('rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->string('room_no', 48);
            $table->string('room_type', 32)->default('CLASSROOM');
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // Enforces unique (Campus, SubCampus/Building, Room) so JPR Campus-1 101 != Campus-2 101
            $table->unique(['campus_id', 'building_id', 'room_no'], 'uq_rooms_campus_building_room');
        });

        Schema::create('ocs_divisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('stream', 32)->default('MIXED');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('ocs_division_id')->nullable()->constrained('ocs_divisions')->nullOnDelete();
            $table->string('code', 64);
            $table->string('name', 128);
            $table->string('short_class_label', 64);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['campus_id', 'code'], 'uq_batches_campus_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batches');
        Schema::dropIfExists('ocs_divisions');
        Schema::dropIfExists('rooms');
        Schema::dropIfExists('buildings');
        Schema::dropIfExists('campuses');
    }
};
