<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\models\forms;

use app\modules\attentionMonitor\models\AttentionLog;
use yii\base\Model;

/**
 * Валидатор пачки логов от клиента.
 *
 * Ожидаемый JSON:
 *  { "events": [ { "ts": 1717000000, "status": 1 }, ... ] }
 *
 * Битые/повторяющиеся события отбрасываются, остальное сохраняется одним bulk-insert.
 */
class LogBatchForm extends Model
{
    /** @var array */
    public $events = [];

    /** @var int */
    public $maxBatchSize = 500;

    /** @var array<int,array{ts:int,status:int}> отфильтрованный валидный список */
    private array $cleanEvents = [];

    public function rules(): array
    {
        return [
            [['events'], 'required'],
            [['events'], 'validateEventsArray'],
        ];
    }

    public function validateEventsArray(string $attribute): void
    {
        if (!is_array($this->events)) {
            $this->addError($attribute, 'events must be an array');
            return;
        }
        if (count($this->events) === 0) {
            $this->addError($attribute, 'events array is empty');
            return;
        }
        if (count($this->events) > $this->maxBatchSize) {
            $this->addError($attribute, "batch too large (>{$this->maxBatchSize})");
            return;
        }

        $now = time();
        $minTs = $now - 24 * 3600;          // не принимаем события старше суток
        $maxTs = $now + 60;                 // допускаем небольшой clock-skew клиента

        $seen = [];
        foreach ($this->events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $ts     = isset($ev['ts'])     ? (int)$ev['ts']     : 0;
            $status = isset($ev['status']) ? (int)$ev['status'] : -1;

            if ($ts < $minTs || $ts > $maxTs) {
                continue;
            }
            if (!in_array($status, AttentionLog::ALL_STATUSES, true)) {
                continue;
            }
            // Дедупликация в рамках пачки: одна запись/сек/сессия.
            if (isset($seen[$ts])) {
                continue;
            }
            $seen[$ts] = true;

            $this->cleanEvents[] = ['ts' => $ts, 'status' => $status];
        }

        if (count($this->cleanEvents) === 0) {
            $this->addError($attribute, 'no valid events after sanitization');
        }
    }

    /** @return array<int,array{ts:int,status:int}> */
    public function getCleanEvents(): array
    {
        return $this->cleanEvents;
    }
}
