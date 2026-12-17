<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campuses', function (Blueprint $table): void {
            $table->foreignId('academic_head_user_id')
                ->nullable()
                ->after('sort_order')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('academic_head_name', 120)->nullable()->after('academic_head_user_id');
            $table->string('academic_head_phone', 32)->nullable()->after('academic_head_name');
            $table->string('wing_address', 220)->nullable()->after('academic_head_phone');
            $table->string('wing_contact_email', 120)->nullable()->after('wing_address');
            $table->string('wing_website', 120)->nullable()->after('wing_contact_email');
        });

        Schema::table('teacher_notices', function (Blueprint $table): void {
            $table->foreignId('campus_id')
                ->nullable()
                ->after('faculty_id')
                ->constrained('campuses')
                ->nullOnDelete();
            $table->string('ah_contact_name', 120)->nullable()->after('contact_line');
            $table->string('ah_contact_phone', 32)->nullable()->after('ah_contact_name');
            $table->string('reply_status', 32)->default('NONE')->after('acknowledged_at');
            $table->text('teacher_reply_text')->nullable()->after('reply_status');
            $table->timestamp('teacher_replied_at')->nullable()->after('teacher_reply_text');
            $table->foreignId('ah_reviewed_by_user_id')
                ->nullable()
                ->after('teacher_replied_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('ah_review_note')->nullable()->after('ah_reviewed_by_user_id');
            $table->timestamp('ah_reviewed_at')->nullable()->after('ah_review_note');

            $table->index(['campus_id', 'reply_status'], 'idx_notice_campus_reply');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_notices', function (Blueprint $table): void {
            $table->dropIndex('idx_notice_campus_reply');
            $table->dropForeign(['campus_id']);
            $table->dropForeign(['ah_reviewed_by_user_id']);
            $table->dropColumn([
                'campus_id',
                'ah_contact_name',
                'ah_contact_phone',
                'reply_status',
                'teacher_reply_text',
                'teacher_replied_at',
                'ah_reviewed_by_user_id',
                'ah_review_note',
                'ah_reviewed_at',
            ]);
        });

        Schema::table('campuses', function (Blueprint $table): void {
            $table->dropForeign(['academic_head_user_id']);
            $table->dropColumn([
                'academic_head_user_id',
                'academic_head_name',
                'academic_head_phone',
                'wing_address',
                'wing_contact_email',
                'wing_website',
            ]);
        });
    }
};
