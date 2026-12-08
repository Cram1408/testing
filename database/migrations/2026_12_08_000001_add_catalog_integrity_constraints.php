<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BUG-064 / BUG-049 schema gaps:
 *  - unique index on product_variants.sku (NULLs still allowed multiple)
 *  - MySQL CHECK constraints: price > 0, sale_price within [0, price],
 *    stock_quantity >= 0, users.role in the known set.
 *
 * SQLite cannot add CHECK constraints to an existing table without a
 * full table rebuild, so on SQLite only the SKU index is applied and
 * the value rules stay enforced by admin validation + model events.
 *
 * Pre-flight: if existing rows already violate a rule (duplicate SKUs,
 * sale_price > price, unknown role, ...), the migration stops with a
 * clear message instead of a raw DB error. Fix the data, then re-run.
 * The migration is idempotent: re-running after success is a no-op.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> constraint name => [table, expression] */
    private array $checks = [
        'product_variants_price_positive' => ['product_variants', 'price > 0'],
        'product_variants_sale_price_valid' => ['product_variants', 'sale_price IS NULL OR (sale_price >= 0 AND sale_price <= price)'],
        'product_variants_stock_non_negative' => ['product_variants', 'stock_quantity >= 0'],
        'users_role_known' => ['users', "role IN ('customer', 'admin', 'super_admin')"],
    ];

    public function up(): void
    {
        $this->assertNoViolations();

        if (! in_array('product_variants_sku_unique', Schema::getIndexListing('product_variants'), true)) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->unique('sku'));
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            foreach ($this->checks as $name => [$table, $expression]) {
                if (! $this->mysqlCheckExists($table, $name)) {
                    DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expression})");
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            foreach ($this->checks as $name => [$table]) {
                if ($this->mysqlCheckExists($table, $name)) {
                    DB::statement("ALTER TABLE `{$table}` DROP CHECK `{$name}`");
                }
            }
        }

        if (in_array('product_variants_sku_unique', Schema::getIndexListing('product_variants'), true)) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->dropUnique(['sku']));
        }
    }

    private function assertNoViolations(): void
    {
        $duplicateSkus = DB::table('product_variants')
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->groupBy(DB::raw('UPPER(sku)'))
            ->havingRaw('COUNT(*) > 1')
            ->count();
        if ($duplicateSkus > 0) {
            throw new RuntimeException("Cannot add unique SKU index: {$duplicateSkus} duplicate SKU value(s) exist in product_variants. Deduplicate them first, then re-run migrations.");
        }

        $badVariants = DB::table('product_variants')
            ->where(function ($q) {
                $q->where('price', '<=', 0)
                    ->orWhere('stock_quantity', '<', 0)
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('sale_price')
                            ->where(function ($q3) {
                                $q3->where('sale_price', '<', 0)
                                    ->orWhereColumn('sale_price', '>', 'price');
                            });
                    });
            })
            ->count();
        if ($badVariants > 0) {
            throw new RuntimeException("Cannot add catalog check constraints: {$badVariants} product variant(s) have price <= 0, negative stock, or sale_price outside [0, price]. Fix them first, then re-run migrations.");
        }

        $badRoles = DB::table('users')
            ->whereNotIn('role', ['customer', 'admin', 'super_admin'])
            ->count();
        if ($badRoles > 0) {
            throw new RuntimeException("Cannot add users.role check constraint: {$badRoles} user(s) have an unknown role. Fix them first, then re-run migrations.");
        }
    }

    private function mysqlCheckExists(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
