<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor;

use Yii;
use yii\base\BootstrapInterface;
use yii\base\Module as BaseModule;
use yii\web\Application as WebApplication;
use yii\web\GroupUrlRule;

/**
 * Attention Monitor module.
 *
 * Регистрация в config/web.php:
 *
 *  'bootstrap' => ['log', 'attention-monitor'],
 *  'modules' => [
 *      'attention-monitor' => [
 *          'class' => \app\modules\attentionMonitor\Module::class,
 *          // 'studentIdResolver' => fn() => Yii::$app->user->id, // опционально
 *      ],
 *  ],
 *
 * Модуль обязан быть в массиве 'bootstrap' — иначе URL-правила не успеют
 * зарегистрироваться до парсинга входящего запроса и API будет отдавать 404.
 */
class Module extends BaseModule implements BootstrapInterface
{
    /** @var string */
    public $controllerNamespace = 'app\\modules\\attentionMonitor\\controllers';

    /** @var string layout относительно views/layouts. null = layout приложения. */
    public $layout = null;

    /** @var int порог в секундах, после которого "нет лица" = absent (state 0) */
    public int $absenceThresholdSec = 2;

    /** @var int хранение логов: максимум одна запись в секунду на сессию */
    public int $sampleIntervalMs = 1000;

    /** @var int максимум событий в одной пачке от клиента */
    public int $maxBatchSize = 500;

    /** @var callable|null Резолвер student_id из текущего пользователя/сессии */
    public $studentIdResolver = null;

    /**
     * Регистрация URL-правил на старте приложения (до парсинга запроса).
     */
    public function bootstrap($app): void
    {
        if (!$app instanceof WebApplication) {
            return; // в console-приложении URL-карта не нужна
        }
        $app->getUrlManager()->addRules([
            new GroupUrlRule([
                'prefix' => 'attention-monitor',
                'routePrefix' => 'attention-monitor',
                'rules' => [
                    ''                                 => 'default/index',
                    'session/<id:\d+>'                 => 'report/view',
                    'POST api/session/start'           => 'api/session-start',
                    'POST api/session/<id:\d+>/log'    => 'api/log',
                    'POST api/session/<id:\d+>/finish' => 'api/session-finish',
                    'GET  api/session/<id:\d+>/report' => 'api/report',
                ],
            ]),
        ], false);
    }

    /**
     * Возвращает идентификатор ученика (строка/число), резолвится из
     * пользовательской функции или берётся из POST/GET (для прототипа).
     */
    public function resolveStudentId($fallback = null)
    {
        if (is_callable($this->studentIdResolver)) {
            return call_user_func($this->studentIdResolver) ?: $fallback;
        }
        if (!Yii::$app->user->isGuest) {
            return Yii::$app->user->id;
        }
        return $fallback;
    }
}
