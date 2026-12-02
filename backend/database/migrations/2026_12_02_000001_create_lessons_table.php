<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lessons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 150);
            $table->text('body')->nullable();
            $table->string('video_url', 2048)->nullable();
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->index(['course_unit_id', 'position', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lessons');
    }
};
