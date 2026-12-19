# Heat

**Find out how hot your Craft site can run before it melts.**

> **Heat 6 is for Craft CMS 6**, and is a native Craft 6 plugin: Laravel services, Eloquent, Artisan,
> Laravel's queue, scheduler, HTTP client and process runner — no Yii adapter. Upgrading from Heat 5?
> Read [UPGRADING.md](UPGRADING.md). Heat 6 is a beta, like Craft 6.

Heat measures what a request genuinely costs your site on your machine, then works out what happens
when there are ten thousand of them — which resource runs out first, at how many visitors, and what
to do about it.

```
Ceiling
────────────────────
  41.2 requests per second, limited by the PHP worker pool.
  1. PHP workers                  41.2 rps   8 concurrent PHP requests
  2. CPU                          88.1 rps   10 cores available to the web tier
  3. Database                    123.9 rps   about 10 queries running at once
  4. Database connections        514.9 rps   100 of 100 connections usable

Launch day (cold cache)
───────────────────────────────────────────
  visitors     req/s    util        p50        p95  in flight  verdict
       100       9.8     24%      167ms      314ms       1.9  Comfortable
       250      24.5     59%      172ms      338ms       5.0  Comfortable
       294      28.8     70%      182ms      379ms       6.3  Comfortable
       355      34.5     84%      223ms      559ms       9.6  Queueing
       416      39.2     95%      459ms      1.58s      24.2  Falling over
     1,000      41.1    100%      9.95s     42.68s     588.8  Falling over

  Comfortable up to 294 simultaneous visitors; falling over by 416.
```

---

## The problem

There are two kinds of answer to "can the site handle the launch", and both are useless.

The first is a load test. It hits the site until something breaks and reports the number it broke
at. It is real, and it tells you almost nothing you can act on: you learn *that* 270 concurrent
requests was too many, not which resource ran out, not what to change, and not what the number
becomes after you change it. Worse, the honest way to run one is from another machine entirely,
which is exactly the thing nobody has set up at the moment they need the answer.

The second is a spreadsheet. Cores, workers, an assumed page weight, some multiplication. It is
actionable and it is fiction, because it has never met your templates, your query count, or the
fact that your homepage does forty-one things before it renders.

Heat does the half of each that works. It measures the real cost of a request — wall time, real CPU
time, database time and query count, memory, and time blocked on somebody else's API — and it reads
the real limits of the machine: the FPM pool, the cgroup CPU quota, the connection limit, the
database's actual query parallelism. Then it does the arithmetic that turns those into a wall, and
tells you which wall, and what is behind it.

---

## What it actually computes

**The ceiling is arithmetic.** If a request occupies one of *m* things for *D* seconds, the system
cannot complete more than *m/D* requests per second. That is operational law: it holds for any
arrival pattern, any scheduler, any shape of traffic, and it needs no assumptions at all. Heat
computes it for every finite resource a request touches and reports the smallest. This is the
number to bet on.

**The latency is a model.** How bad it gets *before* the ceiling depends on how requests bunch up,
which needs a queueing assumption — M/M/c, solved through Erlang-C. It is an approximation, and it
is the right one, because a resource with *c* servers and roughly independent arrivals is precisely
what an FPM pool is. Heat says which of its numbers are which, rather than presenting both in the
same voice.

**The site is a closed population.** N visitors, each of whom pauses, then clicks. This matters more
than any coefficient. An open model — "assume 900 requests per second arrive" — has no answer past
saturation at all: the queue goes to infinity and the prediction becomes the word "infinity". Real
visitors wait when a site is slow, so they click less often, so the arrival rate falls. That
feedback is what makes the numbers past the ceiling both finite and true — throughput flattens,
latency climbs linearly, and the site grinds rather than explodes.

**Visitors are not requests.** Ten thousand people reading a page for ten seconds each generate
about a thousand requests per second, not ten thousand. Nearly every capacity argument that goes
wrong goes wrong exactly there, so think time is a first-class input rather than a hidden constant.

