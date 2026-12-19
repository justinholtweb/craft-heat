<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Models;

use Carbon\Carbon;
use CraftCms\Cms\Shared\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use JustinHoltWeb\Heat\Database\Tables;
use JustinHoltWeb\Heat\Services\Runs;
use Override;

/**
 * A stored run: Heat 5's `RunRecord`, as an Eloquent model over the same table.
 *
 * The headline numbers are real columns so the runs list is one query; everything else — the
 * machine, the workload, the projection — is the JSON `payload`, decoded by {@see Runs}.
 * Craft's `BaseModel` names the timestamps `dateCreated`/`dateUpdated` and stores UTC, which is the
 * Heat 5 schema.
 *
 * @property int $id
 * @property string $label
 * @property string $mix
 * @property string $environment
 * @property bool $measured
 * @property float|null $maxThroughput
 * @property int|null $comfortableUsers
 * @property int|null $breakingUsers
 * @property string $bottleneck
 * @property string|null $payload
 * @property string $uid
 * @property Carbon $dateCreated
 * @property Carbon $dateUpdated
 */
class RunRecord extends BaseModel
{
    #[Override]
    protected $table = Tables::RUNS;

    #[Override]
    protected static function booted(): void
    {
        static::creating(function (RunRecord $run): void {
            if (in_array($run->getAttribute('uid'), [null, '', '0'], true)) {
                $run->uid = Str::uuid()->toString();
            }
        });
    }

    /**
     * @param  Builder<RunRecord>  $query
     * @return Builder<RunRecord>
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('dateCreated')->orderByDesc('id');
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'measured' => 'boolean',
            'maxThroughput' => 'float',
            'comfortableUsers' => 'integer',
            'breakingUsers' => 'integer',
        ];
    }
}
