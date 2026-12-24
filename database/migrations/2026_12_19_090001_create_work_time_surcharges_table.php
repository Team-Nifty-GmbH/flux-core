<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('work_time_surcharges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('work_time_id')->constrained('work_times')->cascadeOnDelete();
            $table->foreignId('work_time_surcharge_type_id')
                ->constrained('work_time_surcharge_types')
                ->cascadeOnDelete();

            $table->date('date');
            $table->unsignedInteger('minutes');
            $table->decimal('percentage', 6, 2);
            $table->boolean('is_tax_free')->default(false);

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['employee_id', 'date']);
            $table->unique(
                ['work_time_id', 'work_time_surcharge_type_id'],
                'work_time_surcharges_work_time_type_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_time_surcharges');
    }
};
