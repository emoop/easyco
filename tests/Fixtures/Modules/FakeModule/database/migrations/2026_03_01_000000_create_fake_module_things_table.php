<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A fixture migration: found by the migrator, never run by the tests. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fake_module_things', static function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fake_module_things');
    }
};
