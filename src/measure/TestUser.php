<?php

namespace justinholtweb\heat\measure;

use Craft;
use craft\elements\User;
use craft\events\AuthenticateUserEvent;
use craft\helpers\StringHelper;
use DateTimeInterface;
use justinholtweb\heat\jobs\DeleteProbeAccountJob;
use Throwable;
use yii\queue\Queue;
use yii\queue\sync\Queue as SyncQueue;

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
 *
 * Its expiry is written into its own username — `heat-probe-<unix time>-<random>` — because that is
 * the one place nothing can lose. A plan exported for another machine carries the account's
 * password, and a plan that is never ingested has no `finally` to clean up after it; the plan
 * registry lives in the cache, which can be flushed or evicted at any moment. With the expiry in the
 * name, three independent things enforce it without needing to remember anything: sign-in is
 * refused after it ({@see guardSignIn()}), a delayed queue job deletes the account shortly after it,
 * and garbage collection deletes anything the queue missed ({@see sweep()}).
 */
final class TestUser
{
    /** Prefix every throwaway account shares, so an orphan is recognisable at a glance. */
    public const PREFIX = 'heat-probe-';

    /**
     * How long after its expiry the delete job runs. A little slack, so a pass finishing on its last
     * second is never racing its own cleanup.
     */
    public const DELETE_DELAY_SECONDS = 60;

    /**
     * How old a `heat-probe-<random>` account from before expiries were embedded must be before the
     * sweep deletes it. Two hours is longer than any plan (an hour at most) or pass could have
     * needed it, and short enough that a leftover credential does not linger.
     */
    public const LEGACY_MAX_AGE_SECONDS = 7200;

    /** Length of the random part, unchanged from the names that carried no expiry. */
    private const RANDOM_LENGTH = 12;

    /**
     * `heat-probe-<expiry>-<random>`, optionally followed by the account's `.invalid` address: on a
     * site with `useEmailAsUsername`, Craft replaces the username with the email when it saves.
     */
    private const PATTERN = '/^heat-probe-([1-9][0-9]{0,11})-[a-z0-9]{12}(?:@heat\.invalid)?$/';

    public function __construct(
        public readonly User $user,
        public readonly string $username,
        public readonly string $password,
    ) {
    }

    /**
     * Creates and activates a throwaway account that stops working at `$expiresAt`.
     *
     * The caller passes the expiry its tokens and plan share, so all three lapse together. Deletion
     * is queued for shortly afterwards before this returns.
     *
     * @param int $expiresAt Unix time after which the account can no longer sign in.
     * @throws Throwable if the account cannot be created — usually a site with a user field that is
     *         required, which is worth surfacing rather than working around.
     */
    public static function create(int $expiresAt): self
    {
        $username = self::usernameFor($expiresAt, StringHelper::randomString(self::RANDOM_LENGTH));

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

        // What Craft actually stored — the email, on a site that uses emails as usernames — so the
        // delete job and the ingest step look the account up by a name that exists.
        $username = (string)$user->username;

        Craft::$app->getUsers()->activateUser($user);

        self::scheduleDeletion($username, $expiresAt);

        return new self($user, $username, $password);
    }

    /**
     * The username for an account expiring at `$expiresAt`.
     */
    public static function usernameFor(int $expiresAt, string $random): string
    {
        return self::PREFIX . $expiresAt . '-' . $random;
    }

    /**
     * The expiry written into a probe account's username, or null for any other name — including
     * the `heat-probe-<random>` accounts made before expiries were embedded, which every caller
     * treats as already expired.
     */
    public static function expiresAt(string $username): ?int
    {
        if (preg_match(self::PATTERN, $username, $match) !== 1) {
            return null;
        }

        return (int)$match[1];
    }

    /**
     * Whether a probe account may no longer be used: its embedded expiry has passed, or it has none.
     *
     * Only meaningful for names carrying the probe prefix; every caller checks that first, so an
     * ordinary user is never judged by it.
     */
    public static function isExpired(string $username, ?int $now = null): bool
    {
        $expiresAt = self::expiresAt($username);

        return $expiresAt === null || $expiresAt <= ($now ?? time());
    }

