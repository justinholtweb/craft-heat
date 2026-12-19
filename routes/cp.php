<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Heat\Http\Controllers\OverviewController;
use JustinHoltWeb\Heat\Http\Controllers\RunsController;
use JustinHoltWeb\Heat\Plugin;

use function CraftCms\Cms\cp_url;

// The CP group already applies `auth`, `can:accessCp` and the cpTrigger prefix. Craft only hides the
// nav item from users without access; these routes check Heat's permissions themselves. The paths
// are Heat 5's, so bookmarks survive the upgrade.

Route::middleware('can:'.Plugin::PERMISSION_VIEW)->group(function () {
    Route::get('heat', [OverviewController::class, 'index'])->name('heat');
    Route::get('heat/measure/status', [OverviewController::class, 'status'])->name('heat.measure.status');
    Route::get('heat/runs', [RunsController::class, 'index'])->name('heat.runs');
    Route::get('heat/runs/{runId}', [RunsController::class, 'show'])->whereNumber('runId')->name('heat.runs.show');

    Route::middleware('can:'.Plugin::PERMISSION_RUN)->group(function () {
        Route::post('heat/measure', [OverviewController::class, 'measure'])->name('heat.measure');
        Route::post('heat/forget', [OverviewController::class, 'forget'])->name('heat.forget');
        Route::post('heat/save', [OverviewController::class, 'save'])->name('heat.save');
        Route::post('heat/runs/{runId}/delete', [RunsController::class, 'destroy'])->whereNumber('runId')->name('heat.runs.delete');
    });
});

// Heat 5's settings screen lived here; Craft 6 draws plugin settings itself.
Route::middleware(RequireAdmin::class)
    ->get('heat/settings', fn () => redirect(cp_url('settings/plugins/heat')))
    ->name('heat.settings');
