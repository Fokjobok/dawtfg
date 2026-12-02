<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table): void {
            // Existing lessons retain their literal text, including Markdown characters.
            $table->string('body_format', 10)->default('plain');
        });
        Schema::create('lesson_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('alt', 180);
            $table->unsignedSmallInteger('position');
            $table->timestamps();
            $table->unique(['lesson_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_images');
        Schema::table('lessons', function (Blueprint $table): void {
            $table->dropColumn('body_format');
        });
    }
};
