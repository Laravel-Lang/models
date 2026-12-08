<?php

declare(strict_types=1);

namespace LaravelLang\Models\Services;

use Illuminate\Support\Facades\File;
use LaravelLang\Exceptions\ModelGenerationException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use PhpToken;
use Throwable;

use function array_reverse;
use function bin2hex;
use function chmod;
use function dirname;
use function fclose;
use function file_get_contents;
use function fileperms;
use function fopen;
use function fwrite;
use function implode;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rename;
use function str_replace;
use function strlen;
use function umask;

class ModelGenerationService
{
    /** @param list<array{string, string}> $files */
    public static function publish(array $files, string $parent, string $original): void
    {
        $paths     = app(ProjectPath::class);
        $staged    = [];
        $published = [];
        $targets   = [];

        foreach ($files as [$path, $contents]) {
            $targets[] = [static::target($paths, $path), $contents];
        }

        $parent = static::target($paths, $parent);

        try {
            foreach ($targets as [$path, $contents]) {
                $current = static::read($paths, $path);

                if ($path === $parent && $current !== $original) {
                    throw new ModelGenerationException("The model source [$path] changed during generation.");
                }

                if ($current !== null && static::normalize($current) === static::normalize($contents)) {
                    continue;
                }

                if ($path !== $parent && $current !== null) {
                    throw new ModelGenerationException("The specified model already has a translation repository. Existing file [$path] differs from the generated file.");
                }

                PhpToken::tokenize($contents, TOKEN_PARSE);
                $staged[] = [$path, static::stage($paths, $path, $contents, $current !== null), $current, $contents];
            }

            // The existing model source is published last, once all companions are in place.
            foreach ($staged as [$path, $temporary, $current, $contents]) {
                if (static::read($paths, $path) !== $current
                    || ! @rename(static::target($paths, $temporary), static::target($paths, $path))
                ) {
                    throw new ModelGenerationException("Unable to publish generated file [$path].");
                }

                if ($current === null) {
                    $published[] = [$path, $contents];
                }
            }
        } catch (Throwable $exception) {
            $remaining = [];

            foreach (array_reverse($published) as [$path, $contents]) {
                if (! static::rollBack($paths, $path, $contents)) {
                    $remaining[] = $path;
                }
            }

            if ($remaining !== []) {
                throw new ModelGenerationException(
                    $exception->getMessage() . ' Unable to roll back generated files [' . implode(', ', $remaining) . '].',
                    code: 0,
                    previous: $exception,
                );
            }

            throw $exception;
        } finally {
            foreach ($staged as [, $temporary]) {
                static::removeTemporary($paths, $temporary);
            }
        }
    }

    protected static function target(ProjectPath $paths, string $path): string
    {
        $target = $paths->resolve($path);

        if (Filesystem::isLink($path)) {
            throw new ModelGenerationException("The generated file [$path] cannot be a symbolic link.");
        }

        return $target;
    }

    protected static function rollBack(ProjectPath $paths, string $path, string $contents): bool
    {
        try {
            return static::read($paths, $path) === $contents && File::delete(static::target($paths, $path));
        } catch (ModelGenerationException|SourcePathException) {
            return false;
        }
    }

    protected static function removeTemporary(ProjectPath $paths, string $temporary): void
    {
        try {
            $path = static::target($paths, $temporary);

            if (is_file($path)) {
                File::delete($path);
            }
        } catch (ModelGenerationException|SourcePathException) {
            // The temporary path no longer resolves to a regular project file.
        }
    }

    protected static function read(ProjectPath $paths, string $path): ?string
    {
        $path = static::target($paths, $path);

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new ModelGenerationException("Unable to read [$path].");
        }

        return $contents;
    }

    protected static function normalize(string $contents): string
    {
        return str_replace("\r\n", "\n", $contents);
    }

    protected static function stage(ProjectPath $paths, string $path, string $contents, bool $exists): string
    {
        $directory = $paths->resolve(dirname($path));

        if (! is_dir($directory) && ! @mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            throw new ModelGenerationException("Unable to create generation directory [$directory].");
        }

        $temporary = static::target($paths, $directory . '/.mona-' . bin2hex(random_bytes(12)));
        $stream    = @fopen($temporary, 'xb');

        if ($stream === false) {
            throw new ModelGenerationException("Unable to stage generated file [$path].");
        }

        try {
            try {
                $written = @fwrite($stream, $contents);
            } finally {
                $closed = @fclose($stream);
            }

            $mode = $exists ? @fileperms(static::target($paths, $path)) : 0o666 & ~umask();

            if ($written !== strlen($contents)
                || ! $closed
                || $mode === false
                || ! @chmod(static::target($paths, $temporary), $mode & 0o777)
            ) {
                throw new ModelGenerationException("Unable to stage generated file [$path].");
            }
        } catch (Throwable $exception) {
            static::removeTemporary($paths, $temporary);

            throw $exception;
        }

        return $temporary;
    }
}
