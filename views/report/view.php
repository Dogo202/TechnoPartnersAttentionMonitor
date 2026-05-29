<?php
/** @var \yii\web\View $this */
/** @var array $metrics */
/** @var int $sessionId */

use app\modules\attentionMonitor\assets\AttentionMonitorAsset;
use yii\helpers\Html;

$bundle = AttentionMonitorAsset::register($this);
$reportJs = $bundle->baseUrl . '/js/report.js';

// Chart.js c CDN — лёгкое и без сборки.
$this->registerJsFile(
    'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js',
    ['position' => \yii\web\View::POS_END]
);
$this->registerJsFile($reportJs, [
    'position' => \yii\web\View::POS_END,
    'depends'  => [AttentionMonitorAsset::class],
]);

$this->title = 'Отчёт по сессии #' . $sessionId;

$metricsJson = json_encode($metrics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$this->registerJs("AttentionReport.init({$metricsJson});", \yii\web\View::POS_END);

$s = $metrics['session'];
$t = $metrics['totals'];
$c = $metrics['counters'];
$l = $metrics['longest'];

function fmtHM(int $sec): string {
    $m = intdiv($sec, 60); $s = $sec % 60;
    return sprintf('%d:%02d', $m, $s);
}
?>
<div class="am-wrap">
    <h1 class="am-h1">Отчёт по уроку #<?= (int)$s['id'] ?></h1>
    <div class="am-sub">
        Ученик: <b><?= Html::encode((string)$s['student_id']) ?></b> ·
        Старт: <?= date('Y-m-d H:i:s', (int)$s['started_at']) ?> ·
        Финиш: <?= $s['ended_at'] ? date('Y-m-d H:i:s', (int)$s['ended_at']) : '—' ?> ·
        Длительность: <b><?= Html::encode($s['duration_human']) ?></b>
        <?php if ($s['is_active']): ?>
            <span class="am-conn warn" style="margin-left:8px">сессия активна</span>
        <?php endif; ?>
    </div>

    <div class="am-card am-row">
        <div class="am-col" style="max-width:160px; display:flex; flex-direction:column; align-items:center; gap:8px">
            <div id="am-score" class="am-score-circle">
                <span class="num">0</span><span class="pct">/100</span>
            </div>
            <div style="font-size:12px;color:#6b7280;text-align:center">Общая вовлечённость</div>
        </div>

        <div class="am-col">
            <div class="am-kpi-grid">
                <div class="am-kpi">
                    <div class="label">Вовлечён</div>
                    <div class="value" style="color:#15803d"><?= $t['engaged']['minutes'] ?> мин</div>
                    <div class="sub"><?= $t['engaged']['percent'] ?>% · <?= $t['engaged']['seconds'] ?> c</div>
                </div>
                <div class="am-kpi">
                    <div class="label">Отвлечён</div>
                    <div class="value" style="color:#b45309"><?= $t['distracted']['minutes'] ?> мин</div>
                    <div class="sub"><?= $t['distracted']['percent'] ?>% · <?= $c['distractions_count'] ?> раз(а)</div>
                </div>
                <div class="am-kpi">
                    <div class="label">Отсутствует</div>
                    <div class="value" style="color:#374151"><?= $t['absent']['minutes'] ?> мин</div>
                    <div class="sub"><?= $t['absent']['percent'] ?>% · <?= $c['absences_count'] ?> раз(а)</div>
                </div>
                <div class="am-kpi">
                    <div class="label">Поднимал руку</div>
                    <div class="value" style="color:#1d4ed8"><?= $c['hand_raises_count'] ?> раз</div>
                    <div class="sub"><?= $t['hand_up']['minutes'] ?> мин (<?= $t['hand_up']['percent'] ?>%)</div>
                </div>
            </div>
        </div>
    </div>

    <div class="am-card">
        <h3 style="margin:0 0 8px">Таймлайн урока</h3>
        <div class="am-timeline-wrap">
            <div id="am-timeline" class="am-timeline"></div>
            <div id="am-timeline-axis" class="am-timeline-axis"></div>
        </div>
        <div class="am-legend">
            <span><span class="dot s1"></span>Вовлечён</span>
            <span><span class="dot s2"></span>Отвлечён</span>
            <span><span class="dot s0"></span>Отсутствует</span>
            <span><span class="dot s3"></span>Поднял руку</span>
        </div>
    </div>

    <div class="am-card">
        <h3 style="margin:0 0 8px">Динамика вовлечённости по минутам</h3>
        <div style="height: 280px"><canvas id="am-chart"></canvas></div>
    </div>

    <div class="am-card am-row">
        <div class="am-col">
            <h3 style="margin:0 0 8px">Самый длинный эпизод отсутствия</h3>
            <?php if ($l['absent']['duration_sec'] > 0): ?>
                <div>Длительность: <b><?= fmtHM($l['absent']['duration_sec']) ?></b> (<?= $l['absent']['duration_sec'] ?> c)</div>
                <div>Начало: <b><?= $l['absent']['started_offset_min'] ?> мин</b> от старта урока</div>
            <?php else: ?>
                <div style="color:#6b7280">Ученик не выходил из кадра.</div>
            <?php endif; ?>
        </div>
        <div class="am-col">
            <h3 style="margin:0 0 8px">Самый длинный эпизод вовлечённости</h3>
            <?php if ($l['engaged']['duration_sec'] > 0): ?>
                <div>Длительность: <b><?= fmtHM($l['engaged']['duration_sec']) ?></b> (<?= $l['engaged']['duration_sec'] ?> c)</div>
                <div>Начало: <b><?= $l['engaged']['started_offset_min'] ?> мин</b> от старта урока</div>
            <?php else: ?>
                <div style="color:#6b7280">Эпизоды вовлечённости не зафиксированы.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
