<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $session_id
 * @property int $status
 * @property int $created_at
 */
class AttentionLog extends ActiveRecord
{
    public const STATUS_ABSENT     = 0;
    public const STATUS_ENGAGED    = 1;
    public const STATUS_DISTRACTED = 2;
    public const STATUS_HAND_UP    = 3; // бонус

    public const ALL_STATUSES = [
        self::STATUS_ABSENT,
        self::STATUS_ENGAGED,
        self::STATUS_DISTRACTED,
        self::STATUS_HAND_UP,
    ];

    public static function tableName(): string
    {
        return '{{%attention_logs}}';
    }

    public function rules(): array
    {
        return [
            [['session_id', 'status', 'created_at'], 'required'],
            [['session_id', 'created_at'], 'integer', 'min' => 1],
            [['status'], 'in', 'range' => self::ALL_STATUSES],
        ];
    }
}
