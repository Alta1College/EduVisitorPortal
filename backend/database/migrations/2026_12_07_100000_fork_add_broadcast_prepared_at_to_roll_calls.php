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
 * When the emergency message job first ran for a roll call (issue #15.3). With it, the board
 * tells "nobody could be messaged" apart from "messages not sent yet".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roll_calls', function (Blueprint $table): void {
            $table->timestamp('broadcast_prepared_at')->nullable()->after('broadcast_at');
        });
    }

    public function down(): void
    {
        Schema::table('roll_calls', function (Blueprint $table): void {
            $table->dropColumn('broadcast_prepared_at');
        });
    }
};
