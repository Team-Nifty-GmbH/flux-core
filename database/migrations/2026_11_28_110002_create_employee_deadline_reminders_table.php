<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('employee_deadline_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnDelete();
            $table->string('field');
            $table->date('deadline');
            $table->timestamps();

            $table->unique(['employee_id', 'field', 'deadline']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_deadline_reminders');
    }
};