    /**
     * Whether the sweep may delete this account: a probe account whose embedded expiry has passed,
     * or a legacy one old enough that nothing can still be using it.
     *
     * Never an unexpired account. A pass may be running with it right now, and the expiry is the
     * promise the pass was given.
     */
    public static function isDisposable(string $username, ?DateTimeInterface $dateCreated, ?int $now = null): bool
    {
        if (!str_starts_with($username, self::PREFIX)) {
            return false;
        }

        $now ??= time();
        $expiresAt = self::expiresAt($username);

        if ($expiresAt !== null) {
            return $expiresAt <= $now;
        }

        return $dateCreated !== null && $dateCreated->getTimestamp() <= $now - self::LEGACY_MAX_AGE_SECONDS;
    }

    /**
     * Refuses sign-in to a probe account once its expiry has passed.
     *
     * Registered on `User::EVENT_BEFORE_AUTHENTICATE`. Setting `authError` makes `authenticate()`
     * return false before it looks at the password, and with the same error a wrong password gets,
     * so the response says nothing about why. This is what makes the expiry hold even if the queue
     * is not running and garbage collection has not come round yet. Any user without the probe
     * prefix is left exactly as it was.
     */
    public static function guardSignIn(AuthenticateUserEvent $event): void
    {
        $user = $event->sender;

        if (!$user instanceof User) {
            return;
        }

        $username = (string)$user->username;

        if (str_starts_with($username, self::PREFIX) && self::isExpired($username)) {
            $user->authError = User::AUTH_INVALID_CREDENTIALS;
        }
    }

    /**
     * Queues the account's deletion for just after it expires.
     *
     * A queue that refuses the job must not fail the pass — the account still expires, sign-in is
     * still refused after that, and garbage collection still deletes it — so the failure is logged
     * and nothing more.
     *
     * Not on Yii's sync queue, which ignores delays and would delete the account at the end of the
     * request that created it — before a plan's client had a chance to use it. There garbage
     * collection does the work instead.
     *
     * @param Queue|null $queue Craft's queue unless told otherwise.
     */
    public static function scheduleDeletion(string $username, int $expiresAt, ?Queue $queue = null): void
    {
        try {
            $queue ??= Craft::$app->getQueue();

            if ($queue instanceof SyncQueue) {
                Craft::info(sprintf(
                    'Not queuing the deletion of the throwaway account %s: the sync queue cannot delay a job. Garbage collection removes it once it expires.',
                    $username,
                ), 'heat');

                return;
            }

            $queue
                ->delay(max(0, $expiresAt - time()) + self::DELETE_DELAY_SECONDS)
                ->push(new DeleteProbeAccountJob(['username' => $username]));
        } catch (Throwable $e) {
            Craft::warning(sprintf(
                'Could not queue the deletion of the throwaway account %s; garbage collection will remove it once it expires. %s',
                $username,
                $e->getMessage(),
            ), 'heat');
        }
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
     * Deletes every probe account that has expired, and every legacy one that is old enough.
     *
     * Run from garbage collection and at the start of every pass. Judged by the expiry in each
     * account's own name rather than by the plan registry, which lives in the cache and cannot be
     * trusted to say what is still in use — so an unexpired account survives whether or not its plan
     * is still remembered, and an expired one goes whether or not it was.
     */
    public static function sweep(?int $now = null): int
    {
        $accounts = User::find()
            ->username(self::PREFIX . '*')
            ->status(null)
            ->all();

        $removed = 0;

        foreach (self::disposable($accounts, $now ?? time()) as $account) {
            try {
                if (Craft::$app->getElements()->deleteElement($account, true)) {
                    $removed++;
                }
            } catch (Throwable) {
                // Nothing useful to do; the next sweep tries again.
            }
        }

        return $removed;
    }

    /**
     * The accounts among `$accounts` that the sweep may delete.
     *
     * @param iterable<User> $accounts
     * @return list<User>
     */
    public static function disposable(iterable $accounts, int $now): array
    {
        $disposable = [];

        foreach ($accounts as $account) {
            if (self::isDisposable((string)$account->username, $account->dateCreated, $now)) {
                $disposable[] = $account;
            }
        }

        return $disposable;
    }

    /**
     * Removes a throwaway account by name: once a remote plan's results are back, or when its
     * delete job comes due.
     *
     * Only ever touches an account carrying the probe prefix, whatever it is handed: the name comes
     * out of a cache entry or a queued job, and neither is somewhere a delete should trust blindly.
     * An account that is already gone is not an error.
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
