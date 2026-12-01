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
 * Students and staff synced from the school's systems for emergency roll calls
 * (docs/fork/sis-workforce-roll-call.md). Minimal fields only; presence rows hold today only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('people', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 10); // student | staff
            $table->string('external_id', 64);
            // Students: the campus's site. Staff: null (their site comes from today's roster).
            $table->foreignId('site_id')->nullable()->constrained('sites')->cascadeOnDelete();
            $table->string('first_name', 191);
            $table->string('last_name', 191)->nullable();
            $table->string('group_code', 64)->nullable();
            $table->string('year_level', 20)->nullable();
            // Staff mobile in E.164, encrypted.
            $table->text('mobile')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('left_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['type', 'external_id']);
            $table->index(['site_id', 'type', 'is_active']);
        });

        Schema::create('people_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 191);
            $table->foreignId('teacher_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['site_id', 'code']);
        });

        Schema::create('people_presence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->date('date');
            // Students: present | late | absent. Staff: rostered | relief.
            $table->string('status', 20);
            $table->string('session', 10)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('as_of');

            $table->index(['site_id', 'date']);
            $table->index(['person_id', 'date']);
        });

        Schema::create('people_sync_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('part', 20); // students | attendance | staff | staff_today
            $table->string('driver', 30);
            $table->string('status', 10); // running | ok | failed
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->json('counts')->nullable();
            $table->string('error_code', 64)->nullable();

            $table->index(['part', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('people_sync_runs');
        Schema::dropIfExists('people_presence');
        Schema::dropIfExists('people_groups');
        Schema::dropIfExists('people');
    }
};
