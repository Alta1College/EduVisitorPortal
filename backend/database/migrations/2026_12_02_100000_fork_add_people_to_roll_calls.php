<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Students and staff on roll calls (docs/fork/sis-workforce-roll-call.md, PR 4). Entries copy
 * what wardens need (name, group, year level), so later syncs never change a running roll call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roll_call_entries', function (Blueprint $table): void {
            // visitor (including people added by hand) | student | staff
            $table->string('person_type', 20)->default('visitor')->after('visitor_id');
            $table->foreignId('person_id')->nullable()->after('person_type')->constrained('people')->nullOnDelete();
            $table->string('group_code', 64)->nullable()->after('person_id');
            $table->string('group_name', 191)->nullable()->after('group_code');
            $table->string('year_level', 20)->nullable()->after('group_name');
            // students: present | late | unmarked; staff: rostered | relief
            $table->string('presence', 20)->nullable()->after('year_level');

            $table->index(['roll_call_id', 'person_type', 'group_code']);
        });

        Schema::table('roll_calls', function (Blueprint $table): void {
            // When the student and staff data the snapshot used was last synced.
            $table->timestamp('students_as_of')->nullable()->after('broadcast_at');
            $table->timestamp('staff_as_of')->nullable()->after('students_as_of');
            // null: no students; false: no attendance marked yet today, so everyone enrolled is listed.
            $table->boolean('attendance_marked')->nullable()->after('staff_as_of');
            // The student and staff snapshot failed; the roll call started with visitors only.
            $table->boolean('people_failed')->default(false)->after('attendance_marked');
        });
    }

    public function down(): void
    {
        Schema::table('roll_call_entries', function (Blueprint $table): void {
            $table->dropIndex(['roll_call_id', 'person_type', 'group_code']);
            $table->dropConstrainedForeignId('person_id');
            $table->dropColumn(['person_type', 'group_code', 'group_name', 'year_level', 'presence']);
        });

        Schema::table('roll_calls', function (Blueprint $table): void {
            $table->dropColumn(['students_as_of', 'staff_as_of', 'attendance_marked', 'people_failed']);
        });
    }
};
