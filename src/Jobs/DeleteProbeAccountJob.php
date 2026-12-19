<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Heat\Measure\TestUser;

use function CraftCms\Cms\t;

/**
 * Deletes one throwaway account, queued to run just after the account expires.
 *
 * Dispatched with a delay the moment the account is created, so the account goes away even if the
 * plan it was written into is never ingested and no pass ever runs again. Deleting by name rather
 * than ID keeps the job harmless if anything about it is wrong: {@see TestUser::destroyByUsername()}
 * touches nothing without the probe prefix, and an account that is already gone — ingested, or
 * cleared by a pass, a sweep or garbage collection — is simply not found.
 */
class DeleteProbeAccountJob extends Job
{
    /** Deleting a user is quick; anything slower is stuck. */
    public int $timeout = 120;

    /** A failed delete is retried by the sweeps, which do not depend on the queue at all. */
    public int $tries = 1;

    public function __construct(
        public string $username,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        TestUser::destroyByUsername($this->username);
    }

    protected function defaultDescription(): string
    {
        return t('Removing an expired Heat probe account', category: 'heat');
    }
}