---

## The measurement pass

**It is not a load test, and that is the design rather than a shortcut.** The model needs *service
demand* — how long one request occupies a worker with nothing else in the way — and then does the
extrapolation itself, rigorously. Measuring under load gives a number already contaminated by
queueing, which the model would then queue a second time; and a load generator running on the
machine it is testing competes for the very workers it is trying to count.

So requests go out one at a time, a few dozen in all, and the site never notices. A pass is safe to
run against production in a way a load test never is — which matters, because production is the only
machine whose answer anybody wanted.

What it measures, per scenario:

| | how |
| --- | --- |
| Wall time | instrumentation inside the request, not the client's stopwatch |
| **Real CPU time** | `getrusage()`, so *working* and *waiting* are actually distinguished |
| Database time and query count | Laravel's `QueryExecuted` event, in a separate pass — see below |
| Peak memory | what a worker has to be sized for |
| **Whether PHP ran at all** | a 200 with no instrumentation header means a proxy or CDN answered |

Two details carry more weight than the rest:

**Counting queries runs in its own pass.** In Heat 5 that was essential — Yii's profiler renders the
raw SQL of every statement as a label, real work charged to the request being measured. Laravel times
every query anyway, so Heat 6's listener only adds a counter per statement; the two passes are kept
regardless, so wall, CPU and memory are still taken with nothing listening, and the pass is the same
in both versions. Database timings are taken around execution itself, so the two passes compose
without reconciliation. A tool whose measurement inflates the thing it measures is the exact failure
this exists to avoid.

**CPU is measured, not inferred.** Wall time minus database time would charge a request blocked on a
payment gateway to the CPU, and the model would then confidently recommend more cores that would not
help by a single request per second. What is left after real CPU and real database time is reported
as what it is: blocked on something else.

The logged-in path is measured by creating a throwaway account, signing it in through the ordinary
login action — Laravel's way, with the `XSRF-TOKEN` cookie sent back as `X-XSRF-TOKEN`, exactly as a
JavaScript front end would — and deleting it afterwards. No privileged shortcut, no session-forging
endpoint. The
editor and queue paths are measured in-process, doing the real work: duplicating an entry that
actually exists on the site so the save carries real content, and running a real search-index job.
Both are hard-deleted immediately, and orphans from an interrupted run are cleared at the start of
the next one.

It also prices a Craft request that does nothing at all, which is a number most people have never
seen and often the most surprising line in the report.

---

## heat-load: a client that isn't one of the workers

The pass is the same whichever client sends it — the same pages, the same signed tokens, the same
sequential requests, the same arithmetic afterwards. What `heat-load` changes is *who* sends them,
for three reasons:

1. **It isn't one of the PHP workers being counted.** The built-in client runs inside PHP, and a
   pass started from the control panel runs in a queue job — which, with Craft's default queue
   runner (or a `sync` queue connection), is itself a request occupying a worker. For a few dozen sequential requests that is a
   small distortion rather than a wrong answer, but a separate binary doesn't have it at all.
2. **It can run from another machine.** Export a plan, run it anywhere, bring the results back.
   That is the honest place for a client to be.
3. **Finer timing.** It records DNS, connect, TLS and time-to-first-byte for every request.

Heat still decides everything: which pages, how many samples, the tokens, the throwaway account,
and all of the arithmetic. `heat-load` only executes the list and reports what came back — and it
passes the instrumentation header through untouched, so a response becomes a measurement through
exactly the same code whichever client received it. The editor and queue probes stay in-process,
because they aren't HTTP.

