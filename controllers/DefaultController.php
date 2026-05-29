<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\controllers;

use Yii;
use yii\web\Controller;

class DefaultController extends Controller
{
    public function actionIndex()
    {
        $studentId = Yii::$app->request->get('student_id')
            ?: $this->module->resolveStudentId('demo-student');

        return $this->render('index', [
            'studentId' => (string)$studentId,
        ]);
    }
}
