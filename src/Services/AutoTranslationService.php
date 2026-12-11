<?php

declare(strict_types=1);

namespace LaravelLang\Models\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LaravelLang\Locales\Facades\Locales;
use LaravelLang\Models\Eloquent\Translation;
use LaravelLang\Translator\Translator;

use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function is_string;
use function reset;
use function trim;

class AutoTranslationService
{
    public function __construct(protected Translator $translator) {}

    /**
     * @param  Collection<array-key, Translation>  $translations
     * @param  Closure(string, string, string): Model  $setTranslation
     */
    public function translate(Collection $translations, Closure $setTranslation): void
    {
        $changes = [];

        foreach ($translations as $translation) {
            $locale = $translation->getAttribute('locale');

            if (! is_string($locale)) {
                continue;
            }

            $dirty = $translation->getDirty();

            foreach ($translation->translatable() as $column) {
                if (array_key_exists($column, $dirty)) {
                    $changes[$column][$locale] = $translation->getAttribute($column);
                }
            }
        }

        if ($changes === []) {
            return;
        }

        $current  = Locales::current(false);
        $fallback = Locales::fallback(false);
        $locales  = Locales::installed(false)->all();

        foreach ($changes as $column => $values) {
            $sources = array_filter($values, static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
            $source  = $sources[$current] ?? $sources[$fallback] ?? reset($sources);

            if ($source === false) {
                continue;
            }

            foreach (array_diff($locales, array_keys($values)) as $locale) {
                $setTranslation($column, $this->translator->translate($source, $locale), $locale);
            }
        }
    }
}
