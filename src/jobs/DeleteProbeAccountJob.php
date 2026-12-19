<?php

namespace justinholtweb\heat\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\heat\measure\TestUser;

/**
 * Deletes one throwaway account, queued to run just after the account expires.
 *
 * Pushed with a delay the moment the account is created, so the account goes away even if the plan
 * it was written into is never ingested and no pass ever runs again. Deleting by name rather than ID
 * keeps the job harmless if anything about it is wrong: {@see TestUser::destroyByUsername()} touches
 * nothing without the probe prefix, and an account that is already gone — ingested, or cleared by a
 * pass or by garbage collection — is simply not found.
 */
class DeleteProbeAccountJob extends BaseJob
{
    /** The throwaway account's username. */
    public string $username = '';

    public function execute($queue): void
    {
        TestUser::destroyByUsername($this->username);
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('heat', 'Removing an expired Heat probe account');
    }
}
