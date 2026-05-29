<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\controllers;

use Yii;
use app\modules\attentionMonitor\models\AttentionLog;
use app\modules\attentionMonitor\models\AttentionSession;
use app\modules\attentionMonitor\models\forms\LogBatchForm;
use app\modules\attentionMonitor\services\MetricsCalculator;
use yii\filters\ContentNegotiator;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class ApiController extends Controller
{
    public $enableCsrfValidation = false; // POST с JSON-телом, без cookies

    public function behaviors(): array
    {
        return [
            'contentNegotiator' => [
                'class' => ContentNegotiator::class,
                'formats' => [
                    'application/json' => Response::FORMAT_JSON,
                    'text/json'        => Response::FORMAT_JSON,
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'session-start'  => ['POST'],
                    'log'            => ['POST'],
                    'session-finish' => ['POST'],
                    'report'         => ['GET'],
                ],
            ],
        ];
    }

    /**
     * POST /attention-monitor/api/session/start
     * body: { "student_id": "...", "meta": {...} }
     */
    public function actionSessionStart(): array
    {
        $body = Yii::$app->request->getBodyParams();
        $studentId = isset($body['student_id'])
            ? (string)$body['student_id']
            : (string)$this->module->resolveStudentId('demo-student');
        $studentId = mb_substr(trim($studentId) ?: 'demo-student', 0, 64);

        $session = new AttentionSession([
            'student_id' => $studentId,
            'started_at' => time(),
            'status'     => AttentionSession::STATUS_ACTIVE,
            'meta'       => isset($body['meta']) ? json_encode($body['meta'], JSON_UNESCAPED_UNICODE) : null,
        ]);
        if (!$session->save()) {
            Yii::$app->response->statusCode = 422;
            return ['ok' => false, 'errors' => $session->getErrors()];
        }
        return [
            'ok'         => true,
            'session_id' => (int)$session->id,
            'started_at' => (int)$session->started_at,
            'report_url' => Yii::$app->urlManager->createUrl([
                '/attention-monitor/report/view', 'id' => $session->id,
            ]),
        ];
    }

    /**
     * POST /attention-monitor/api/session/<id>/log
     * body: { "events": [{ "ts": 1717000000, "status": 1 }, ...] }
     */
    public function actionLog(int $id): array
    {
        $session = $this->findActiveSession($id);

        $form = new LogBatchForm([
            'events' => (array)Yii::$app->request->getBodyParam('events', []),
            'maxBatchSize' => $this->module->maxBatchSize,
        ]);

        if (!$form->validate()) {
            Yii::$app->response->statusCode = 422;
            return ['ok' => false, 'errors' => $form->getErrors()];
        }

        $rows = [];
        foreach ($form->getCleanEvents() as $ev) {
            $rows[] = [$session->id, $ev['status'], $ev['ts']];
        }

        // Bulk insert с IGNORE-семантикой через try/catch — уникальный индекс
        // (session_id, created_at) защищает от дублей при ретраях.
        $inserted = 0;
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            // Разбиваем на куски по 100 — безопасно для MySQL/PG max_allowed_packet.
            foreach (array_chunk($rows, 100) as $chunk) {
                try {
                    $inserted += $db->createCommand()
                        ->batchInsert(
                            AttentionLog::tableName(),
                            ['session_id', 'status', 'created_at'],
                            $chunk
                        )
                        ->execute();
                } catch (\yii\db\IntegrityException $e) {
                    // Падение на дубле — переходим к построчной вставке этого чанка.
                    foreach ($chunk as [$sid, $st, $ts]) {
                        try {
                            $db->createCommand()->insert(AttentionLog::tableName(), [
                                'session_id' => $sid, 'status' => $st, 'created_at' => $ts,
                            ])->execute();
                            $inserted++;
                        } catch (\yii\db\IntegrityException $dupe) {
                            // Дубль — игнорируем молча.
                        }
                    }
                }
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            Yii::error('attention-monitor log insert failed: ' . $e->getMessage(), __METHOD__);
            Yii::$app->response->statusCode = 500;
            return ['ok' => false, 'error' => 'storage failure'];
        }

        return ['ok' => true, 'inserted' => $inserted, 'received' => count($form->getCleanEvents())];
    }

    /**
     * POST /attention-monitor/api/session/<id>/finish
     */
    public function actionSessionFinish(int $id): array
    {
        $session = $this->findActiveSession($id, /*allowFinished*/ true);
        if ($session->isActive()) {
            $session->finish();
        }
        return [
            'ok'         => true,
            'session_id' => (int)$session->id,
            'ended_at'   => (int)$session->ended_at,
        ];
    }

    /**
     * GET /attention-monitor/api/session/<id>/report
     */
    public function actionReport(int $id): array
    {
        $metrics = (new MetricsCalculator())->calculate($id);
        return ['ok' => true, 'data' => $metrics];
    }

    /**
     * @throws NotFoundHttpException
     * @throws BadRequestHttpException
     */
    private function findActiveSession(int $id, bool $allowFinished = false): AttentionSession
    {
        $session = AttentionSession::findOne($id);
        if ($session === null) {
            throw new NotFoundHttpException("Session #{$id} not found");
        }
        if (!$allowFinished && !$session->isActive()) {
            throw new BadRequestHttpException("Session #{$id} is not active");
        }
        return $session;
    }
}
