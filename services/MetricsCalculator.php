<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\services;

use app\modules\attentionMonitor\models\AttentionLog;
use app\modules\attentionMonitor\models\AttentionSession;
use yii\web\NotFoundHttpException;

/**
 * Считает агрегированные метрики по сессии за один проход (O(N)).
 *
 *  Формула общей вовлечённости:
 *      score = ( engaged + 0.3 * distracted + 0.5 * hand_up ) / total_present * 100
 *  где total_present = total - absent (отсутствия не штрафуют, но и не дают балла,
 *  иначе при первом же выходе из кадра показатель «пробивается» вниз и не отражает
 *  реальное качество урока). Если ученик не отсутствовал — формула эквивалентна
 *  взвешенной сумме по всему уроку.
 *
 *  Бонус: hand_up считается «активным участием» — слегка дороже distracted, дешевле
 *  чистого engaged (рука поднята, но взгляд может быть в сторону учителя).
 */
class MetricsCalculator
{
    private const W_ENGAGED    = 1.0;
    private const W_DISTRACTED = 0.3;
    private const W_HAND_UP    = 0.5;

    /** @var array<int,string> */
    public const STATUS_NAMES = [
        AttentionLog::STATUS_ABSENT     => 'absent',
        AttentionLog::STATUS_ENGAGED    => 'engaged',
        AttentionLog::STATUS_DISTRACTED => 'distracted',
        AttentionLog::STATUS_HAND_UP    => 'hand_up',
    ];

    /**
     * @throws NotFoundHttpException если сессия не найдена
     */
    public function calculate(int $sessionId): array
    {
        $session = AttentionSession::findOne($sessionId);
        if ($session === null) {
            throw new NotFoundHttpException("Session #{$sessionId} not found");
        }

        // Тянем только нужные колонки — экономим память при долгих уроках.
        $rows = AttentionLog::find()
            ->select(['status', 'created_at'])
            ->where(['session_id' => $sessionId])
            ->orderBy(['created_at' => SORT_ASC])
            ->asArray()
            ->all();

        $startedAt = (int)$session->started_at;
        $endedAt   = (int)($session->ended_at ?? (empty($rows) ? $startedAt : end($rows)['created_at']));
        $totalSec  = max(1, $endedAt - $startedAt);

        $counts = [
            AttentionLog::STATUS_ABSENT     => 0,
            AttentionLog::STATUS_ENGAGED    => 0,
            AttentionLog::STATUS_DISTRACTED => 0,
            AttentionLog::STATUS_HAND_UP    => 0,
        ];

        // Переходы: считаем число «фактов» отвлечения и выходов из кадра.
        $transitions = [
            AttentionLog::STATUS_DISTRACTED => 0,
            AttentionLog::STATUS_ABSENT     => 0,
            AttentionLog::STATUS_HAND_UP    => 0,
        ];

        // Эпизоды — для каждого статуса считаем (start_offset, duration) самого длинного.
        $longest = [
            AttentionLog::STATUS_ABSENT  => ['duration' => 0, 'started_offset' => 0],
            AttentionLog::STATUS_ENGAGED => ['duration' => 0, 'started_offset' => 0],
        ];
        $handUpTotalSec = 0;
        $handUpEpisodes = 0;

        $prevStatus = null;
        $runStatus  = null;
        $runStart   = null;
        $runLen     = 0;

        $finalizeRun = function () use (&$runStatus, &$runStart, &$runLen, &$longest, &$handUpTotalSec, &$handUpEpisodes, $startedAt) {
            if ($runStatus === null || $runLen === 0) {
                return;
            }
            if (isset($longest[$runStatus]) && $runLen > $longest[$runStatus]['duration']) {
                $longest[$runStatus] = [
                    'duration'       => $runLen,
                    'started_offset' => max(0, $runStart - $startedAt),
                ];
            }
            if ($runStatus === AttentionLog::STATUS_HAND_UP) {
                $handUpTotalSec += $runLen;
                $handUpEpisodes++;
            }
        };

        foreach ($rows as $r) {
            $status = (int)$r['status'];
            $ts     = (int)$r['created_at'];

            $counts[$status] = ($counts[$status] ?? 0) + 1;

            if ($prevStatus !== null && $status !== $prevStatus && isset($transitions[$status])) {
                $transitions[$status]++;
            }
            $prevStatus = $status;

            if ($runStatus === null) {
                $runStatus = $status;
                $runStart  = $ts;
                $runLen    = 1;
                continue;
            }
            if ($status === $runStatus) {
                $runLen++;
            } else {
                $finalizeRun();
                $runStatus = $status;
                $runStart  = $ts;
                $runLen    = 1;
            }
        }
        $finalizeRun();

        // Засчитываем «первое попадание» в distracted/absent/hand_up как 1 переход.
        if (!empty($rows)) {
            $firstStatus = (int)$rows[0]['status'];
            if (isset($transitions[$firstStatus])) {
                $transitions[$firstStatus]++;
            }
        }

        $engagedSec    = $counts[AttentionLog::STATUS_ENGAGED];
        $distractedSec = $counts[AttentionLog::STATUS_DISTRACTED];
        $absentSec     = $counts[AttentionLog::STATUS_ABSENT];
        $handUpSec     = $counts[AttentionLog::STATUS_HAND_UP];

        $presentSec    = max(1, $engagedSec + $distractedSec + $handUpSec);
        $score = (
            self::W_ENGAGED * $engagedSec
            + self::W_DISTRACTED * $distractedSec
            + self::W_HAND_UP * $handUpSec
        ) / $presentSec * 100;
        $score = max(0, min(100, (int)round($score)));

        return [
            'session' => [
                'id'             => (int)$session->id,
                'student_id'     => (string)$session->student_id,
                'started_at'     => $startedAt,
                'ended_at'       => $endedAt,
                'duration_sec'   => $totalSec,
                'duration_human' => $this->humanDuration($totalSec),
                'status'         => (int)$session->status,
                'is_active'      => $session->isActive(),
            ],
            'totals' => [
                'engaged'    => $this->pack($engagedSec,    $totalSec),
                'distracted' => $this->pack($distractedSec, $totalSec),
                'absent'     => $this->pack($absentSec,     $totalSec),
                'hand_up'    => $this->pack($handUpSec,     $totalSec),
            ],
            'counters' => [
                'distractions_count' => $transitions[AttentionLog::STATUS_DISTRACTED],
                'absences_count'     => $transitions[AttentionLog::STATUS_ABSENT],
                'hand_raises_count'  => $handUpEpisodes,
            ],
            'longest' => [
                'absent' => [
                    'duration_sec'       => $longest[AttentionLog::STATUS_ABSENT]['duration'],
                    'started_offset_sec' => $longest[AttentionLog::STATUS_ABSENT]['started_offset'],
                    'started_offset_min' => round($longest[AttentionLog::STATUS_ABSENT]['started_offset'] / 60, 2),
                ],
                'engaged' => [
                    'duration_sec'       => $longest[AttentionLog::STATUS_ENGAGED]['duration'],
                    'started_offset_sec' => $longest[AttentionLog::STATUS_ENGAGED]['started_offset'],
                    'started_offset_min' => round($longest[AttentionLog::STATUS_ENGAGED]['started_offset'] / 60, 2),
                ],
            ],
            'engagement_score' => $score,
            'timeline'  => $this->buildTimeline($rows, $startedAt, $endedAt),
            'per_minute' => $this->buildPerMinute($rows, $startedAt, $endedAt),
        ];
    }

