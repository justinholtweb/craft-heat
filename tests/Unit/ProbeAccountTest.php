<?php

declare(strict_types=1);

use craft\elements\User;
use craft\events\AuthenticateUserEvent;
use justinholtweb\heat\jobs\DeleteProbeAccountJob;
use justinholtweb\heat\measure\TestUser;
use yii\queue\Queue;

/**
 * The throwaway account's expiry: written into its username, read back out, and enforced by the
 * sign-in guard, the delete job and the garbage-collection sweep.
 *
 * The sweep's query and the deletes need a database, so what is exercised here is the decision —
 * which accounts it would delete — which is the part that must never be wrong.
 */

function heatProbeUser(string $username, ?string $created = null): User
{
    // A User's constructor attaches the custom field behaviour Craft generates at boot, so there is
    // none without an application. Only the username, creation date and auth error are read here.
    $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
    $user->username = $username;
    $user->dateCreated = $created !== null ? new DateTime($created) : null;

    return $user;
}

it('writes the expiry into the username and reads it back', function() {
    $username = TestUser::usernameFor(1766102400, 'abcdefghij12');

    expect($username)->toBe('heat-probe-1766102400-abcdefghij12')
        ->and(TestUser::expiresAt($username))->toBe(1766102400)
        // On a site with useEmailAsUsername, Craft stores the .invalid address as the username.
        ->and(TestUser::expiresAt($username . '@heat.invalid'))->toBe(1766102400)
        // Well inside Craft's 255-character username limit, address and all.
        ->and(strlen($username . '@heat.invalid'))->toBeLessThan(64);
});

it('reads no expiry from legacy names or anything else, and treats legacy names as expired', function() {
    foreach ([
        'heat-probe-abcdefghijkl',
        'heat-probe-1766102400',
        'heat-probe-1766102400-short',
        'heat-probe-1766102400-ABCDEFGHIJKL',
        'heat-probe-0-abcdefghijkl',
        'heat-probe--1-abcdefghijkl',
        'heat-probe-1766102400-abcdefghijkl@example.com',
        'x-heat-probe-1766102400-abcdefghijkl',
        'admin',
        '',
    ] as $username) {
        expect(TestUser::expiresAt($username))->toBeNull();
    }

    expect(TestUser::isExpired('heat-probe-abcdefghijkl', 0))->toBeTrue()
        ->and(TestUser::isExpired(TestUser::usernameFor(1000, 'abcdefghijkl'), 999))->toBeFalse()
        ->and(TestUser::isExpired(TestUser::usernameFor(1000, 'abcdefghijkl'), 1000))->toBeTrue();
});

it('sweeps expired probe accounts and old legacy ones, and keeps everything else', function() {
    $now = 1_800_000_000;

    $expired = heatProbeUser(TestUser::usernameFor($now - 1, 'expiredaaaaa'), '@' . ($now - 600));
    $live = heatProbeUser(TestUser::usernameFor($now + 600, 'liveaaaaaaaa'), '@' . ($now - 3500));
    $oldLegacy = heatProbeUser('heat-probe-oldlegacyaaa', '@' . ($now - 7201));
    $newLegacy = heatProbeUser('heat-probe-newlegacyaaa', '@' . ($now - 60));
    $person = heatProbeUser('heather', '@' . ($now - 999_999));

    $swept = TestUser::disposable([$expired, $live, $oldLegacy, $newLegacy, $person], $now);

    expect($swept)->toBe([$expired, $oldLegacy])
        ->and(TestUser::isDisposable('heat-probe-nodatecreated', null, $now))->toBeFalse();
});

it('refuses sign-in to an expired probe account, and leaves everyone else alone', function() {
    $attempt = function(string $username): ?string {
        $user = heatProbeUser($username);
        $user->authError = null;
        $event = new AuthenticateUserEvent(['password' => 'whatever']);
        $event->sender = $user;

        TestUser::guardSignIn($event);

        return $user->authError;
    };

    expect($attempt(TestUser::usernameFor(time() - 1, 'expiredaaaaa')))->toBe(User::AUTH_INVALID_CREDENTIALS)
        ->and($attempt('heat-probe-legacyaaaaa'))->toBe(User::AUTH_INVALID_CREDENTIALS)
        ->and($attempt(TestUser::usernameFor(time() + 900, 'liveaaaaaaaa')))->toBeNull()
        ->and($attempt('admin'))->toBeNull()
        ->and($attempt('heather'))->toBeNull();
});

it('queues the account’s deletion for a minute after it expires', function() {
    $queue = new class() extends Queue {
        /** @var list<array{job: mixed, delay: int}> */
        public array $pushed = [];

        protected function pushMessage($message, $ttr, $delay, $priority)
        {
            $this->pushed[] = ['job' => $this->serializer->unserialize($message), 'delay' => (int)$delay];

            return (string)count($this->pushed);
        }

        public function status($id)
        {
            return self::STATUS_WAITING;
        }
    };

    $expiresAt = time() + 900;
    TestUser::scheduleDeletion('heat-probe-' . $expiresAt . '-abcdefghijkl', $expiresAt, $queue);

    expect($queue->pushed)->toHaveCount(1)
        ->and($queue->pushed[0]['job'])->toBeInstanceOf(DeleteProbeAccountJob::class)
        ->and($queue->pushed[0]['job']->username)->toBe('heat-probe-' . $expiresAt . '-abcdefghijkl')
        ->and($queue->pushed[0]['delay'])->toBeGreaterThanOrEqual(900 + TestUser::DELETE_DELAY_SECONDS - 1)
        ->and($queue->pushed[0]['delay'])->toBeLessThanOrEqual(900 + TestUser::DELETE_DELAY_SECONDS);
});
