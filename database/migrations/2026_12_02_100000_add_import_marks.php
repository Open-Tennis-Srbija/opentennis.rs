<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks rows created by the automatic collector (php artisan collector:run) with the site they came from
 * and the run that created them, so they can be found and removed with collector:cleanup.
 * Rows entered by people keep both columns NULL.
 */
return new class extends Migration
{
    private const TABLES = ['tennis_matches', 'leagues', 'courts', 'players'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('import_source', 48)->nullable();
                $t->unsignedBigInteger('import_run_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table . '_import_run_id_index');
                $t->dropColumn(['import_source', 'import_run_id']);
            });
        }
    }
};
