# Upgrading Heat from Craft 5 to Craft 6

Heat 6 is a native Craft 6 plugin. It runs on Laravel and has no dependency on the Yii 2 adapter.
Your runs, measured costs and settings carry over: Heat's tables, setting keys, permissions, edition
handles, MCP tool names and GraphQL schema are unchanged.

> **Beta.** Heat 6 is in beta, like Craft 6 itself. Test the upgrade on a copy of your site first.
> Heat 5 remains the release for Craft 5.

## Before you start

| | Heat 5.x | Heat 6.x |
| --- | --- | --- |
| Status | Stable | Beta |
| Craft CMS | 5.3+ (5.12.1+ for MCP) | 6.0.0-beta.1+ |
| PHP | 8.2+ | 8.5+ |
| Install | `php craft plugin/install heat` | `php artisan craft:plugin:install heat` |
| Measure from the CLI | `php craft heat/measure` | `php artisan heat:measure` (the old name still works via `php craft`) |
| Queue worker | `php craft queue/listen` | `php artisan queue:work` |

1. **Be on Heat 5.0.0 or later** while the site is still on Craft 5 — 5.1 is best, since it adds the
   heat-load, MCP, GraphQL and sidebar settings Heat 6 also has. (`$minVersionRequired` is 5.0.0: the
   database didn't change in 5.1, and Heat 6's install migration describes the final Heat 5 schema.)

   ```bash
   composer require justinholtweb/craft-heat:^5.1
   php craft up
   ```
2. **Let any queued measurement pass finish.** A Heat 5 job left on the Craft 5 queue doesn't move to
   Laravel's queue.
3. **Ingest or abandon any exported plan.** A plan written by `heat/measure/plan` on Heat 5 can't be
   ingested by Heat 6: its probe tokens were signed by Craft 5's security component and its record
   lives in Craft 5's cache. Its throwaway account is deleted by Heat 6 once it expires — or, for one
   made by Heat 5.1.0, which carried no expiry, once it is two hours old.

## Upgrade

Follow Craft's [Craft 6 upgrade guide](https://craftcms.com/docs/6.x/upgrade.html), and require Heat 6
at the same time as Craft:

```bash
composer require "craftcms/cms:^6.0@beta" "justinholtweb/craft-heat:^6.0@beta" -W
php artisan craft:up
```

## What carries over

