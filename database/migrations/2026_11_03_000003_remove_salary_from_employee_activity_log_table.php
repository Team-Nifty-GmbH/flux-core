<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        $paths = collect(['attributes', 'old'])
            ->crossJoin(['base_salary', 'hourly_rate', 'employer_contribution_rate'])
            ->map(fn (array $path): string => '\'$.' . implode('.', $path) . '\'')
            ->implode(', ');

        DB::table('activity_log')
            ->where('subject_type', 'employee')
            ->update([
                'attribute_changes' => DB::raw('JSON_REMOVE(attribute_changes, ' . $paths . ')'),
                'properties' => DB::raw('JSON_REMOVE(properties, ' . $paths . ')'),
            ]);
    }

    public function down(): void {}
};
