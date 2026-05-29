<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\controllers;

use app\modules\attentionMonitor\services\MetricsCalculator;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class ReportController extends Controller
{
    /**
     * GET /attention-monitor/session/<id>
     * @throws NotFoundHttpException
     */
    public function actionView(int $id)
    {
        // MetricsCalculator сам кинет NotFoundHttpException, если сессии нет.
        $metrics = (new MetricsCalculator())->calculate($id);

        return $this->render('view', [
            'metrics' => $metrics,
            'sessionId' => $id,
        ]);
    }
}
