<?php

declare(strict_types=1);

use CraftCms\Cms\GarbageCollection\GarbageCollection;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Bus;
use JustinHoltWeb\Heat\Jobs\DeleteProbeAccountJob;
use JustinHoltWeb\Heat\Measure\TestUser;
use JustinHoltWeb\Heat\Services\Measure;

use function CraftCms\Cms\action_url;

/*
 * The throwaway account's expiry: written into its username, read back out, and enforced at the
 * login action, by the delayed delete job, by garbage collection and by the scheduled sweep.
 */

/** Whether a user by this name exists, in any status. */
function heatProbeExists(string $username): bool
{
    return User::find()->username($username)->status(null)->exists();
}

/** A probe account in the shape Heat 5.1.0 and earlier made, with no expiry in its name. */
function heatLegacyProbe(): string
{
    $username = TestUser::PREFIX.'legacyabcdef';
    $user = new User(['username' => $username, 'email' => $username.'@heat.invalid', 'active' => true, 'newPassword' => 'Legacy-password-1']);
    expect(Elements::saveElement($user))->toBeTrue();

    return $username;
}

it('writes the expiry into the username and reads it back', function () {
    $username = TestUser::usernameFor(1766102400, 'abcdefghij12');

    expect($username)->toBe('heat-probe-1766102400-abcdefghij12')
        ->and(TestUser::expiresAt($username))->toBe(1766102400)
        // On a site with useEmailAsUsername, Craft stores the .invalid address as the username.
        ->and(TestUser::expiresAt($username.'@heat.invalid'))->toBe(1766102400)
        // Well inside Craft's 255-character username limit, address and all.
        ->and(strlen($username.'@heat.invalid'))->toBeLessThan(64);

    $account = TestUser::create(now()->getTimestamp() + 900);

    expect(TestUser::expiresAt($account->username))->toBe(now()->getTimestamp() + 900)
        ->and($account->username)->toMatch('/^heat-probe-\d+-[a-z0-9]{12}$/');

    $account->destroy();
});

it('reads no expiry from legacy names or anything else, and treats legacy names as expired', function () {
    foreach ([
        'heat-probe-abcdefghijkl',
        'heat-probe-1766102400',
        'heat-probe-1766102400-short',
        'heat-probe-1766102400-ABCDEFGHIJKL',
        'heat-probe-0-abcdefghijkl',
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

it('gives a plan, its tokens and its account one expiry', function () {
    ['plan' => $plan] = app(Measure::class)->plan(600);

    expect(TestUser::expiresAt((string) $plan->account?->username))->toBe($plan->expiresAt->getTimestamp())
        ->and($plan->expiresAt->getTimestamp() - $plan->createdAt->getTimestamp())->toBe(600);

    $plan->account?->destroy();
});

it('deletes expired and old legacy accounts on garbage collection, and keeps unexpired ones', function () {
    $legacy = heatLegacyProbe();
    $soon = TestUser::create(now()->getTimestamp() + 60);
    $later = TestUser::create(now()->getTimestamp() + 3 * 3600);
    // Team's user limit leaves room for the admin and four more; the admin stands in for everybody
    // who is not a probe.
    $person = $this->admin();

    $this->travel(2)->hours();
    $this->travel(1)->seconds();
    $fresh = TestUser::create(now()->getTimestamp() + 900);

    app(GarbageCollection::class)->run(force: true);

    expect(heatProbeExists($legacy))->toBeFalse()
        ->and(heatProbeExists($soon->username))->toBeFalse()
        ->and(heatProbeExists($later->username))->toBeTrue()
        ->and(heatProbeExists($fresh->username))->toBeTrue()
        ->and(User::find()->id($person->id)->status(null)->exists())->toBeTrue();

    $later->destroy();
    $fresh->destroy();
});

it('keeps a legacy account younger than two hours, and sweeps by the same rule on the schedule', function () {
    $legacy = heatLegacyProbe();
    $expired = TestUser::create(now()->getTimestamp() - 1);
    $live = TestUser::create(now()->getTimestamp() + 900);

    expect(app(Measure::class)->sweepOrphans())->toBe(1)
        ->and(heatProbeExists($legacy))->toBeTrue()
        ->and(heatProbeExists($expired->username))->toBeFalse()
        ->and(heatProbeExists($live->username))->toBeTrue();

    $live->destroy();
    TestUser::destroyByUsername($legacy);
});

it('refuses sign-in once a probe account has expired, and leaves other users alone', function () {
    $account = TestUser::create(now()->getTimestamp() + 60);
    $person = $this->userWith([], 'heather');
    $person->newPassword = 'Heather-password-1';
    expect(Elements::saveElement($person))->toBeTrue();

    $this->travel(61)->seconds();

    $this->postJson(action_url('users/login'), ['loginName' => $account->username, 'password' => $account->password])
        ->assertStatus(400);
    $this->getJson(action_url('users/session-info'))->assertJson(['isGuest' => true]);

    $this->postJson(action_url('users/login'), ['loginName' => 'heather', 'password' => 'Heather-password-1'])
        ->assertOk();

    $account->destroy();
});

it('queues the account’s deletion for a minute after it expires', function () {
    config(['queue.default' => 'database']);
    Bus::fake([DeleteProbeAccountJob::class]);

    $expiresAt = now()->getTimestamp() + 900;
    $account = TestUser::create($expiresAt);

    Bus::assertDispatched(DeleteProbeAccountJob::class, fn (DeleteProbeAccountJob $job) => $job->username === $account->username
        && $job->delay instanceof DateTimeInterface
        && $job->delay->getTimestamp() === $expiresAt + TestUser::DELETE_DELAY_SECONDS);

    $account->destroy();
});

it('does not queue the deletion on the sync connection, which would run it at once', function () {
    config(['queue.default' => 'sync']);
    Bus::fake([DeleteProbeAccountJob::class]);

    $account = TestUser::create(now()->getTimestamp() + 900);

    Bus::assertNotDispatched(DeleteProbeAccountJob::class);
    expect(heatProbeExists($account->username))->toBeTrue();

    $account->destroy();
});

it('deletes only probe accounts, and does nothing when the account is already gone', function () {
    $account = TestUser::create(now()->getTimestamp() + 900);
    $person = $this->userWith([], 'heather');

    (new DeleteProbeAccountJob($account->username))->handle();
    (new DeleteProbeAccountJob($account->username))->handle();
    (new DeleteProbeAccountJob('heather'))->handle();

    expect(heatProbeExists($account->username))->toBeFalse()
        ->and(User::find()->id($person->id)->status(null)->exists())->toBeTrue();
});