    private function pack(int $sec, int $total): array
    {
        return [
            'seconds' => $sec,
            'minutes' => round($sec / 60, 2),
            'percent' => $total > 0 ? round($sec / $total * 100, 1) : 0.0,
        ];
    }

    private function humanDuration(int $sec): string
    {
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    /**
     * Сегменты для таймлайна: одинаковые подряд состояния схлопываются.
     * @return array<int,array{status:int,start_sec:int,end_sec:int}>
     */
    private function buildTimeline(array $rows, int $startedAt, int $endedAt): array
    {
        if (empty($rows)) {
            return [];
        }
        $segments = [];
        $cur = null;
        foreach ($rows as $r) {
            $status = (int)$r['status'];
            $offset = max(0, (int)$r['created_at'] - $startedAt);
            if ($cur === null) {
                $cur = ['status' => $status, 'start_sec' => $offset, 'end_sec' => $offset + 1];
                continue;
            }
            if ($status === $cur['status'] && $offset === $cur['end_sec']) {
                $cur['end_sec'] = $offset + 1;
            } else {
                $segments[] = $cur;
                $cur = ['status' => $status, 'start_sec' => $offset, 'end_sec' => $offset + 1];
            }
        }
        if ($cur !== null) {
            $segments[] = $cur;
        }
        return $segments;
    }

    /**
     * Поминутная агрегация для графика: средний уровень вовлечённости (0..100)
     * по той же формуле, что и общий score, но в пределах окна 60 секунд.
     * @return array<int,array{minute:int,score:int,samples:int}>
     */
    private function buildPerMinute(array $rows, int $startedAt, int $endedAt): array
    {
        if (empty($rows)) {
            return [];
        }
        $minutes = [];
        foreach ($rows as $r) {
            $offset = max(0, (int)$r['created_at'] - $startedAt);
            $minute = intdiv($offset, 60);
            if (!isset($minutes[$minute])) {
                $minutes[$minute] = ['engaged' => 0, 'distracted' => 0, 'absent' => 0, 'hand_up' => 0, 'samples' => 0];
            }
            $minutes[$minute][self::STATUS_NAMES[(int)$r['status']]]++;
            $minutes[$minute]['samples']++;
        }

        $totalMinutes = max(1, (int)ceil(($endedAt - $startedAt) / 60));
        $out = [];
        for ($m = 0; $m < $totalMinutes; $m++) {
            $b = $minutes[$m] ?? ['engaged' => 0, 'distracted' => 0, 'absent' => 0, 'hand_up' => 0, 'samples' => 0];
            $present = max(1, $b['engaged'] + $b['distracted'] + $b['hand_up']);
            $score = (
                self::W_ENGAGED * $b['engaged']
                + self::W_DISTRACTED * $b['distracted']
                + self::W_HAND_UP * $b['hand_up']
            ) / $present * 100;
            $out[] = [
                'minute'  => $m,
                'score'   => $b['samples'] === 0 ? 0 : max(0, min(100, (int)round($score))),
                'samples' => $b['samples'],
            ];
        }
        return $out;
    }
}
