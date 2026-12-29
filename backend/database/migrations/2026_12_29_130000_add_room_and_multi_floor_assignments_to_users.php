<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'assigned_floors')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->json('assigned_floors')->nullable()->after('assigned_floor');
            });
        }

        if (! Schema::hasTable('user_room_assignments')) {
            Schema::create('user_room_assignments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'room_id'], 'uq_user_room_assign');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_room_assignments');

        if (Schema::hasColumn('users', 'assigned_floors')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('assigned_floors');
            });
        }
    }
};
