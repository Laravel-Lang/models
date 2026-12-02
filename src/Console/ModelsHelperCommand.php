<?php

declare(strict_types=1);

namespace LaravelLang\Models\Console;

use DirectoryIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use LaravelLang\Config\Services\ModelLangConfig;
use LaravelLang\Exceptions\InvalidModelCommandInputException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Models\Generators\HelperGenerator;
use LaravelLang\Models\Services\ClassMapService;

use function basename;
use function dirname;
use function fnmatch;
use function is_dir;
use function is_string;
use function lstat;
use function ltrim;
use function realpath;

final class ModelsHelperCommand extends Command
{
    protected $signature = 'lang:models-helper {model?}';

    protected $description = 'Generating autocomplete translatable properties for models';

    public function __invoke(Filesystem $filesystem, ModelLangConfig $config): int
    {
        if ($this->argument('model') === null && ! $this->cleanUp($config->helpers)) {
            return self::FAILURE;
        }

        $this->process($filesystem);

        return self::SUCCESS;
    }

    protected function process(Filesystem $filesystem): void
    {
        foreach ($this->models() as $model) {
            $this->components->task($model, fn () => $this->generate($model, $filesystem));
        }
    }

    protected function generate(string $model, Filesystem $filesystem): void
    {
        (new HelperGenerator($model, [], $filesystem))->generate();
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

    protected function cleanUp(string $directory): bool
    {
        // Trailing separators and "/." can hide a symlink from is_link().
        $path = dirname($directory . '/.');

        while ($path !== '.' && basename($path) === '.') {
            $path = dirname($path);
        }

        if ($directory === '' || Filesystem::isLink($path) || (@lstat($path) !== false && ! is_dir($path))) {
            $this->components->error("The IDE helper directory [$directory] must be a real directory.");

            return false;
        }

        if (($root = realpath($path)) === false) {
            return true;
        }

        foreach (new DirectoryIterator($root) as $entry) {
            if (! fnmatch('_ide_helper_models_*.php', $entry->getFilename()) || ! $entry->isFile()) {
                continue;
            }

            $file = $entry->getPathname();

            if (! Filesystem::isLink($file) && ! File::delete($file)) {
                $this->components->error("Unable to remove the IDE helper file [$file].");

                return false;
            }
        }

        return true;
    }
}
