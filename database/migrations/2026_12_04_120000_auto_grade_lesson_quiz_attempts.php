<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lesson answers are no longer approved by the coach. Answers still waiting
 * for the coach are approved, so nobody stays stuck. Answers the coach sent
 * back count as failed: the disciple answers again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('lesson_quiz_attempts')
            ->where('status', 'pending')
            ->update(['status' => 'approved', 'decided_at' => now()]);

        DB::table('lesson_quiz_attempts')
            ->where('status', 'reset')
            ->update(['status' => 'failed']);
    }

    public function down(): void
    {
        DB::table('lesson_quiz_attempts')
            ->where('status', 'failed')
            ->update(['status' => 'reset']);
    }
};