`heat-load` is a single static binary, built from the Heat 5 repository's
[`loadgen/`](https://github.com/justinholtweb/craft-heat/blob/main/loadgen/README.md); the protocol
between it and Heat is its [`PROTOCOL.md`](https://github.com/justinholtweb/craft-heat/blob/main/loadgen/PROTOCOL.md).
Heat 5 and Heat 6 speak the same protocol to the same binary.

### Locally

Put the binary where Heat will find it — `vendor/bin/heat-load`, anywhere on the `PATH`, or a path
in `HEAT_LOAD_BINARY` or the **heat-load path** setting — and the next pass uses it. The
**Load generator** setting decides what happens when it can't:

| Setting | Behaviour |
| --- | --- |
| **Automatic** (default) | heat-load if it can be found and run, otherwise the built-in client. The run says which was used, and why. |
| **heat-load only** | heat-load, or the pass fails with the reason. Nothing falls back quietly. |
| **The built-in PHP client** | Laravel's HTTP client, inside PHP. |

Heat spawns the binary with Laravel's `Process` and an argument array — no shell — and hands it the plan
on stdin, never on the command line or in a temporary file, because the plan holds probe tokens and
a throwaway password. A binary that runs past the pass's time budget plus thirty seconds is stopped.
If `proc_open()` is disabled, **Automatic** uses the built-in client and says so.

```bash
php artisan heat:measure --driver=binary   # insist on heat-load for this pass
php artisan heat:measure --driver=php      # or on the built-in client
```

Which client measured the costs is shown on the overview, on every run, in the console and in the
MCP status tool.

### From another machine

```bash
php artisan heat:measure:plan --out=plan.json --ttl=900   # on the server
heat-load run --plan plan.json --out results.jsonl        # anywhere that can reach the site
php artisan heat:measure:ingest results.jsonl --save      # back on the server
```

`plan` creates the throwaway account, signs tokens valid for `--ttl` seconds (at most an hour),
writes the plan with mode `0600`, and prints the command to run. The file is a short-lived
credential: copy it over SSH rather than a chat window, and delete it afterwards. `ingest` only
accepts results for a plan this site issued and that hasn't expired, deletes the plan's account,
runs the editor and queue probes here (Pro), and stores the costs exactly as `heat:measure` does —
`--save` keeps the projection too. The account expires with the plan, whether or not the results
ever come back: after that it can't sign in, and it is deleted about a minute later by a queued job.
If the queue can't delay jobs (the `sync` connection) or isn't running, Craft's garbage collection,
Heat's hourly sweep on Laravel's scheduler (`php artisan schedule:run`) or the next pass deletes it
instead, whichever comes first.

---

## The resources it models

| Resource | Servers | Held for | Runs out when |
| --- | --- | --- | --- |
| PHP workers | `pm.max_children` | the whole request | dynamic traffic exceeds the pool |
| CPU | cores, or the cgroup quota | the CPU portion | the pool is bigger than the cores can feed |
| Database | real query parallelism | query time | queries queue behind each other |
| Database connections | `max_connections` | the whole request | the pool outgrows the limit |

The last two are deliberately separate numbers. `max_connections` is how many clients may be
*connected*; it is usually in the hundreds and it is not a throughput limit. Four hundred
connections on four cores does not run four hundred queries — it runs four and queues three hundred
and ninety-six. Confusing the two is why "we raised `max_connections` and it got slower" is a thing
people say.

Memory is not a queue, so it is not modelled as one. It caps the worker count instead: a pool
configured beyond what RAM supports does not queue, it forks until the OOM killer picks something —
frequently the database. Heat models the pool the machine can actually run and says so.

---

## What it reads off the machine

- **The FPM pool**, from the pool configuration — across the layouts Debian, RHEL, Alpine, Homebrew
  and Bitnami each settled on — preferring the pool belonging to the PHP that is *running*, because
  a box with several versions installed will otherwise hand you the worker count of an interpreter
  that has not executed anything in years.
- **cgroup v2 and v1 limits before the host's own figures.** A container reporting 32 cores through
  `/proc/cpuinfo` may have a quota of two, and a worker pool sized off the former gets throttled
  into the ground with every dashboard showing idle CPU.
- **The database's connection limit, buffer pool and current usage**, on MySQL/MariaDB and Postgres.
- **Craft's own configuration, and the Laravel application it runs in**, for the settings that change
  capacity before any hardware does: debug mode (`APP_DEBUG`, or `devMode`) left on, template caching
  disabled, a `file` cache store that will not survive a second web server, a `sync` queue connection
  that runs every job inside the request that dispatched it, and `runQueueAutomatically` — with which
  the queue is not a background process at all but HTTP requests taking workers from the same pool
  as your visitors.

Every value carries how it was obtained: read, inferred, or defaulted. Nothing inferred is ever
presented as measured, because a confidently stated worker count that was really a guess is the
single most common way a capacity prediction goes wrong.

---

## The advice

Naming a bottleneck is the easy half. "You are worker-bound" is true of nearly every Craft site
under load and tells nobody what to change on Monday. So each wall comes with what to do about it,
quoting the numbers measured on your machine, and ranked walls rather than just the binding one —
because the second entry is what makes the first actionable:

> There is RAM for 369 workers and only 8 are configured. Raising `pm.max_children` to 369 moves
> this ceiling to about 1,900 requests per second — but check the next wall before you do: CPU gives
> out at 88.1 requests per second, so the real gain stops there.

It also says when *not* to act. Heat will not recommend a larger pool on a box without the RAM to
hold one, and it distinguishes the fixes that multiply capacity from the ones that merely add to it:

> Only 25% of the modelled traffic is served without touching PHP. Requests answered by a reverse
> proxy, a static cache or a CDN edge never take a worker, so they do not count against this ceiling
> at all — pushing the hit rate to 80% would put this ceiling at roughly 154 requests per second
> without changing a line of the site. This is the only fix on the list that multiplies capacity;
> everything else adds to it.

---

## Traffic mixes

Four presets, over five kinds of request — cached visitor, rendered visitor, logged-in visitor,
editor saving an entry, and queue job.

| Mix | For |
| --- | --- |
| **Normal browsing** | a settled site with a working cache and a trickle of editing |
| **Launch day** | the case worth planning for: the campaign lands and the cache is cold |
| **Membership site** | almost nothing cacheable, because almost everyone is signed in |
| **Editorial rush** | a team publishing hard, and a queue full of the work those saves created |

Sites do not fall over at their busiest hour. They fall over at their busiest hour with an empty
cache, which is why the launch mix exists and why a cached and an uncached page are separate costs
rather than one averaged one.

---

## Console

Run it over SSH on the production host and the answer is about production, which is otherwise the
largest single source of wrong capacity numbers.

```bash
php artisan heat:measure                        # measure what a request costs here
php artisan heat:measure --save                 # …and keep the resulting projection
php artisan heat:measure:forget                 # go back to estimates
php artisan heat:capacity                       # project the default mix
php artisan heat:capacity --mix=launch          # cold-cache launch day
php artisan heat:capacity --workers=64 --cores=16
php artisan heat:capacity --users=500,1000,2500 --save
php artisan heat:capacity:machine               # what was read, and what was guessed
php artisan heat:capacity:mixes                 # the available traffic mixes
php artisan heat:capacity --json                # the projection as JSON, for scripts and heat-load validate
```

The Craft 5 names still work through `php craft` (`php craft heat/capacity --json`).

`--json` keeps every key it has always printed, so scripts reading it keep working, and adds the
fields the MCP tools and GraphQL use (`mix`, `costsSource`, `measuredAt`, `client`, `ceiling`,
`comfortableVisitors`, `breakingVisitors`, `walls`, `advice`). Values that are infinite — a response
time past saturation — are `null`. Console colour follows [`NO_COLOR`](https://no-color.org), and no
verdict is carried by colour alone.

---

## MCP

Heat adds tools to Craft's MCP server (`php artisan craft:mcp:serve`, or over HTTP), so an assistant
connected to the site can ask what it can take.

| Tool | Permission | What it does |
| --- | --- | --- |
| `heat_status` | View projections and runs | The ceiling, comfortable and breaking visitor counts, the walls, and whether the costs were measured — for the default mix |
| `heat_project` | View projections and runs | Projects a mix, optionally for a different machine (`workers`, `cores`, `memoryMb`, `connections`), visitor counts or think time. Never saves |
| `heat_mixes_list` | View projections and runs | The traffic mixes |
| `heat_machine` | View projections and runs | What Heat knows about the server, and how it knows it: read, inferred, default or override |
| `heat_runs_list` | View projections and runs | Kept runs, newest first |
| `heat_run_get` | View projections and runs | One run in full, replayed against its own machine and costs |
| `heat_measure` | Start a run | Queues a measurement pass. Never runs it inline, and refuses on production unless Heat's settings allow it |

Every tool needs control panel access as well as the Heat permission, and checks both again when it
runs. The names and output shapes are the same in Heat 5.

---

## GraphQL

Four read-only queries, behind a **Query Heat projections and runs** scope in the schema editor.
They are never answered on the public schema, whatever its scopes — a projection says how much
traffic it takes to knock the site over.

```graphql
{
  heatCapacity(mix: "launch", users: [100, 500, 1000]) {
    costsSource
    ceiling { resource label rps }
    comfortableVisitors
    breakingVisitors
    rows { visitors rps utilisation p95Ms verdict }
  }
  heatRuns(limit: 5) { id mix ceilingRps resource dateCreated }
  heatMixes { handle label description }
}
```

`heatRun(id: Int)` returns one run (the latest without an `id`), with its `projection` replayed from
what it was taken against. GraphQL carries no machine report, environment details or control panel
URLs, and cannot start a pass.

---

## Sidebar label and icon

Heat's settings, under **Control panel**, set the sidebar label (up to 64 characters), an icon from Craft's
icon picker, or a pasted `<svg>`. A pasted SVG is sanitised every time it is drawn, and a value Heat
can't draw falls back to the default rather than breaking the navigation. An override set in
Craft's own **Settings → Control Panel Navigation** still wins.

---

## Accessibility

Heat's control panel screens target WCAG 2.2 AA. What was checked, how, what changed and what is
still known to be missing is in [ACCESSIBILITY.md](ACCESSIBILITY.md) — including the parts that
haven't been verified yet.

---

## Control panel

- **Overview** — the ceiling, the comfortable and breaking visitor counts, the ranked walls, the
  load ladder and the advice, with a button to measure. Until a pass has run, the costs are
  documented estimates and the page says so in as many words.
- **Runs** — a projection kept together with the machine and the assumptions it was taken against,
  and replayed from those rather than from today's. Capacity questions are never asked once; the
  interesting form is what changed.
- **Settings** — Craft's standard plugin settings screen: machine overrides, so a laptop can project
  production (each shows what the probe found here), the limits a measurement pass is allowed to push
  to, which client sends it, and the sidebar label and icon.

---

## Editions

| | Lite | Pro |
| --- | --- | --- |
| Capacity model, ranked walls, remediation | ✓ | ✓ |
| Machine probes and overrides | ✓ | ✓ |
| Measurement pass | ✓ | ✓ |
| Visitor and logged-in visitor load | ✓ | ✓ |
| Preset traffic mixes | ✓ | ✓ |
| Console projections | ✓ | ✓ |
| Keep the latest projection | ✓ | ✓ |
| Editor and queue load | | ✓ |
| Run history, to compare two projections | | ✓ |

Lite models what visitors do to a site; Pro also models what the people running it do — concurrent
editors saving entries, and the queue work those saves create. Comparison is Pro for the same
reason: a single capacity number is a fact about today, and a pair of them is a fact about a change.

Planned for Pro: custom scenarios and workload mixes, scheduled projections, and regression alerts.

---

## Requirements

Craft CMS 6.0.0-beta.1+ and PHP 8.5+. No runtime dependencies beyond Craft. `heat-load` is optional,
and the built-in client is used without it. Measurement passes started from the control panel or MCP
run on Laravel's queue, so something must be working it (`php artisan queue:work`).

## Installation

```bash
composer require "justinholtweb/craft-heat:^6.0@beta"
php artisan craft:plugin:install heat
```
