<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Models\Traits;

use App\Http\Middleware\WithoutCredentials;
use App\Models\ActionLog;

trait Loggable
{
    /** Values before the first save of each attribute changed since the last log. */
    private array $unloggedPrevious = [];

    // One request may save the model several times and log it once.
    public function syncChanges()
    {
        parent::syncChanges();
        $this->unloggedPrevious += $this->getPrevious() + array_fill_keys(array_keys($this->getChanges()), null);

        return $this;
    }

    public function getLogData(string $event): array
    {
        return [];
    }

    public function shouldLogAttribute(string $attribute): bool
    {
        if ($attribute === $this->getCreatedAtColumn()
            || $attribute === $this->getUpdatedAtColumn()) {
            return false;
        }

        if (count($this->getVisible()) > 0) {
            return in_array($attribute, $this->getVisible(), true);
        }

        return ! in_array($attribute, $this->getHidden(), true);
    }

    public function createLogEntries(ActionLog $log, string $event): void
    {
        if ($event !== 'updated') {
            return;
        }

        $previous = $this->unloggedPrevious;
        $this->unloggedPrevious = [];
        $logged = (new static)->setRawAttributes($previous + $this->getAttributes(), true)->setRawAttributes($this->getAttributes());

        foreach ($logged->getDirty() as $attribute => $value) {
            // The raw values are written, the cast ones tell a structured value, which is left out.
            if ($this->shouldLogAttribute($attribute) && $this->isValidLogType($logged->getOriginal($attribute)) && $this->isValidLogType($this->getOriginal($attribute))) {
                $masked = WithoutCredentials::namesCredential($attribute);
                $log->entries()->create([
                    'attribute' => $attribute,
                    'old_value' => $masked ? 'Encrypted' : $previous[$attribute],
                    'new_value' => $masked ? 'Encrypted' : $value,
                ]);
            }
        }
    }

    public function isValidLogType($value): bool
    {
        return $value === null || $value instanceof \DateTimeInterface || is_bool($value)
            || is_string($value) || is_numeric($value);
    }

    // The journal keeps identifiers as text: compared with a number, they are read without their index.
    public function getLogsAction($actions = null): mixed
    {
        if (is_string($actions)) {
            $actions = [$actions];
        }
        if ($actions === null) {
            return ActionLog::where('model_id', (string) $this->id)
                ->orderBy('created_at', 'desc')
                ->where('model', get_class($this));
        }
        $model = $this;

        return ActionLog::where('model_id', (string) $model->id)
            ->orderBy('created_at', 'desc')
            ->where('model', get_class($model))
            ->whereIn('action', $actions);
    }
}
