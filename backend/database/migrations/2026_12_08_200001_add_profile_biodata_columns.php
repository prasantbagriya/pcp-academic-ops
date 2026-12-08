<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('employee_code', 32)->nullable()->after('phone');
            $table->string('department', 80)->nullable()->after('employee_code');
            $table->string('designation', 64)->nullable()->after('department');
            $table->string('qualification', 160)->nullable()->after('designation');
            $table->unsignedTinyInteger('experience_years')->nullable()->after('qualification');
            $table->date('date_of_birth')->nullable()->after('experience_years');
            $table->date('joining_date')->nullable()->after('date_of_birth');
            $table->string('gender', 24)->nullable()->after('joining_date');
            $table->string('blood_group', 12)->nullable()->after('gender');
            $table->string('emergency_contact_name', 120)->nullable()->after('blood_group');
            $table->string('emergency_contact_phone', 24)->nullable()->after('emergency_contact_name');
            $table->string('address', 320)->nullable()->after('emergency_contact_phone');
            $table->string('city', 80)->nullable()->after('address');
            $table->text('bio_notes')->nullable()->after('city');
        });

        Schema::table('faculty', function (Blueprint $table): void {
            $table->string('department', 80)->nullable()->after('subject');
            $table->string('qualification', 160)->nullable()->after('designation');
            $table->unsignedTinyInteger('experience_years')->nullable()->after('qualification');
            $table->date('date_of_birth')->nullable()->after('experience_years');
            $table->date('joining_date')->nullable()->after('date_of_birth');
            $table->string('gender', 24)->nullable()->after('joining_date');
            $table->string('blood_group', 12)->nullable()->after('gender');
            $table->string('emergency_contact_name', 120)->nullable()->after('blood_group');
            $table->string('emergency_contact_phone', 24)->nullable()->after('emergency_contact_name');
            $table->string('address', 320)->nullable()->after('emergency_contact_phone');
            $table->string('city', 80)->nullable()->after('address');
            $table->text('bio_notes')->nullable()->after('city');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'employee_code',
                'department',
                'designation',
                'qualification',
                'experience_years',
                'date_of_birth',
                'joining_date',
                'gender',
                'blood_group',
                'emergency_contact_name',
                'emergency_contact_phone',
                'address',
                'city',
                'bio_notes',
            ]);
        });

        Schema::table('faculty', function (Blueprint $table): void {
            $table->dropColumn([
                'department',
                'qualification',
                'experience_years',
                'date_of_birth',
                'joining_date',
                'gender',
                'blood_group',
                'emergency_contact_name',
                'emergency_contact_phone',
                'address',
                'city',
                'bio_notes',
            ]);
        });
    }
};
