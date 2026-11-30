<?php

declare(strict_types=1);

namespace LaravelLang\Models\Generators;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LaravelLang\Exceptions\ModelGenerationException;

use function array_map;
use function count;
use function database_path;
use function glob;
use function sprintf;

class MigrationGenerator extends Generator
{
    protected string $stub = __DIR__ . '/../../stubs/migration.stub';

    protected string $column = '            $table->string(\'%s\')->nullable();';

    /** @return array{baseTable: string, table: string, columns: array<array-key, string>} */
    protected function data(): array
    {
        return [
            'baseTable' => $this->getBaseTable(),
            'table'     => $this->getTable(),
            'columns'   => $this->getColumns(),
        ];
    }

    protected function filename(): string
    {
        $table      = $this->getTable();
        $migrations = glob(database_path("migrations/*_create_{$table}_table.php")) ?: [];

        if (count($migrations) > 1) {
            throw new ModelGenerationException("Multiple translation migrations already exist for table [$table].");
        }

        return $migrations[0] ?? database_path(sprintf('migrations/%s_create_%s_table.php', $this->now(), $table));
    }

    protected function getTable(): string
    {
        // The companion model can be rendered before it exists on disk.
        return Str::snake(Str::pluralStudly($this->getModel() . $this->modelSuffix()));
    }

    protected function getBaseTable(): string
    {
        return $this->baseModel()->getTable();
    }

    /** @return array<array-key, string> */
    protected function getColumns(): array
    {
        return array_map(fn (string $attribute): string => sprintf($this->column, $attribute), $this->columns);
    }

    protected function now(): string
    {
        return Date::now()->format('Y_m_d_His');
    }
}
