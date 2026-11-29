<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_topics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->index(['course_id', 'position', 'id']);
        });
        Schema::create('course_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_topic_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->index(['course_topic_id', 'position', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_units');
        Schema::dropIfExists('course_topics');
    }
};
