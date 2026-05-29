/**
 * Attention Monitor — рендер отчёта.
 *  - таймлайн (CSS-полоса с сегментами)
 *  - график вовлечённости по минутам (Chart.js — загружается из CDN, см. view)
 *  - круговой индекс engagement
 */
(function () {
    'use strict';

    function init(metrics) {
        renderScore(metrics.engagement_score);
        renderTimeline(metrics.timeline, metrics.session.duration_sec);
        renderChart(metrics.per_minute);
    }

    function renderScore(score) {
        const el = document.getElementById('am-score');
        if (!el) return;
        el.style.setProperty('--p', score);
        el.querySelector('.num').textContent = score;
    }

    function renderTimeline(segments, totalSec) {
        const root = document.getElementById('am-timeline');
        if (!root) return;
        root.innerHTML = '';
        if (!segments || segments.length === 0 || totalSec <= 0) {
            root.innerHTML = '<div class="seg" data-s="0" style="width:100%"></div>';
            return;
        }
        const frag = document.createDocumentFragment();
        for (const seg of segments) {
            const w = ((seg.end_sec - seg.start_sec) / totalSec) * 100;
            if (w <= 0) continue;
            const div = document.createElement('div');
            div.className = 'seg';
            div.dataset.s = String(seg.status);
            div.style.width = w + '%';
            div.title = labelFor(seg.status) + ' · ' + fmt(seg.start_sec) + ' → ' + fmt(seg.end_sec);
            frag.appendChild(div);
        }
        root.appendChild(frag);

        const axis = document.getElementById('am-timeline-axis');
        if (axis) {
            axis.innerHTML = '';
            const steps = 5;
            for (let i = 0; i <= steps; i++) {
                const span = document.createElement('span');
                span.textContent = fmt(Math.round(totalSec * i / steps));
                axis.appendChild(span);
            }
        }
    }

    function renderChart(perMinute) {
        const ctx = document.getElementById('am-chart');
        if (!ctx || typeof Chart === 'undefined') return;
        const labels = perMinute.map(p => p.minute + ' мин');
        const data   = perMinute.map(p => p.score);

        new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [{
                    label: 'Вовлечённость, %',
                    data,
                    backgroundColor: data.map(v =>
                        v >= 70 ? 'rgba(34,197,94,.85)' :
                        v >= 40 ? 'rgba(245,158,11,.85)' :
                                  'rgba(156,163,175,.85)'
                    ),
                    borderRadius: 4,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } },
                    x: { grid: { display: false } },
                },
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: c => c.parsed.y + '%' } },
                },
            },
        });
    }

    function labelFor(s) {
        return { 0: 'Отсутствует', 1: 'Вовлечён', 2: 'Отвлечён', 3: 'Поднял руку' }[s] || '?';
    }

    function fmt(sec) {
        sec = Math.max(0, Math.floor(sec));
        const m = Math.floor(sec / 60), s = sec % 60;
        return m + ':' + String(s).padStart(2, '0');
    }

    window.AttentionReport = { init };
})();
