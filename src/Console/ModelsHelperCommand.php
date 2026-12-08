<?php

declare(strict_types=1);

namespace LaravelLang\Models\Console;

use DirectoryIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use LaravelLang\Config\Services\ModelLangConfig;
use LaravelLang\Exceptions\InvalidModelCommandInputException;
use LaravelLang\Exceptions\ModelGenerationException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Models\Generators\HelperGenerator;
use LaravelLang\Models\Services\ClassMapService;

use function basename;
use function dirname;
use function fnmatch;
use function is_dir;
use function is_file;
use function is_string;
use function lstat;
use function ltrim;

final class ModelsHelperCommand extends Command
{
    protected $signature = 'lang:models-helper {model?}';

    protected $description = 'Generating autocomplete translatable properties for models';

    public function __invoke(Filesystem $filesystem, ModelLangConfig $config, ProjectPath $paths): int
    {
        try {
            $stale   = $this->argument('model') === null ? $this->staleFiles($paths, $config->helpers) : [];
            $outputs = [];

            foreach ($this->models() as $model) {
                [$file, $contents] = (new HelperGenerator($model, [], $filesystem))->output();
                $target            = $paths->resolve($file, $config->helpers);

                if (Filesystem::isLink($file) || (@lstat($target) !== false && ! is_file($target))) {
                    throw new ModelGenerationException("The IDE helper file [$file] must be a regular file.");
                }

                $outputs[$model] = [$file, $contents];
            }

            foreach ($stale as $file) {
                $path = $paths->resolve($file, $config->helpers);

                if (Filesystem::isLink($file) || ! File::delete($path)) {
                    throw new ModelGenerationException("Unable to remove the IDE helper file [$file].");
                }
            }

            foreach ($outputs as $model => [$file, $contents]) {
                $paths->resolve($file, $config->helpers);
                $this->components->task($model, fn () => $filesystem->store($file, $contents));
            }
        } catch (ModelGenerationException|SourcePathException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array<int, string> */
    protected function models(): array
    {
        if ($model = $this->argument('model')) {
            if (! is_string($model)) {
                throw InvalidModelCommandInputException::invalidModel();
            }

            return [ltrim($model, '\\')];
        }

        return ClassMapService::translatable();
    }

    /** @return list<string> */
    protected function staleFiles(ProjectPath $paths, string $directory): array
    {
        // Trailing separators and "/." can hide a symlink from is_link().
        $path = dirname($directory . '/.');

        while ($path !== '.' && basename($path) === '.') {
            $path = dirname($path);
        }

        if ($directory === '' || Filesystem::isLink($path)) {
            throw new ModelGenerationException("The IDE helper directory [$directory] must be a real directory.");
        }

        $root = $paths->resolve($path);

        if (! is_dir($root)) {
            if (@lstat($root) !== false) {
                throw new ModelGenerationException("The IDE helper directory [$directory] must be a real directory.");
            }

            return [];
        }

        $stale = [];

        foreach (new DirectoryIterator($root) as $entry) {
            if (! fnmatch('_ide_helper_models_*.php', $entry->getFilename())) {
                continue;
            }

            $file = $entry->getPathname();
            $path = $paths->resolve($file, $root);

            if (! Filesystem::isLink($file) && is_file($path)) {
                $stale[] = $file;
            }
        }

        return $stale;
    }
}
