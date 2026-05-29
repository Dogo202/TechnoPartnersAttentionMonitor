<?php
declare(strict_types=1);

namespace app\modules\attentionMonitor\assets;

use yii\web\AssetBundle;

class AttentionMonitorAsset extends AssetBundle
{
    public $sourcePath = '@app/modules/attentionMonitor/assets';

    public $css = [
        'css/styles.css',
    ];

    // tracker.js — ES-модуль (MediaPipe Tasks Vision подгружается ESM-импортом),
    // поэтому подключаем его в view через registerJsFile с {type: 'module'}.
    public $js = [];

    public $depends = [
        \yii\web\YiiAsset::class,
    ];
}
