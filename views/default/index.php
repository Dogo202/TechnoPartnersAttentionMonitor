<?php
/** @var \yii\web\View $this */
/** @var string $studentId */

use app\modules\attentionMonitor\assets\AttentionMonitorAsset;
use yii\helpers\Html;
use yii\helpers\Url;

$bundle = AttentionMonitorAsset::register($this);
$trackerJs = $bundle->baseUrl . '/js/tracker.js';

// Обычный <script>: глобал window.AttentionMonitor создаётся синхронно,
// MediaPipe импортируется dynamic import() уже внутри start() при клике.
$this->registerJsFile($trackerJs, [
    'position' => \yii\web\View::POS_END,
    'depends'  => [AttentionMonitorAsset::class],
]);

$this->title = 'Attention Monitor';

// URL rules with <id:\d+> constraint требуют, чтобы в Url::to id был числом,
// иначе генерация URL падает в querystring-форму (api/log?id=…).
// Передаём sentinel-число, потом меняем его на {id} для JS.
$ID_SENTINEL = 99999999;
$endpointsJs = [
    'start'  => Url::to(['/attention-monitor/api/session-start']),
    'log'    => str_replace((string)$ID_SENTINEL, '{id}', Url::to(['/attention-monitor/api/log',            'id' => $ID_SENTINEL])),
    'finish' => str_replace((string)$ID_SENTINEL, '{id}', Url::to(['/attention-monitor/api/session-finish', 'id' => $ID_SENTINEL])),
];

$csrf = Yii::$app->request->csrfToken;
$bootstrapJson = json_encode([
    'studentId' => $studentId,
    'csrf'      => $csrf,
    'endpoints' => $endpointsJs,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// Тонкий inline-модуль: ждёт глобальный AttentionMonitor (его экспортирует tracker.js)
// и инициализирует его, когда модуль загрузится.
$this->registerJs(<<<JS
(function () {
    const cfg = {$bootstrapJson};
    if (!window.AttentionMonitor) {
        const box = document.getElementById('am-log');
        if (box) box.textContent = 'ОШИБКА: tracker.js не загрузился (проверьте /assets/.../js/tracker.js)';
        const conn = document.getElementById('am-conn');
        if (conn) { conn.className = 'am-conn err'; conn.textContent = 'tracker.js не загружен'; }
        return;
    }
    window.AttentionMonitor.init({
        studentId: cfg.studentId,
        csrf:      cfg.csrf,
        endpoints: cfg.endpoints,
        dom: {
            video:       document.getElementById('am-video'),
            badge:       document.getElementById('am-badge'),
            conn:        document.getElementById('am-conn'),
            stats:       document.getElementById('am-stats'),
            log:         document.getElementById('am-log'),
            startBtn:    document.getElementById('am-start'),
            stopBtn:     document.getElementById('am-stop'),
            reportLink:  document.getElementById('am-report-link'),
        },
    });
})();
JS, \yii\web\View::POS_END);
?>
<div class="am-wrap">
    <h1 class="am-h1">Attention Monitor — урок</h1>
    <div class="am-sub">
        Ученик: <b><?= Html::encode($studentId) ?></b>.
        Видео и кадры не покидают браузер. На сервер отправляются только метки состояний и время.
    </div>

    <div class="am-card">
        <div class="am-row">
            <div class="am-col">
                <div class="am-video-box">
                    <video id="am-video" autoplay muted playsinline></video>
                    <div id="am-badge" class="am-status-badge" data-status="0">ожидание…</div>
                </div>
                <div class="am-controls">
                    <button id="am-start" class="am-btn">Начать урок</button>
                    <button id="am-stop"  class="am-btn danger" disabled>Завершить</button>
                    <a id="am-report-link" class="am-btn secondary" style="display:none" target="_blank" rel="noopener">Открыть отчёт</a>
                    <span id="am-conn" class="am-conn warn">не начато</span>
                </div>
            </div>

            <div class="am-col">
                <h3 style="margin:0 0 8px">Текущая сессия</h3>
                <div id="am-stats" class="am-stats">
                    <div class="k">Время</div><div class="v">—</div>
                </div>
                <h4 style="margin:16px 0 6px">Журнал</h4>
                <pre id="am-log" class="am-log">готов к запуску…</pre>
            </div>
        </div>
    </div>

    <div class="am-card" style="font-size:13px;color:#475569">
        <b>Состояния:</b>
        <span class="am-legend">
            <span><span class="dot s1"></span>Вовлечён</span>
            <span><span class="dot s2"></span>Отвлечён</span>
            <span><span class="dot s0"></span>Отсутствует</span>
            <span><span class="dot s3"></span>Поднял руку</span>
        </span>
    </div>
</div>
