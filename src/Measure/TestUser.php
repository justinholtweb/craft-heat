<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use CraftCms\Cms\Auth\Events\LoginUserRetrieved;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JustinHoltWeb\Heat\Jobs\DeleteProbeAccountJob;
use JustinHoltWeb\Heat\Plugin;
use RuntimeException;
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
 * two extra requests and nothing else. Craft 6's front door is Laravel's: the client picks up the
 * `XSRF-TOKEN` cookie and sends it back as `X-XSRF-TOKEN`, which is what any JavaScript front end
 * does.
 *
 * The account is a plain user in no groups with no permissions and no control-panel access, its
 * address is at `.invalid` (reserved by RFC 2606, so it can never reach a real inbox), and it is
 * removed in a `finally` — or, for a plan run from another machine, when its results are ingested.
 *
 * Its expiry is written into its own username — `heat-probe-<unix time>-<random>` — because that is
 * the one place nothing can lose. A plan exported for another machine carries the account's
 * password, and a plan that is never ingested has no `finally` to clean up after it; the plan
 * registry lives in the cache, which can be flushed or evicted at any moment. With the expiry in the
 * name, the account is held to it without anything having to remember it: sign-in is refused after
 * it ({@see guardSignIn()}), a delayed queued job deletes the account shortly after it, and garbage
 * collection and the hourly scheduled sweep delete anything the queue missed ({@see sweep()}).
 */
final class TestUser
{
    /** Prefix every throwaway account shares, so an orphan is recognisable at a glance. */
    public const string PREFIX = 'heat-probe-';

    /**
     * How long after its expiry the delete job runs. A little slack, so a pass finishing on its last
     * second is never racing its own cleanup.
     */
    public const int DELETE_DELAY_SECONDS = 60;

    /**
     * How old a `heat-probe-<random>` account from before expiries were embedded must be before the
     * sweep deletes it. Two hours is longer than any plan (an hour at most) or pass could have needed
     * it, and short enough that a leftover credential does not linger.
     */
    public const int LEGACY_MAX_AGE_SECONDS = 7200;

    /** Length of the random part, unchanged from the names that carried no expiry. */
    private const int RANDOM_LENGTH = 12;

