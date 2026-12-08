<?php

declare(strict_types=1);

namespace LaravelLang\Models\Services;

use Composer\Autoload\ClassLoader;
use Composer\ClassMapGenerator\ClassMapGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LaravelLang\Config\Services\ModelLangConfig;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Models\Eloquent\Translation;
use LaravelLang\Models\HasTranslations;
use ReflectionClass;
use SplFileInfo;

use function class_exists;
use function is_dir;
use function is_file;
use function is_string;
use function ltrim;
use function preg_match;

class ClassMapService
{
    /** @return array<int, class-string> */
    public static function translatable(): array
    {
        return (new Collection(static::map()))
            ->keys()
            ->filter(static fn (string $class): bool => static::load($class) && static::isTranslatable($class))
            ->all();
    }

    public static function path(string $class): ?string
    {
        return (new Collection(static::map()))
            ->filter(static fn (string $path, string $name): bool => $name === ltrim($class, '\\'))
            ->first();
    }

    /** @return array<class-string> */
    public static function available(): array
    {
        return (new Collection(static::map()))
            ->keys()
            ->filter(static fn (string $class): bool => static::load($class) && static::canTranslatable($class))
            ->sort()
            ->values()
            ->all();
    }

    /** @phpstan-assert-if-true =class-string $class */
    public static function load(string $class): bool
    {
        $class = ltrim($class, '\\');

        if (! preg_match('/\A[a-z_\x80-\xff][a-z0-9_\x80-\xff]*(?:\\\\[a-z_\x80-\xff][a-z0-9_\x80-\xff]*)*\z/i', $class)) {
            return false;
        }

        $paths = app(ProjectPath::class);

        if (class_exists($class, false)) {
            $source = (new ReflectionClass($class))->getFileName();

            return ! is_string($source) || is_file($paths->resolve($source));
        }

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            if (($candidate = $loader->findFile($class)) === false || ! is_file($file = $paths->resolve($candidate))) {
                continue;
            }

            require_once $file;

            if (class_exists($class, false)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<class-string, non-empty-string> */
    protected static function map(): array
    {
        $generator  = static::generator();
        $paths      = app(ProjectPath::class);
        $filesystem = app(Filesystem::class);

        foreach (static::modelsPath() as $path) {
            $path = $paths->resolve($path);

            if (is_file($path)) {
                $generator->scanPaths([new SplFileInfo($path)]);
            } elseif (is_dir($path)) {
                $generator->scanPaths($filesystem->files($path));
            }
        }

        return $generator->getClassMap()->getMap();
    }

    protected static function generator(): ClassMapGenerator
    {
        return new ClassMapGenerator;
    }

    /** @return array<array-key, string> */
    protected static function modelsPath(): array
    {
        return Arr::wrap(app(ModelLangConfig::class)->directories);
    }

    protected static function isTranslatable(string $class): bool
    {
        return ClassUsesService::usesTrait($class, HasTranslations::class);
    }

    protected static function canTranslatable(string $class): bool
    {
        return ClassUsesService::usesClass($class, Model::class)
            && ! ClassUsesService::usesClass($class, Translation::class);
    }
}
