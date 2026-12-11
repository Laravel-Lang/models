<?php

declare(strict_types=1);

namespace LaravelLang\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Collection;
use LaravelLang\Config\Services\ModelLangConfig;
use LaravelLang\Exceptions\TranslationSaveRejectedException;
use LaravelLang\Models\Eloquent\Translation;
use LaravelLang\Models\Services\AutoTranslationService;
use LaravelLang\Models\Services\RelationService;
use Throwable;

use function app;
use function array_key_exists;
use function get_object_vars;
use function in_array;

trait ModelLoader
{
    public static function bootModelLoader(): void
    {
        static::saved(static function (self $model): void {
            RelationService::resolveKey($model);

            foreach ($model->translations as $translation) {
                if (! $translation->save()) {
                    throw new TranslationSaveRejectedException;
                }
            }
        });
    }

    /** @param array<array-key, mixed> $options */
    public function save(array $options = [])
    {
        $dispatcher = static::getEventDispatcher();

        if ($dispatcher === null || $dispatcher instanceof NullDispatcher) {
            return parent::save($options);
        }

        $original             = clone $this;
        $translations         = $this->relations['translations'] ?? null;
        $originalTranslations = [];

        if ($translations instanceof Collection) {
            $original->relations['translations'] = clone $translations;

            foreach ($translations as $translation) {
                if ($translation instanceof Translation) {
                    $originalTranslations[] = [$translation, clone $translation];
                }
            }
        }

        $connection = $this->getConnection();
        $level      = $connection->transactionLevel();
        $saved      = false;
        $save       = function () use ($options, &$saved): bool {
            if (! parent::save($options)) {
                throw new TranslationSaveRejectedException;
            }

            $saved = true;

            return true;
        };

        try {
            if ($level > 0) {
                return $connection->transaction($save);
            }

            // A failed commit can leave the underlying transaction open (e.g. deferred constraints).
            $connection->beginTransaction();
            $save();
            $connection->commit();

            return true;
        } catch (Throwable $exception) {
            $currentLevel = $connection->transactionLevel();

            if ($saved && $currentLevel === $level) {
                // An after-commit callback can fail after the database has accepted the writes.
                throw $exception;
            }

            try {
                if ($currentLevel > $level) {
                    $connection->rollBack($level);
                }
            } finally {
                self::restoreSaveState($this, $original);

                foreach ($originalTranslations as [$translation, $snapshot]) {
                    self::restoreSaveState($translation, $snapshot);
                }
            }

            if ($exception instanceof TranslationSaveRejectedException) {
                return false;
            }

            throw $exception;
        }
    }

    /** @param array<array-key, mixed> $options */
    public function saveWithoutTranslate(array $options = []): bool
    {
        $options['auto_translate'] = false;

        return $this->save($options);
    }

    public function initializeModelLoader(): void
    {
        if (isset($this->with['translations'])) {
            return;
        }

        if (in_array('translations', $this->with, true)) {
            return;
        }

        $this->with[] = 'translations';
    }

    /** @param array<array-key, mixed> $options */
    protected function finishSave(array $options)
    {
        $dispatcher = static::getEventDispatcher();

        if (($options['auto_translate'] ?? true)
            && $dispatcher !== null
            && ! $dispatcher instanceof NullDispatcher
            && app(ModelLangConfig::class)->autoTranslate
        ) {
            app(AutoTranslationService::class)->translate($this->translations, $this->setTranslation(...));
        }

        parent::finishSave($options);
    }

    protected function fireModelEvent($event, $halt = true)
    {
        if ($event === 'replicating') {
            // Eloquent shares loaded relations with the replica before notifying listeners.
            $this->unsetRelation('translations');
            $this->unsetRelation('translationsRaw');
        }

        return parent::fireModelEvent($event, $halt);
    }

    protected static function restoreSaveState(Model $model, Model $snapshot): void
    {
        // Eloquent synchronizes its original attributes and keys before the transaction commits.
        $model->attributes = $snapshot->attributes;
        $model->original   = $snapshot->original;
        $model->changes    = $snapshot->changes;
        if (array_key_exists('previous', get_object_vars($snapshot))) {
            $model->previous = $snapshot->previous;
        }
        $model->classCastCache     = $snapshot->classCastCache;
        $model->attributeCastCache = $snapshot->attributeCastCache;
        $model->relations          = $snapshot->relations;
        $model->connection         = $snapshot->connection;
        $model->exists             = $snapshot->exists;
        $model->wasRecentlyCreated = $snapshot->wasRecentlyCreated;
    }
}
