# Tests

Pest 5. `Unit/` is plain PHP with no Craft application: the capacity model, Erlang-C, workloads,
aggregation and remediation (ported from Heat 5 unchanged, to prove the numbers did not move), plus
the shared output shapes (`PresenterTest`) and the reader both clients' reports go through
(`PassLogTest`, against recorded `heat-load` output in `Fixtures/`).

`Feature/` runs on `CraftCms\Cms\Plugin\Testing\PluginTestCase`: a real Craft 6 install with Heat
installed, on in-memory SQLite, each test in a rolled-back transaction. It covers the MCP tools as
different users, GraphQL with and without the scope and on the public schema, settings and nav
sanitising, the control panel routes and permissions, plan building, the PHP client against
`Http::fake()`, `heat-load` against `Process::fake()` and the recorded fixtures (no binary needed),
remote ingest, the console commands and their Craft 5 aliases, the request instrumentation, and the
in-process editor and queue probes against an entry made with Craft's own factories.

```bash
ddev test            # or vendor/bin/pest
ddev analyse         # PHPStan (Larastan, level 6) and Pint
```
