<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_run_absences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('absence_request_id')
                ->nullable()
                ->constrained('absence_requests')
                ->nullOnDelete();
            $table->foreignId('absence_type_id')
                ->constrained('absence_types')
                ->restrictOnDelete();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->restrictOnDelete();
            $table->foreignId('payroll_run_id')
                ->constrained('payroll_runs')
                ->cascadeOnDelete();
            $table->date('date_from');
            $table->date('date_to');
            $table->decimal('days', 10, 2);
            $table->decimal('hours', 10, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_run_absences');
    }
};
