<?php

declare(strict_types=1);

namespace LaravelLang\Models\Generators;

use DirectoryIterator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LaravelLang\Exceptions\ModelGenerationException;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Models\Services\TemplateService;

use function array_map;
use function database_path;
use function is_dir;
use function preg_match;
use function sprintf;
use function str_ends_with;

class MigrationGenerator extends Generator
{
    protected string $stub = __DIR__ . '/../../stubs/migration.stub';

    protected string $column = '            $table->string(%s)->nullable();';

    /** @return array{baseTable: string, table: string, columns: array<array-key, string>} */
    protected function data(): array
    {
        return [
            'baseTable' => TemplateService::quote($this->getBaseTable()),
            'table'     => TemplateService::quote($this->getTable()),
            'columns'   => $this->getColumns(),
        ];
    }

    protected function filename(): string
    {
        $table = $this->getTable();

        if (! preg_match('/\A[a-z0-9_\x80-\xff]+\z/i', $table)) {
            throw new ModelGenerationException("Invalid translation table name [$table].");
        }

        $paths     = app(ProjectPath::class);
        $directory = $paths->resolve(database_path('migrations'));
        $suffix    = "_create_{$table}_table.php";
        $migration = null;

        if (is_dir($directory)) {
            foreach (new DirectoryIterator($directory) as $entry) {
                if (! str_ends_with($entry->getFilename(), $suffix)) {
                    continue;
                }

                $paths->resolve($entry->getPathname(), $directory);

                if ($migration !== null) {
                    throw new ModelGenerationException("Multiple translation migrations already exist for table [$table].");
                }

                $migration = $entry->getPathname();
            }
        }

        return $migration ?? $directory . '/' . $this->now() . $suffix;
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
        return array_map(fn (string $attribute): string => sprintf($this->column, TemplateService::quote($attribute)), $this->columns);
    }

    protected function now(): string
    {
        return Date::now()->format('Y_m_d_His');
    }
}
