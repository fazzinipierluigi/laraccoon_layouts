<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Optional: the package works without it. Enforces in the database a unique layout
 * name and a single default layout per user and page key.
 *
 * Existing duplicates are fixed first: names get a " (2)", " (3)", ... suffix and
 * only the most recently updated default stays such.
 *
 * Every step is skipped if already done, so a half applied run can be repeated.
 */
return new class extends Migration
{
    private const TABLE = 'datagrid_layouts';
    private const NAME_INDEX = 'datagrid_layouts_user_key_name_unique';
    private const DEFAULT_INDEX = 'datagrid_layouts_user_key_default_unique';
    private const MARKER = 'default_marker';

    public function up(): void
    {
        $this->dedupNames();
        $this->dedupDefaults();

        if (! $this->hasIndex(self::NAME_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['user_id', 'page_key', 'name'], self::NAME_INDEX);
            });
        }

        // NULLs do not collide in a unique index: only default rows get a value.
        $definition = match ($this->driver()) {
            'mysql', 'mariadb', 'sqlite' => 'virtualAs',
            'pgsql' => 'storedAs',
            default => null,
        };

        if ($definition === null) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, self::MARKER)) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($definition) {
                $table->tinyInteger(self::MARKER)
                    ->nullable()
                    ->{$definition}('CASE WHEN is_default THEN 1 ELSE NULL END');
            });
        }

        if (! $this->hasIndex(self::DEFAULT_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['user_id', 'page_key', self::MARKER], self::DEFAULT_INDEX);
            });
        }
    }

    public function down(): void
    {
        foreach ([self::DEFAULT_INDEX, self::NAME_INDEX] as $index) {
            if ($this->hasIndex($index)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($index) {
                    $table->dropUnique($index);
                });
            }
        }

        if (! Schema::hasColumn(self::TABLE, self::MARKER)) {
            return;
        }

        if ($this->driver() === 'sqlite') {
            // Before Laravel 11 the schema builder needs doctrine/dbal to drop a column on SQLite.
            $table = Schema::getConnection()->getQueryGrammar()->wrapTable(self::TABLE);
            Schema::getConnection()->statement("alter table {$table} drop column " . self::MARKER);

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::MARKER);
        });
    }

    /**
     * Which names are equal is left to the database, whose collation is the one the index will use.
     */
    private function dedupNames(): void
    {
        $this->eachDuplicate(DB::table(self::TABLE), ['user_id', 'page_key', 'name'], function ($group) {
            $ids = $this->rows($group, ['user_id', 'page_key', 'name'])->orderBy('id')->pluck('id');
            $n = 2;

            foreach ($ids->slice(1) as $id) {
                do {
                    $suffix = ' (' . $n++ . ')';
                    $name = mb_substr($group->name, 0, 255 - mb_strlen($suffix)) . $suffix;
                } while ($this->rows($group, ['user_id', 'page_key'])->where('name', $name)->exists());

                DB::table(self::TABLE)->where('id', $id)->update(['name' => $name]);
            }
        });
    }

    private function dedupDefaults(): void
    {
        $defaults = DB::table(self::TABLE)->where('is_default', true);

        $this->eachDuplicate($defaults, ['user_id', 'page_key'], function ($group) {
            $rows = $this->rows($group, ['user_id', 'page_key'])->where('is_default', true);

            $keep = (clone $rows)
                ->orderByRaw('case when updated_at is null then 1 else 0 end')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->value('id');

            $rows->where('id', '!=', $keep)->update(['is_default' => false]);
        });
    }

    /**
     * Runs $fix on every group of rows sharing $columns. $fix must break the group up:
     * groups are read in batches until none is left.
     */
    private function eachDuplicate($query, array $columns, callable $fix): void
    {
        do {
            $groups = (clone $query)
                ->select($columns)
                ->groupBy($columns)
                ->havingRaw('count(*) > 1')
                ->limit(500)
                ->get();

            $groups->each($fix);
        } while ($groups->isNotEmpty());
    }

    private function rows(object $group, array $columns)
    {
        $query = DB::table(self::TABLE);

        foreach ($columns as $column) {
            $query->where($column, $group->{$column});
        }

        return $query;
    }

    private function driver(): string
    {
        return Schema::getConnection()->getDriverName();
    }

    /**
     * Schema::hasIndex() does not exist before Laravel 11.
     */
    private function hasIndex(string $index): bool
    {
        $connection = Schema::getConnection();
        $table = $connection->getTablePrefix() . self::TABLE;

        [$sql, $bindings] = match ($this->driver()) {
            'sqlite' => ["select 1 from sqlite_master where type = 'index' and name = ?", [$index]],
            'pgsql' => ['select 1 from pg_indexes where tablename = ? and indexname = ?', [$table, $index]],
            'sqlsrv' => ['select 1 from sys.indexes where object_id = object_id(?) and name = ?', [$table, $index]],
            default => [
                'select 1 from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ?',
                [$table, $index],
            ],
        };

        return $connection->select($sql, $bindings) !== [];
    }
};
