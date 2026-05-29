<?php
declare(strict_types=1);

use yii\db\Migration;

/**
 * Таблица attention_sessions — урок одного ученика.
 *
 * status:
 *  0 = active   (идёт сейчас)
 *  1 = finished (завершена корректно)
 *  2 = aborted  (закрыта по таймауту / без явного finish)
 */
class m260101_000001_create_attention_sessions_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%attention_sessions}}', [
            'id'         => $this->bigPrimaryKey(),
            'student_id' => $this->string(64)->notNull(),
            'started_at' => $this->integer()->notNull(),
            'ended_at'   => $this->integer()->null(),
            'status'     => $this->tinyInteger()->notNull()->defaultValue(0),
            'meta'       => $this->text()->null(),
        ]);

        $this->createIndex('idx-attention_sessions-student',  '{{%attention_sessions}}', 'student_id');
        $this->createIndex('idx-attention_sessions-started',  '{{%attention_sessions}}', 'started_at');
        $this->createIndex('idx-attention_sessions-status',   '{{%attention_sessions}}', 'status');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%attention_sessions}}');
    }
}
