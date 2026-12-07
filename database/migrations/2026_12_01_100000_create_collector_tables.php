<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collector_runs', function (Blueprint $table) {
            $table->id();
            $table->boolean('dry_run')->default(false);
            $table->string('status', 16)->default('running');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->longText('summary')->nullable(); // JSON report, kept as text for MySQL/MariaDB parity
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });

        // One row per item the collector added (or linked to an existing row),
        // so the same source item is never imported twice and a run can be traced.
        Schema::create('collector_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_run_id')->constrained('collector_runs')->cascadeOnDelete();
            $table->string('source', 48);
            $table->string('external_key', 64);
            $table->string('record_type', 24); // match, league, court, player
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('action', 16);      // created, linked
            $table->string('source_url', 512)->nullable();
            $table->timestamps();

            $table->unique(['source', 'record_type', 'external_key']);
            $table->index(['record_type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collector_items');
        Schema::dropIfExists('collector_runs');
    }
};
