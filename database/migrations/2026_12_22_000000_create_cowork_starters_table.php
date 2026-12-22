<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per ref that ever started a session, to lock while its starts are counted.
 * `id` is the SHA-256 of the ref: a fixed length on every engine, compared exactly
 * whatever the collation, and not another copy of the ref.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('fancy-cowork.connection'))->create('cowork_starters', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->unsignedBigInteger('last_start_ms');
        });
    }

    public function down(): void
    {
        Schema::connection(config('fancy-cowork.connection'))->dropIfExists('cowork_starters');
    }
};
