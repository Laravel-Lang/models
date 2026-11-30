<?php

declare(strict_types=1);

namespace LaravelLang\Models\Services;

use Illuminate\Filesystem\Filesystem;
use LaravelLang\Exceptions\ModelGenerationException;
use PhpToken;
use Throwable;

use function array_reverse;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function file_get_contents;
use function fileperms;
use function fopen;
use function fwrite;
use function implode;
use function is_dir;
use function is_file;
use function is_link;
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
        $filesystem = new Filesystem;
        $staged     = [];
        $published  = [];

        try {
            foreach ($files as [$path, $contents]) {
                $current = static::read($path);

                if ($path === $parent && $current !== $original) {
                    throw new ModelGenerationException("The model source [$path] changed during generation.");
                }

                if ($current !== null && static::normalize($current) === static::normalize($contents)) {
                    continue;
                }

                if ($path !== $parent && ($current !== null || is_link($path))) {
                    throw new ModelGenerationException("The specified model already has a translation repository. Existing file [$path] differs from the generated file.");
                }

                PhpToken::tokenize($contents, TOKEN_PARSE);
                $staged[] = [$path, static::stage($path, $contents, $current !== null), $current, $contents];
            }

            // The existing model source is published last, once all companions are in place.
            foreach ($staged as [$path, $temporary, $current, $contents]) {
                if (static::read($path) !== $current || is_link($path) || ! @rename($temporary, $path)) {
                    throw new ModelGenerationException("Unable to publish generated file [$path].");
                }

                if ($current === null) {
                    $published[] = [$path, $contents];
                }
            }
        } catch (Throwable $exception) {
            $remaining = [];

            foreach (array_reverse($published) as [$path, $contents]) {
                if (is_link($path) || @file_get_contents($path) !== $contents || ! $filesystem->delete($path)) {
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
                if (is_file($temporary)) {
                    $filesystem->delete($temporary);
                }
            }
        }
    }

    protected static function read(string $path): ?string
    {
        clearstatcache(true, $path);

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

    protected static function stage(string $path, string $contents, bool $exists): string
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            throw new ModelGenerationException("Unable to create generation directory [$directory].");
        }

        $temporary = $directory . '/.mona-' . bin2hex(random_bytes(12));
        $stream    = @fopen($temporary, 'xb');

        if ($stream === false) {
            throw new ModelGenerationException("Unable to stage generated file [$path].");
        }

        try {
            $written = @fwrite($stream, $contents);
        } finally {
            $closed = @fclose($stream);
        }

        $mode = $exists ? @fileperms($path) : 0o666 & ~umask();

        if ($written !== strlen($contents)
            || ! $closed
            || $mode === false
            || ! @chmod($temporary, $mode & 0o777)
        ) {
            (new Filesystem)->delete($temporary);

            throw new ModelGenerationException("Unable to stage generated file [$path].");
        }

        return $temporary;
    }
}