- **Runs and measured costs.** `heat_runs` and `heat_costs` keep their rows, so the projections you
  kept replay exactly as before and measured costs stay in use. Which client measured them is read
  from the same places Heat 5.1 writes it (`client` in each cost row's payload, `measurement` in each
  run's payload).
- **Settings.** Every key is the same in project config, including `loadGenerator`,
  `loadGeneratorPath`, `navLabel`, `navIcon` and `navIconSvg`.
- **Config file.** Move `config/heat.php` to `config/craft/heat.php`. Same keys, but Craft 6 merges the file
  straight over the stored settings and does not read Craft 5's `'*'` and per-environment blocks: flatten it, and
  move anything that differs between environments into `.env`, read with `env()`. A file moved across unchanged
  sets nothing.
- **Permissions.** Same names: `heat:view`, `heat:run`, `heat:manage`.
- **Editions.** Same handles: `lite` and `pro`.
- **MCP tools and GraphQL queries.** Identical names, arguments and output.
- **heat-load.** The same binary and protocol; `heat:capacity --json` prints the same keys, so
  `heat-load validate --projection` reads either version's output.
- **Control panel URLs.** `heat`, `heat/runs` and `heat/runs/<id>` are where they were;
  `heat/settings` now redirects to Craft's own settings screen for Heat.

## What changed

Most of these are Craft 6 being a Laravel application; each is a behaviour you can see.

- **Commands are Artisan commands**: `heat:measure`, `heat:measure:plan`, `heat:measure:ingest`,
  `heat:measure:forget`, `heat:capacity`, `heat:capacity:machine`, `heat:capacity:mixes`. The
  Craft 5 names (`heat/measure`, `heat/capacity/mixes`…) still work through `php craft`. Options are
  the same (`--save`, `--force`, `--driver`, `--mix`, `--workers`, `--json`…); `-n` is Laravel's
  `--no-interaction`.
- **Settings use Craft 6's standard plugin settings screen** rather than Heat's own. The table of
  probed values that sat above the machine overrides is gone; each override's instructions now say
  what the probe found here instead (“Probed here: 8 (read)”).
- **Debug mode** is Laravel's `APP_DEBUG` as well as `devMode` (Craft 6 deprecates the latter);
  either being on produces the warning, and the pass's note now begins “Debug mode was on.”
- **The Craft configuration Heat reads is Laravel's.** The cache is judged by its store's driver
  (`file`, `redis`…) rather than Yii's component class, and a new finding flags a `sync` queue
  connection, which runs every job inside the request that dispatched it.
  `generateTransformsBeforePageLoad` no longer exists in Craft 6, so its finding is gone. In
  `heat_machine`'s `craft` list the keys follow: `appDebug`, `environment`,
  `cacheDriver`, `sessionDriver`, `queueDriver`, `configCached` and `routesCached` replace
  `cacheClass`, `sessionClass`, `queueClass` and `generateTransformsBeforePageLoad`.
- **Database time comes from Laravel's `QueryExecuted` event** rather than Yii's profiler. Both time
  each statement around the driver call, so the figures are comparable; queries that bypass
  Laravel's connection (a raw PDO handle) are not counted in either. Laravel's listener renders no
  SQL, so the composition pass now costs the request almost nothing — the two passes are kept anyway,
  so the pass and its arithmetic are identical in both versions.
- **Instrumentation is a global middleware** that the plugin puts first in Laravel's HTTP kernel.
  The time before it runs is measured from `LARAVEL_START` (or the request's own start time) where
  Heat 5 used `YII_BEGIN_TIME`, and is still charged to CPU in full.
- **Probe tokens are sealed with the application key** (`Crypt`, AES-256 with an HMAC) where Heat 5
  used Craft's `hashData()`. Changing `APP_KEY` mid-pass invalidates the pass's tokens.
- **Signing the throwaway account in is Laravel's CSRF flow.** The plan's `session.csrf` step fetches
  the cheap `actions/app/health-check` page for its `XSRF-TOKEN` cookie (`source: "cookie"`) and the
  login sends it back as `X-XSRF-TOKEN`, where Heat 5 read `csrfTokenValue` from session-info
  (`source: "json"`). Craft 6's session-info answers without a persisted session, so the token it
  hands out never matches anything. The verify step is unchanged.
- **The queued pass is announced from the cache.** The overview's status line reads a small record
  the job keeps in Laravel's cache (`queued`, `running`, `finished`, `failed`) rather than asking the
  queue for job info, which Laravel's drivers cannot all answer.
- **Logging** goes to a `heat` Laravel log channel (`storage/logs/heat-*.log`), which
  `config/logging.php` can redefine.
- **A scheduled sweep.** Heat registers an hourly task on Laravel's scheduler that deletes throwaway
  probe accounts whose expiry has passed — the same rule Craft's garbage collection and the start of
  every pass use, as in Heat 5.1.1. Without `php artisan schedule:run` in cron, garbage collection
  and the next pass still clear them.
- **Expired probe accounts are refused at the login action, not at authentication.** Heat 5 vetoes
  sign-in in `User::EVENT_BEFORE_AUTHENTICATE`. Craft 6's equivalent, `UserAuthenticating`, doesn't
  say which user is signing in, so Heat 6 listens for `LoginUserRetrieved` instead and clears the
  user, which the login action answers as invalid credentials. That covers Craft's own sign-in
  (`users/login` and the control panel's); a probe account has no passkey, and a custom sign-in
  route that bypasses Craft's login action would rely on the account being deleted shortly after it
  expires.
- **Deleting a run** posts to `heat/runs/<id>/delete` (was the `heat/runs/delete` action), and asks
  for confirmation first.
- **Choosing a traffic mix** on the overview is a form with a “Show this mix” button rather than a
  select that reloaded the page on change. See [ACCESSIBILITY.md](ACCESSIBILITY.md).
- **The built-in client** is Laravel's HTTP client (Guzzle underneath). Its user agent says
  `Heat/6.0`.

## New in 6

- A `JustinHoltWeb\Heat\Events\MeasurementCompleted` Laravel event after every pass, however it was
  started, with the measurement and the run it kept, if any.
- `php artisan heat:measure --driver=auto|binary|php`, as in Heat 5.1.
- The control panel's status line follows a queued pass as it runs.

See the [changelog](CHANGELOG.md).
