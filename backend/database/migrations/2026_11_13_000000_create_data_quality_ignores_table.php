<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data Quality findings that a registrar checked and marked as correct ("Ignore").
 * The value the finding showed is stored with it: when the data changes, the finding is
 * checked again and comes back if it is still wrong.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_quality_ignores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->string('rule', 50);
            $table->string('value', 255)->nullable();
            $table->string('reason', 255)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'rule']);
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_quality_ignores');
    }
};
