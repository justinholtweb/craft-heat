<?php

namespace justinholtweb\heat\web\assets\heat;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * Heat's control-panel styles.
 *
 * Editing anything under `dist` needs `craft clear-caches/cp-resources` afterwards, or Craft keeps
 * serving the copy it published the first time and the change appears to do nothing.
 */
class HeatAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [CpAsset::class];

    public $css = ['heat.css'];
}
