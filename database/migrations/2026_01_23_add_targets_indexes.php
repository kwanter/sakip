<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes this migration owns: [columns, name].
     *
     * @return list<array{0: string[]|string, 1: string}>
     */
    private function indexes(): array
    {
        return [
            [['performance_indicator_id', 'year'], 'idx_targets_indicator_year'],
            ['year', 'idx_targets_year'],
            ['approval_status', 'idx_targets_approval_status'],
            ['target_period', 'idx_targets_period'],
        ];
    }

    /**
     * True when every column the index names exists and it is not already
     * present. Both guards are needed:
     *  - approval_status and target_period never existed on this table, and MySQL rejects the index
     *    outright with error 1072 (SQLite accepts it and only fails later, so
     *    the test suite never saw it).
     *  - MySQL DDL is not transactional. On a database that aborted on that
     *    error, the statements above it were already committed while the
     *    migration stayed unrecorded, so this file must be safe to re-run
     *    without hitting "Duplicate key name" (1061).
     */
    private function shouldCreate(array $columns, string $name): bool
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn('targets', $column)) {
                return false;
            }
        }

        return ! Schema::hasIndex('targets', $name);
    }

    /**
     * Run the migrations.
     *
     * PERFORMANCE: Add indexes to targets table for optimized queries
     */
    public function up(): void
    {
        foreach ($this->indexes() as [$columns, $name]) {
            $columns = (array) $columns;

            if (! $this->shouldCreate($columns, $name)) {
                continue;
            }

            Schema::table('targets', function (Blueprint $table) use ($columns, $name) {
                $table->index($columns, $name);
            });
        }
    }

    /**
     * Drops every index of this migration that is actually present.
     *
     * Presence of the index is the only reliable signal. Requiring the
     * original columns to still exist would leak an index: MySQL keeps a
     * composite index under the same name, narrowed to its remaining
     * columns, when one of them is dropped. An index up() skipped because a
     * column was absent is not present, so it is skipped here too.
     */
    public function down(): void
    {
        foreach ($this->indexes() as [, $name]) {
            if (! Schema::hasIndex('targets', $name)) {
                continue;
            }

            Schema::table('targets', function (Blueprint $table) use ($name) {
                $table->dropIndex($name);
            });
        }
    }
};
