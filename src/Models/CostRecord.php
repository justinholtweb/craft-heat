<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Models;

use Carbon\Carbon;
use CraftCms\Cms\Shared\BaseModel;
use Illuminate\Support\Str;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Database\Tables;
use Override;

/**
 * The latest measured cost of one scenario: Heat 5's `CostRecord`, over the same table.
 *
 * `payload` holds the {@see ScenarioCost} as JSON — the same JSON Heat 5
 * wrote, plus a `client` key naming what took the measurement (`heat-load 1.0.0` or `php`), which
 * Heat 5's reader ignores and Heat 6's shows. No new column, so the table is unchanged.
 *
 * @property int $id
 * @property string $scenario
 * @property string $environment
 * @property string|null $payload
 * @property string|null $spread
 * @property string $uid
 * @property Carbon $dateCreated
 * @property Carbon $dateUpdated
 */
class CostRecord extends BaseModel
{
    #[Override]
    protected $table = Tables::COSTS;

    #[Override]
    protected static function booted(): void
    {
        static::creating(function (CostRecord $cost): void {
            if (in_array($cost->getAttribute('uid'), [null, '', '0'], true)) {
                $cost->uid = Str::uuid()->toString();
            }
        });
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
        ];
    }
}
