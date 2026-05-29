<?php
declare(strict_types=1);

use yii\db\Migration;

/**
 * Таблица attention_logs — посекундный лог состояний.
 *
 * status:
 *  0 = absent     (нет в кадре > 2 сек)
 *  1 = engaged    (лицо к экрану / смотрит в тетрадь)
 *  2 = distracted (отвернулся в сторону)
 *  3 = hand_up    (бонус — поднятая рука)
 *
 * Для класса из 30 учеников = ~30 INSERT/сек постоянно.
 * Композитный индекс (session_id, created_at) — для быстрой выборки
 * таймсерии одной сессии в правильном порядке (covering scan).
 */
class m260101_000002_create_attention_logs_table extends Migration
{
    public function safeUp(): void
    {
        // FK определён inline через "CONSTRAINT … FOREIGN KEY" — так работает и
        // на MySQL/Postgres, и на SQLite (где ALTER TABLE ADD CONSTRAINT не поддержан).
        $this->createTable('{{%attention_logs}}', [
            'id'         => $this->bigPrimaryKey(),
            'session_id' => $this->bigInteger()->notNull(),
            'status'     => $this->tinyInteger()->notNull(),
            'created_at' => $this->integer()->notNull(),
            'CONSTRAINT fk_attention_logs_session FOREIGN KEY (session_id)'
                . ' REFERENCES {{%attention_sessions}}(id) ON DELETE CASCADE ON UPDATE CASCADE',
        ]);

        $this->createIndex(
            'idx-attention_logs-session_time',
            '{{%attention_logs}}',
            ['session_id', 'created_at']
        );

        $this->createIndex(
            'uq-attention_logs-session_time',
            '{{%attention_logs}}',
            ['session_id', 'created_at'],
            true
        );
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%attention_logs}}');
    }
}
