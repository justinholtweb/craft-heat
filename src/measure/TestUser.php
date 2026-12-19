<?php

namespace justinholtweb\heat\measure;

use Craft;
use craft\elements\User;
use craft\helpers\StringHelper;
use Throwable;

/**
 * A throwaway account, so the logged-in path can be measured without borrowing anybody's.
 *
 * The logged-in scenario is the one that matters most and the one that is hardest to measure
 * honestly. It cannot be faked by adding a cookie, because what makes it expensive is real: no
 * shared full-page cache is usable, permissions get evaluated, and element queries carry the user's
 * status. So Heat creates an account, signs in through the ordinary login action like any visitor
 * would, measures, and deletes the account.
 *
 * Deliberately no privileged shortcut. It would be a few lines to add an endpoint that logs a client
 * in as a given user given a valid probe token, and it would be a session-forging endpoint sitting in
 * a plugin — the kind of convenience that turns into an advisory. Going through the front door costs
 * two extra requests and nothing else.
 *
 * The account is a plain user in no groups with no permissions and no control-panel access, its
 * address is at `.invalid` (reserved by RFC 2606, so it can never reach a real inbox), and it is
 * removed in a `finally` rather than at the end of the happy path.
 */
final class TestUser
{
    /** Prefix every throwaway account shares, so an orphan is recognisable at a glance. */
    public const PREFIX = 'heat-probe-';

    public function __construct(
        public readonly User $user,
        public readonly string $username,
        public readonly string $password,
    ) {
    }

    /**
     * Creates and activates a throwaway account.
     *
     * @throws Throwable if the account cannot be created — usually a site with a user field that is
     *         required, which is worth surfacing rather than working around.
     */
    public static function create(): self
    {
        $suffix = StringHelper::randomString(12);
        $username = self::PREFIX . $suffix;

        // Long and random rather than memorable: the account exists for the length of one run, and
        // nothing should be tempted to reuse the value.
        $password = StringHelper::randomString(32) . 'aA1!';

        $user = new User();
        $user->username = $username;
        $user->email = $username . '@heat.invalid';
        $user->firstName = 'Heat';
        $user->lastName = 'Probe';
        $user->newPassword = $password;
        $user->admin = false;
        $user->pending = false;

        if (!Craft::$app->getElements()->saveElement($user)) {
            throw new \RuntimeException(sprintf(
                'Could not create the throwaway account: %s',
                implode('; ', array_merge(...array_values($user->getErrors()))),
            ));
        }

        Craft::$app->getUsers()->activateUser($user);

        return new self($user, $username, $password);
    }

    /**
     * Removes the account, hard.
     *
     * Soft-deleting would leave it in the users index for the garbage collector to clear weeks
     * later, which is a confusing thing to find and a worse thing to find several of.
     */
    public function destroy(): void
    {
        try {
            Craft::$app->getElements()->deleteElement($this->user, true);
        } catch (Throwable $e) {
            Craft::warning('Could not remove the throwaway account ' . $this->username . ': ' . $e->getMessage(), 'heat');
        }
    }

    /**
     * Deletes any accounts left behind by a run that died before its cleanup.
     *
     * Called at the start of every run rather than only on failure: the process can be killed
     * between creating the account and reaching the `finally`, and an accumulating pile of probe
     * users is exactly the kind of mess that makes people distrust a tool.
     *
     * @param list<string> $except Usernames to leave alone: accounts belonging to a plan that is
     *        still out being run on another machine, which are not orphans yet.
     */
    public static function purgeOrphans(array $except = []): int
    {
        $orphans = User::find()
            ->username(self::PREFIX . '*')
            ->status(null)
            ->all();

        $removed = 0;

        foreach ($orphans as $orphan) {
            if (in_array($orphan->username, $except, true)) {
                continue;
            }

            try {
                Craft::$app->getElements()->deleteElement($orphan, true);
                $removed++;
            } catch (Throwable) {
                // Nothing useful to do; the next run tries again.
            }
        }

        return $removed;
    }

    /**
     * Removes the throwaway account a remote plan was issued with, once its results are back.
     *
     * Only ever touches an account carrying the probe prefix, whatever it is handed: the name comes
     * out of a cache entry, and a cache is not somewhere a delete should trust blindly.
     */
    public static function destroyByUsername(string $username): bool
    {
        if (!str_starts_with($username, self::PREFIX)) {
            return false;
        }

        $user = User::find()->username($username)->status(null)->one();

        if (!$user instanceof User) {
            return false;
        }

        try {
            return Craft::$app->getElements()->deleteElement($user, true);
        } catch (Throwable $e) {
            Craft::warning('Could not remove the throwaway account ' . $username . ': ' . $e->getMessage(), 'heat');

            return false;
        }
    }
}
