<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property string $student_id
 * @property int    $started_at
 * @property int|null $ended_at
 * @property int    $status
 * @property string|null $meta
 *
 * @property AttentionLog[] $logs
 */
class AttentionSession extends ActiveRecord
{
    public const STATUS_ACTIVE   = 0;
    public const STATUS_FINISHED = 1;
    public const STATUS_ABORTED  = 2;

    public static function tableName(): string
    {
        return '{{%attention_sessions}}';
    }

    public function rules(): array
    {
        return [
            [['student_id', 'started_at'], 'required'],
            [['started_at', 'ended_at', 'status'], 'integer'],
            [['student_id'], 'string', 'max' => 64],
            [['meta'], 'string'],
            [['status'], 'default', 'value' => self::STATUS_ACTIVE],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_FINISHED, self::STATUS_ABORTED]],
        ];
    }

    public function getLogs(): ActiveQuery
    {
        return $this->hasMany(AttentionLog::class, ['session_id' => 'id'])
            ->orderBy(['created_at' => SORT_ASC]);
    }

    public function isActive(): bool
    {
        return (int)$this->status === self::STATUS_ACTIVE;
    }

    public function finish(?int $endedAt = null): bool
    {
        $this->ended_at = $endedAt ?? time();
        $this->status = self::STATUS_FINISHED;
        return $this->save(false, ['ended_at', 'status']);
    }
}