    /**
     * `heat-probe-<expiry>-<random>`, optionally followed by the account's `.invalid` address: on a
     * site with `useEmailAsUsername`, Craft replaces the username with the email when it saves.
     */
    private const string PATTERN = '/^heat-probe-([1-9][0-9]{0,11})-[a-z0-9]{12}(?:@heat\.invalid)?$/';

    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $password,
    ) {}

    /**
     * Creates and activates a throwaway account that stops working at `$expiresAt`.
     *
     * The caller passes the expiry its tokens and plan share, so all three lapse together. Deletion
     * is queued for shortly afterwards before this returns.
     *
     * @param  int  $expiresAt  Unix time after which the account can no longer sign in.
     *
     * @throws Throwable if the account cannot be created — usually a site with a user field that is
     *                   required, which is worth surfacing rather than working around.
     */
    public static function create(int $expiresAt): self
    {
        $username = self::usernameFor($expiresAt, Str::lower(Str::random(self::RANDOM_LENGTH)));

        // Long and random rather than memorable: the account exists for the length of one run, and
        // nothing should be tempted to reuse the value.
        $password = Str::random(32).'aA1!';

        $user = new User([
            'username' => $username,
            'email' => $username.'@heat.invalid',
            'firstName' => 'Heat',
            'lastName' => 'Probe',
            'newPassword' => $password,
            'admin' => false,
            'pending' => false,
            'active' => true,
        ]);

        if (! Elements::saveElement($user)) {
            throw new RuntimeException(sprintf(
                'Could not create the throwaway account: %s',
                implode('; ', $user->errors()->all()),
            ));
        }

        // What Craft actually stored — the email, on a site that uses emails as usernames — so the
        // delete job and the ingest step look the account up by a name that exists.
        $username = (string) $user->username;

        if (! $user->active) {
            Users::activateUser($user);
        }

        self::scheduleDeletion($username, $expiresAt);

        return new self((int) $user->id, $username, $password);
    }

    /** The username for an account expiring at `$expiresAt`. */
    public static function usernameFor(int $expiresAt, string $random): string
    {
        return self::PREFIX.$expiresAt.'-'.$random;
    }

    /**
     * The expiry written into a probe account's username, or null for any other name — including the
     * `heat-probe-<random>` accounts made before expiries were embedded, which every caller treats as
     * already expired.
     */
    public static function expiresAt(string $username): ?int
    {
        if (preg_match(self::PATTERN, $username, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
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

        return $expiresAt === null || $expiresAt <= ($now ?? now()->getTimestamp());
    }

    /**
     * Whether the sweep may delete this account: a probe account whose embedded expiry has passed, or
     * a legacy one old enough that nothing can still be using it.
     *
     * Never an unexpired account. A pass may be running with it right now, and the expiry is the
     * promise the pass was given.
     */
    public static function isDisposable(string $username, ?DateTimeInterface $dateCreated, ?int $now = null): bool
    {
        if (! str_starts_with($username, self::PREFIX)) {
            return false;
        }

        $now ??= now()->getTimestamp();
        $expiresAt = self::expiresAt($username);

        if ($expiresAt !== null) {
            return $expiresAt <= $now;
        }

        return $dateCreated !== null && $dateCreated->getTimestamp() <= $now - self::LEGACY_MAX_AGE_SECONDS;
    }

    /**
     * Refuses sign-in to a probe account once its expiry has passed.
     *
     * Listens for `LoginUserRetrieved`, the event the login action fires after looking the account up
     * and before checking the password. Craft 6's `UserAuthenticating` would be the natural place, but
     * it does not carry the user. Clearing `$event->user` makes the login action answer exactly as it
     * does for an unknown name or a wrong password — invalid credentials — so the response says
     * nothing about why. Any user without the probe prefix is left exactly as it was, and is never
     * loaded as an element just to be checked.
     */
    public static function guardSignIn(LoginUserRetrieved $event): void
    {
        $user = $event->user;

        if ($user === null) {
            return;
        }

        $username = $user instanceof Model
            ? (string) $user->getAttribute('username')
            : (string) $user->asElement()->username;

        if (str_starts_with($username, self::PREFIX) && self::isExpired($username)) {
            $event->user = null;
        }
    }

    /**
     * Queues the account's deletion for just after it expires.
     *
     * A queue that refuses the job must not fail the pass — the account still expires, sign-in is
     * still refused after that, and garbage collection still deletes it — so the failure is logged and
     * nothing more.
     *
     * Not on the `sync` connection, which ignores delays and would run the job — deleting the account
     * — before the pass that needs it had started. There the sweeps do the work instead.
     */
    public static function scheduleDeletion(string $username, int $expiresAt): void
    {
        try {
            $job = (new DeleteProbeAccountJob($username))
                ->delay(now()->setTimestamp($expiresAt)->addSeconds(self::DELETE_DELAY_SECONDS));

            $connection = $job->connection ?? config('queue.default');

            if (config('queue.connections.'.$connection.'.driver') === 'sync') {
                Log::channel(Plugin::LOG_CHANNEL)->info(sprintf(
                    'Not queuing the deletion of the throwaway account %s: the sync queue cannot delay a job. Garbage collection and the scheduled sweep remove it once it expires.',
                    $username,
                ));

                return;
            }

            Bus::dispatch($job);
        } catch (Throwable $e) {
            Log::channel(Plugin::LOG_CHANNEL)->warning(sprintf(
                'Could not queue the deletion of the throwaway account %s; garbage collection will remove it once it expires. %s',
                $username,
                $e->getMessage(),
            ));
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
        self::destroyById($this->id, $this->username);
    }

    /** Removes an account by ID — the shape a remote plan remembers it in. */
    public static function destroyById(int $id, string $username = ''): void
    {
        try {
            $user = User::find()->id($id)->status(null)->one();

            if ($user instanceof User && str_starts_with((string) $user->username, self::PREFIX)) {
                Elements::deleteElement($user, true);
            }
        } catch (Throwable $e) {
            Log::channel(Plugin::LOG_CHANNEL)->warning('Could not remove the throwaway account '.$username.': '.$e->getMessage());
        }
    }

    /**
     * Removes an account by username: once an exported plan's results are back, or when its delete
     * job comes due.
     *
     * Only ever touches an account carrying the probe prefix, whatever it is handed: the name comes
     * out of a cache entry or a queued job, and neither is somewhere a delete should trust blindly. An
     * account that is already gone is not an error.
     */
    public static function destroyByUsername(string $username): void
    {
        if (! str_starts_with($username, self::PREFIX)) {
            return;
        }

        try {
            $user = User::find()->username($username)->status(null)->one();

            if ($user instanceof User) {
                Elements::deleteElement($user, true);
            }
        } catch (Throwable $e) {
            Log::channel(Plugin::LOG_CHANNEL)->warning('Could not remove the throwaway account '.$username.': '.$e->getMessage());
        }
    }

    /**
     * Deletes every probe account that has expired, and every legacy one that is old enough.
     *
     * Run from garbage collection, the hourly scheduled sweep and the start of every pass. Judged by
     * the expiry in each account's own name rather than by the plan registry, which lives in the cache
     * and cannot be trusted to say what is still in use — so an unexpired account survives whether or
     * not its plan is still remembered, and an expired one goes whether or not it was.
     */
    public static function sweep(?int $now = null): int
    {
        $now ??= now()->getTimestamp();

        $accounts = User::find()
            ->username(self::PREFIX.'*')
            ->status(null)
            ->all();

        $removed = 0;

        foreach ($accounts as $account) {
            if (! $account instanceof User || ! self::isDisposable((string) $account->username, $account->dateCreated, $now)) {
                continue;
            }

            try {
                if (Elements::deleteElement($account, true)) {
                    $removed++;
                }
            } catch (Throwable) {
                // Nothing useful to do; the next sweep tries again.
            }
        }

        return $removed;
    }
}
