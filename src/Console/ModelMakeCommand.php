<?php

declare(strict_types=1);

namespace LaravelLang\Models\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LaravelLang\Config\Services\ModelLangConfig;
use LaravelLang\Exceptions\InvalidModelCommandInputException;
use LaravelLang\Exceptions\ModelGenerationException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Models\Eloquent\Translation;
use LaravelLang\Models\Generators\HelperGenerator;
use LaravelLang\Models\Generators\MigrationGenerator;
use LaravelLang\Models\Generators\ModelGenerator;
use LaravelLang\Models\Generators\ParentGenerator;
use LaravelLang\Models\Services\ClassMapService;
use LaravelLang\Models\Services\ModelGenerationService;
use ParseError;
use ReflectionClass;

use function array_filter;
use function array_merge;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function Laravel\Prompts\error;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;
use function mb_strtolower;

final class ModelMakeCommand extends Command
{
    protected $signature = 'make:model-translation {model?} {--columns=*}';

    protected $description = 'Creates a model for storing translations';

    /** @var list<string> */
    protected array $columns = ['title', 'description'];

    public function __invoke(Filesystem $filesystem): int
    {
        try {
            return $this->generate($filesystem);
        } catch (ModelGenerationException|ParseError|SourcePathException $exception) {
            error($exception->getMessage());

            return self::FAILURE;
        }
    }

    protected function generate(Filesystem $filesystem): int
    {
        if (! $model = $this->model()) {
            error('A model class name is required.');

            return self::FAILURE;
        }

        if (! ClassMapService::load($model) || ! is_a($model, Model::class, true)) {
            error("The model at `$model` namespace was not found.");

            return self::FAILURE;
        }

        if (! (new ReflectionClass($model))->isInstantiable()) {
            error("The model at `$model` namespace cannot be instantiated.");

            return self::FAILURE;
        }

        $translation = $model . app(ModelLangConfig::class)->suffix;
        $existing    = ClassMapService::load($translation);

        if ($existing && ! is_a($translation, Translation::class, true)) {
            warning('The specified model already has a translation repository.');

            return self::FAILURE;
        }

        $columns = $this->columns($existing ? (new $translation)->translatable() : null);

        $this->validateColumns($columns);

        $generator = new ModelGenerator($model, $columns, $filesystem);
        $companion = $generator->output();

        $paths = app(ProjectPath::class);

        if ($existing && $paths->resolve((string) (new ReflectionClass($translation))->getFileName()) !== $paths->resolve($companion[0])) {
            throw new ModelGenerationException('The specified model already has a translation repository.');
        }

        $parent = new ParentGenerator($model, [], $filesystem);
        $source = $parent->output();

        ModelGenerationService::publish([
            (new MigrationGenerator($model, $columns, $filesystem))->output(),
            (new HelperGenerator(ltrim($model, '\\'), $columns, $filesystem))->output(),
            $companion,
            $source,
        ], $source[0], $parent->original());

        if (! $existing) {
            $generator->load($companion[0]);
        }

        $this->components->info('Translation model is ready.');

        return self::SUCCESS;
    }

    protected function model(): ?string
    {
        if ($class = $this->askModel()) {
            return Str::start($class, '\\');
        }

        return null;
    }

    protected function askModel(): ?string
    {
        $model = $this->argument('model')
            ?: select(
                label  : 'Select a model to create a translation repository:',
                options: $this->models()
            );

        return is_string($model) ? $model : null;
    }

    /**
     * @param  array<array-key, string>|null  $existing
     * @return array<array-key, string>
     */
    protected function columns(?array $existing): array
    {
        if ($columns = $this->option('columns')) {
            if (! is_array($columns)) {
                throw InvalidModelCommandInputException::invalidColumns();
            }

            foreach ($columns as $column) {
                if (! is_string($column)) {
                    throw InvalidModelCommandInputException::invalidColumnName();
                }
            }

            return $columns;
        }

        if ($existing !== null) {
            return $existing;
        }

        if ($columns = $this->askColumns()) {
            return $columns;
        }

        return $this->columns;
    }

    /** @param  array<array-key, string>  $columns */
    protected function validateColumns(array $columns): void
    {
        $seen = [];

        foreach ($columns as $column) {
            $name = mb_strtolower($column);

            if (in_array($name, ['id', 'item_id', 'locale'], true)) {
                throw new ModelGenerationException("Column [$column] is reserved for translation tables.");
            }

            if (isset($seen[$name])) {
                throw new ModelGenerationException("Column [$column] is listed more than once.");
            }

            $seen[$name] = true;
        }
    }

    /** @return array<class-string> */
    protected function models(): array
    {
        return ClassMapService::available();
    }

    /** @return array<int, string> */
    protected function askColumns(): array
    {
        if ($column = text('Enter a column name or press Enter for continue')) {
            return array_filter(array_merge([$column], $this->askColumns()));
        }

        return [];
    }
}
