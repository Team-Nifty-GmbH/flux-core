<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        $flagIntroducedAt = '2026-09-07 00:00:00';

        DB::table('products')
            ->leftJoin(
                'products as variants',
                fn (JoinClause $join) => $join
                    ->on('variants.parent_id', '=', 'products.id')
                    ->where(
                        fn (Builder $query) => $query
                            ->whereNull('variants.deleted_at')
                            ->orWhere('variants.deleted_at', '>=', $flagIntroducedAt)
                    )
            )
            ->where('products.is_variant_parent', true)
            ->where(
                fn (Builder $query) => $query
                    ->whereNull('products.created_at')
                    ->orWhere('products.created_at', '<', $flagIntroducedAt)
            )
            ->whereNull('variants.id')
            ->update(['products.is_variant_parent' => false]);
    }

    public function down(): void {}
};
