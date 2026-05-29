/**
 * Attention Monitor — клиентский трекер.
 *
 * Что делает:
 *  - Захватывает веб-камеру (getUserMedia, без записи).
 *  - Через MediaPipe Tasks Vision (Face Landmarker + Pose Landmarker)
 *    раз в секунду определяет состояние ученика.
 *  - Шлёт батчи событий на бэкенд. При сетевых сбоях буферизует
 *    события в localStorage и пересылает после восстановления.
 *  - Видео и кадры на сервер НЕ уходят — только {ts, status}.
 *
 * Статусы:
 *   0 absent      — лицо не детектируется > absenceThresholdSec
 *   1 engaged     — лицо к экрану ИЛИ взгляд вниз (тетрадь)
 *   2 distracted  — лицо в кадре, но голова повёрнута в сторону
 *   3 hand_up     — поднятая рука (бонус)
 *
 * Этот файл подключается обычным <script> (НЕ type="module"), чтобы
 * window.AttentionMonitor создавался синхронно при первой загрузке —
 * иначе при недоступном CDN модуля MediaPipe кнопка «Начать урок»
 * молча бы не работала. MediaPipe импортируется dynamic import()
 * прямо при клике на «Начать», а все ошибки выводятся в UI.
 */
(function () {
    'use strict';

    const STATUS = { ABSENT: 0, ENGAGED: 1, DISTRACTED: 2, HAND_UP: 3 };
    const STATUS_LABEL = {
        0: 'Отсутствует',
        1: 'Вовлечён',
        2: 'Отвлечён',
        3: 'Поднял руку',
    };

    const CFG = {
        sampleIntervalMs: 1000,
        absenceThresholdSec: 2,
        yawThreshold: 0.18,
        handAboveShoulder: 0.05,
        flushIntervalMs: 5000,
        flushBatchSize: 20,
        maxBufferEvents: 2000,
        models: {
            face: 'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task',
            pose: 'https://storage.googleapis.com/mediapipe-models/pose_landmarker/pose_landmarker_lite/float16/1/pose_landmarker_lite.task',
            wasm: 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.35/wasm',
        },
        visionBundle: 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.35/vision_bundle.mjs',
    };

    class AttentionTracker {
        constructor(opts) {
            this.studentId = opts.studentId;
            this.endpoints = opts.endpoints;
            this.csrf      = opts.csrf || null;
            this.dom       = opts.dom;

            this.sessionId   = null;
            this.startedAt   = null;
            this.stream      = null;
            this.faceLm      = null;
            this.poseLm      = null;
            this.running     = false;
            this.tickTimer   = null;
            this.flushTimer  = null;

            this.lastFaceSeenAt  = null;
            this.lastStatus      = null;
            this.buffer          = [];
            this.counters = { engaged: 0, distracted: 0, absent: 0, hand_up: 0 };

            this._onOnline  = () => this._flush();
            this._onOffline = () => this._setConn('warn', 'нет сети — буферизую');
        }

        async start() {
            try {
                this._setConn('warn', 'инициализация…');
                this._log('запуск: запрашиваю камеру…');
                await this._initCamera();
                this._log('камера ок, загружаю модели CV (~5–10 МБ с CDN)…');
                await this._initModels();
                this._log('модели ок, создаю сессию…');
                await this._createSession();
                this._restoreBufferFromStorage();
                this._attachNetworkListeners();
                this.running = true;
                this.tickTimer  = setInterval(() => this._tick(),  CFG.sampleIntervalMs);
                this.flushTimer = setInterval(() => this._flush(), CFG.flushIntervalMs);
                this._setConn('ok', 'трекинг активен');
                this._log(`сессия #${this.sessionId} начата`);
            } catch (err) {
                console.error('[AttentionMonitor] start failed:', err);
                const msg = (err && err.message) || String(err);
                this._setConn('err', msg);
                this._log('ОШИБКА: ' + msg);
                await this.stop({ silent: true });
                throw err;
            }
        }

        async stop({ silent = false } = {}) {
            this.running = false;
            if (this.tickTimer)  { clearInterval(this.tickTimer);  this.tickTimer  = null; }
            if (this.flushTimer) { clearInterval(this.flushTimer); this.flushTimer = null; }
            if (this.stream)     { this.stream.getTracks().forEach(t => t.stop()); this.stream = null; }
            window.removeEventListener('online',  this._onOnline);
            window.removeEventListener('offline', this._onOffline);

            await this._flush(true);

            if (this.sessionId) {
                try {
                    await fetch(this.endpoints.finish.replace('{id}', this.sessionId), {
                        method: 'POST',
                        headers: this._headers(),
                        body: '{}',
                        keepalive: true,
                    });
                    if (!silent) this._log(`сессия #${this.sessionId} завершена`);
                } catch (e) { /* не критично */ }
            }
        }

        // --- инициализация ---

        async _initCamera() {
            if (!window.isSecureContext) {
                throw new Error('браузер не отдаёт камеру вне HTTPS / localhost (см. window.isSecureContext)');
            }
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                throw new Error('getUserMedia не поддерживается этим браузером');
            }
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({
                    video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
                    audio: false,
                });
            } catch (e) {
                throw new Error('нет доступа к камере: ' + (e.name || '') + ' ' + (e.message || ''));
            }
            this.dom.video.srcObject = this.stream;
            this.dom.video.setAttribute('playsinline', '');
            await this.dom.video.play();
        }

        async _initModels() {
            // Динамический импорт — при сбое CDN ошибка попадает в catch и видна пользователю.
            let mod;
            try {
                mod = await import(/* @vite-ignore */ CFG.visionBundle);
            } catch (e) {
                throw new Error('не удалось загрузить MediaPipe с CDN: ' + (e.message || e) + ' (проверьте интернет / прокси)');
            }
            const { FilesetResolver, FaceLandmarker, PoseLandmarker } = mod;
            const fileset = await FilesetResolver.forVisionTasks(CFG.models.wasm);
            this.faceLm = await FaceLandmarker.createFromOptions(fileset, {
                baseOptions: { modelAssetPath: CFG.models.face, delegate: 'GPU' },
                runningMode: 'VIDEO',
                numFaces: 1,
            });
            this.poseLm = await PoseLandmarker.createFromOptions(fileset, {
                baseOptions: { modelAssetPath: CFG.models.pose, delegate: 'GPU' },
                runningMode: 'VIDEO',
                numPoses: 1,
            });
        }

        async _createSession() {
            const resp = await fetch(this.endpoints.start, {
                method: 'POST',
                headers: this._headers(),
                body: JSON.stringify({
                    student_id: this.studentId,
                    meta: { ua: navigator.userAgent, w: screen.width, h: screen.height },
                }),
            });
            if (!resp.ok) throw new Error('сервер отказал в старте сессии (HTTP ' + resp.status + ')');
            const data = await resp.json();
            if (!data.ok) throw new Error('некорректный ответ сервера на /session/start');
            this.sessionId = data.session_id;
            this.startedAt = data.started_at;
            if (this.dom.reportLink) {
                this.dom.reportLink.href = data.report_url;
                this.dom.reportLink.style.display = 'inline-block';
            }
        }

        _attachNetworkListeners() {
            window.addEventListener('online',  this._onOnline);
            window.addEventListener('offline', this._onOffline);
        }

        // --- основной цикл ---

        _tick() {
            if (!this.running || this.dom.video.readyState < 2) return;
            const now = Math.floor(Date.now() / 1000);
            const tsMs = performance.now();
            const status = this._classify(tsMs);

            this.counters[this._statusKey(status)]++;
            this._renderBadge(status);
            this._renderStats(now);

            this.buffer.push({ ts: now, status });
            if (this.buffer.length >= CFG.flushBatchSize) this._flush();
            if (this.buffer.length > CFG.maxBufferEvents) {
                this.buffer.splice(0, this.buffer.length - CFG.maxBufferEvents);
            }
        }

        _classify(tsMs) {
            const faceRes = this.faceLm.detectForVideo(this.dom.video, tsMs);
            const facePresent = faceRes && faceRes.faceLandmarks && faceRes.faceLandmarks.length > 0;

            if (!facePresent) {
                const nowSec = Date.now() / 1000;
                if (this.lastFaceSeenAt === null) {
                    this.lastFaceSeenAt = nowSec - CFG.absenceThresholdSec - 1;
                }
                if (nowSec - this.lastFaceSeenAt > CFG.absenceThresholdSec) {
                    return STATUS.ABSENT;
                }
                return this.lastStatus != null ? this.lastStatus : STATUS.ABSENT;
            }
            this.lastFaceSeenAt = Date.now() / 1000;

            const lm = faceRes.faceLandmarks[0];
            const nose      = lm[1];
            const eyeRight  = lm[33];
            const eyeLeft   = lm[263];
            const eyesCenterX = (eyeLeft.x + eyeRight.x) / 2;
            const eyesWidth   = Math.abs(eyeLeft.x - eyeRight.x) || 0.0001;
            const yawNorm = (nose.x - eyesCenterX) / eyesWidth;

            let status = Math.abs(yawNorm) > CFG.yawThreshold
                ? STATUS.DISTRACTED
                : STATUS.ENGAGED;

            try {
                const poseRes = this.poseLm.detectForVideo(this.dom.video, tsMs);
                if (poseRes && poseRes.landmarks && poseRes.landmarks.length > 0) {
                    const p = poseRes.landmarks[0];
                    const leftRaised  = p[15] && p[11] && (p[11].y - p[15].y) > CFG.handAboveShoulder;
                    const rightRaised = p[16] && p[12] && (p[12].y - p[16].y) > CFG.handAboveShoulder;
                    if (leftRaised || rightRaised) status = STATUS.HAND_UP;
                }
            } catch (_) { /* pose упал — не критично */ }

            return status;
        }

        // --- сеть ---

        async _flush(final) {
            if (!this.sessionId || this.buffer.length === 0) return;
            const events = this.buffer.splice(0, this.buffer.length);
            this._persistPending(events);
            try {
                const resp = await fetch(this.endpoints.log.replace('{id}', this.sessionId), {
                    method: 'POST',
                    headers: this._headers(),
                    body: JSON.stringify({ events }),
                    keepalive: !!final,
                });
                if (!resp.ok) throw new Error('HTTP ' + resp.status);
                const data = await resp.json().catch(() => ({ ok: false }));
                if (!data.ok) throw new Error('server returned ok=false');
                this._clearPending();
                this._setConn('ok', 'трекинг активен');
            } catch (e) {
                this._setConn('warn', 'нет связи — буферизую (' + this._pendingCount() + ' событий)');
            }
        }

        _storageKey() { return 'am_buf_' + this.sessionId; }

        _persistPending(extraEvents) {
            if (!this.sessionId) return;
            try {
                const prev = JSON.parse(localStorage.getItem(this._storageKey()) || '[]');
                const merged = prev.concat(extraEvents);
                const seen = new Set(); const uniq = [];
                for (const e of merged) if (!seen.has(e.ts)) { seen.add(e.ts); uniq.push(e); }
                localStorage.setItem(this._storageKey(), JSON.stringify(uniq.slice(-CFG.maxBufferEvents)));
            } catch (_) {}
        }
        _clearPending()    { try { localStorage.removeItem(this._storageKey()); } catch (_) {} }
        _pendingCount()    { try { return JSON.parse(localStorage.getItem(this._storageKey()) || '[]').length; } catch (_) { return 0; } }
        _restoreBufferFromStorage() {
            try {
                const arr = JSON.parse(localStorage.getItem(this._storageKey()) || '[]');
                if (arr.length) {
                    this.buffer = arr.concat(this.buffer);
                    this._log('восстановлено ' + arr.length + ' событий из localStorage');
                }
            } catch (_) {}
        }

        // --- UI ---

        _renderBadge(status) {
            this.dom.badge.dataset.status = String(status);
            this.dom.badge.textContent = STATUS_LABEL[status];
            this.lastStatus = status;
        }
        _renderStats(nowSec) {
            const elapsed = this.startedAt ? (nowSec - this.startedAt) : 0;
            this.dom.stats.innerHTML =
                '<div class="k">Время</div><div class="v">' + this._fmt(elapsed) + '</div>' +
                '<div class="k">Вовлечён</div><div class="v">' + this.counters.engaged + ' c</div>' +
                '<div class="k">Отвлечён</div><div class="v">' + this.counters.distracted + ' c</div>' +
                '<div class="k">Отсутствует</div><div class="v">' + this.counters.absent + ' c</div>' +
                '<div class="k">Поднял руку</div><div class="v">' + this.counters.hand_up + ' c</div>';
        }
        _fmt(sec)        { const m = Math.floor(sec / 60), s = sec % 60; return m + ':' + String(s).padStart(2,'0'); }
        _setConn(l, t)   { this.dom.conn.className = 'am-conn ' + (l === 'ok' ? 'ok' : l === 'warn' ? 'warn' : 'err'); this.dom.conn.textContent = t; }
        _log(msg)        { if (!this.dom.log) return; this.dom.log.textContent = '[' + new Date().toLocaleTimeString() + '] ' + msg + '\n' + this.dom.log.textContent; }
        _statusKey(s)    { return { 0: 'absent', 1: 'engaged', 2: 'distracted', 3: 'hand_up' }[s]; }
        _headers()       { const h = { 'Content-Type': 'application/json', 'Accept': 'application/json' }; if (this.csrf) h['X-CSRF-Token'] = this.csrf; return h; }
    }

    // Регистрация глобала — синхронно, без зависимостей.
    window.AttentionMonitor = {
        version: '1.1.0',
        init(opts) {
            const tracker = new AttentionTracker(opts);
            const startBtn = opts.dom.startBtn;
            const stopBtn  = opts.dom.stopBtn;
            startBtn.addEventListener('click', async () => {
                startBtn.disabled = true;
                try {
                    await tracker.start();
                    stopBtn.disabled = false;
                } catch (e) {
                    startBtn.disabled = false; // позволить повторную попытку
                }
            });
            stopBtn.addEventListener('click', async () => {
                stopBtn.disabled  = true;
                await tracker.stop();
                startBtn.disabled = false;
            });
            window.addEventListener('beforeunload', () => {
                if (tracker.running && tracker.sessionId && navigator.sendBeacon) {
                    navigator.sendBeacon(
                        opts.endpoints.finish.replace('{id}', tracker.sessionId),
                        new Blob(['{}'], { type: 'application/json' }),
                    );
                }
            });
            return tracker;
        },
    };
})();
