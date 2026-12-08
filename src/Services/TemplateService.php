<?php

declare(strict_types=1);

namespace LaravelLang\Models\Services;

use function sprintf;
use function strtr;

class TemplateService
{
    public static function quote(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    /** @param array<array-key, string> $data */
    public static function replaceFormat(string $template, array $data, string $format): string
    {
        $replacements = [];

        foreach ($data as $key => $value) {
            $replacements[sprintf($format, $key)] = $value;
        }

        return strtr($template, $replacements);
    }
}
