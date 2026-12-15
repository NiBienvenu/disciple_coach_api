<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two certificates now: "multiplier" (after Niveau 4 : Leadership) and
 * "trainer" (after Niveau 5 : Formation des Formateurs). One of each per user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->string('type', 20)->default('trainer')->after('user_id');
        });

        Schema::table('certificates', function (Blueprint $table) {
            // Add the new index first: the user_id foreign key needs one.
            $table->unique(['user_id', 'type']);
            $table->dropUnique(['user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->unique('user_id');
            $table->dropUnique(['user_id', 'type']);
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
