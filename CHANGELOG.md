# Changelog

All notable changes to Heat are documented here.

Heat follows [semantic versioning](https://semver.org). The major version tracks Craft, so 6.x
supports Craft 6 — the same convention the rest of the family uses.

## 6.0.0-beta.1 — 2026-12-19

Heat for Craft CMS 6, rebuilt as a native Craft 6 plugin. It runs on Laravel and has no dependency on
the Yii 2 adapter. Craft 6 is in beta, and so is this release. Be on Heat 5.0.0 or later before
upgrading Craft, and see [the upgrade guide](UPGRADING.md).

Everything in Heat 5.0.0 is here, with the same numbers: the capacity model, the Erlang-C solver,
the workload arithmetic and the aggregation are ported unchanged, and their tests prove it.

### Security

- Includes the fix from Heat 5.1.1: a remote plan's throwaway account expires with the plan. Its
  expiry is part of its username; once that time has passed it can't sign in through Craft's login
  action, a delayed queued job deletes it a minute later, and Craft's garbage collection, the hourly
  scheduled sweep and the next pass delete any the queue missed. `heat:measure:plan` says so, with
  the time.

### Added

- **heat-load.** The measurement pass can be sent by `heat-load`, the separate load generator,
  instead of the built-in client — it isn't one of the PHP workers being counted, it can run from
  another machine, and it times DNS, connect, TLS and first byte. Heat decides everything and writes
  it as a plan; the client only executes it. Both clients report through the same events and are read
  by the same code, so the same response becomes the same measurement either way.
- A **Load generator** setting (automatic, heat-load only, or the built-in client) and a
  **heat-load path** setting that takes a path or an environment variable; otherwise Heat looks in
  `HEAT_LOAD_BINARY`, `vendor/bin` and the `PATH`. The binary is started with Laravel's `Process`,
  without a shell, with the plan on stdin, and stopped if it outlives the pass's budget by thirty
  seconds. `php artisan heat:measure --driver=…` chooses for one pass.
- **Remote passes**: `php artisan heat:measure:plan` writes a plan (mode `0600`, valid for up to an
  hour) and `php artisan heat:measure:ingest` reads the results back, deletes the plan's throwaway
  account, measures the editor and queue work here and stores the costs. Only results for a plan this
  site issued, while it is valid, are accepted.
- Every pass records which client measured it — on the overview, on each run, in the console and in
  MCP.
- **MCP tools** on Craft's MCP server: `heat_status`, `heat_project`, `heat_mixes_list`,
  `heat_machine`, `heat_runs_list`, `heat_run_get` and `heat_measure`, acting as the MCP user with
  Heat's permissions. Same names and output as Heat 5.
- **GraphQL**: `heatCapacity`, `heatRuns`, `heatRun` and `heatMixes`, behind a *Heat* schema
  component (`heatProjections:read`). Read-only, and never on the public schema.
- **Sidebar label and icon**: a custom label, an icon from Craft's icon picker (custom icon sets
  included), or a pasted SVG, sanitised every time it's drawn.
- `heat:capacity --json` adds `mix`, `costsSource`, `measuredAt`, `client`, `ceiling`,
  `comfortableVisitors`, `breakingVisitors`, `walls` and `advice` to the keys it has always printed.
- A `MeasurementCompleted` Laravel event, a `heat` log channel, and an hourly scheduled sweep of
  leftover probe accounts.
- The overview announces a queued pass as it is queued, runs and finishes, in a polite live region.
- An accessibility pass over every screen, the stylesheet and the script, targeting WCAG 2.2 AA:
  see [ACCESSIBILITY.md](ACCESSIBILITY.md).

### Changed

- Console commands are Artisan commands: `heat:measure`, `heat:measure:plan`, `heat:measure:ingest`,
  `heat:measure:forget`, `heat:capacity`, `heat:capacity:machine` and `heat:capacity:mixes`. The
  Craft 5 names still work through `php craft`.
- Settings use Craft 6's standard plugin settings screen. Every key is unchanged.
- The Craft configuration Heat reads is the Laravel application's: `APP_DEBUG` as well as `devMode`,
  the cache store's driver, the queue connection (a `sync` connection is now flagged). The
  `generateTransformsBeforePageLoad` finding is gone with the setting.
- Database time is read from Laravel's `QueryExecuted` event rather than Yii's profiler.
- PHP 8.5 and Craft 6.0.0-beta.1 or later.
