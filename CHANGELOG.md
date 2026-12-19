# Changelog

All notable changes to Heat are documented here.

Heat follows [semantic versioning](https://semver.org). The major version tracks Craft, so 5.x
supports Craft 5 — the same convention the rest of the family uses.

## 5.1.1 — 2026-12-19

### Security

- A remote plan's throwaway account now expires with the plan. Before, an account whose plan was
  never ingested kept working, with the password written in the plan file, until a later pass
  happened to clear it. Now its expiry is part of its username: once that time has passed it can't
  sign in, a queued job deletes it a minute later, and garbage collection deletes any the queue
  missed. Accounts made for passes run on the server expire the same way, at the end of the pass's
  time budget.
- The warning `craft heat/measure/plan` prints said the account stopped working when the plan
  expired. It didn't, and the warning now gives the expiry time and says what happens after it.
- Probe accounts left over from 5.1.0, which carry no expiry, are deleted by the next pass or
  garbage collection run once they are two hours old.

## 5.1.0 — 2026-12-19

Adds heat-load, MCP, GraphQL, a custom sidebar label and icon, and an accessibility pass. Nothing in
the database changes, and every existing setting keeps its meaning.

### heat-load

- The measurement pass can be sent by **`heat-load`**, a separate Go binary, instead of the built-in
  PHP client. It isn't one of the PHP workers the pass is counting, it can run from another machine,
  and it times DNS, connect, TLS and first byte for every request. Heat still decides everything —
  pages, samples, tokens, the throwaway account and the arithmetic — and writes it down as a plan;
  the client only executes it.
- Both clients report through the same events and are read by the same code, so the same response
  becomes the same measurement whichever client received it. The instrumentation header is passed
  through untouched and decoded in one place.
- A **Load generator** setting: automatic (heat-load if it can be found and run, otherwise the
  built-in client, with a note saying which and why), heat-load only, or the built-in client. A
  **heat-load binary** setting takes a path or an environment variable; otherwise Heat looks in
  `HEAT_LOAD_BINARY`, `vendor/bin` and the `PATH`, and only ever runs an existing, executable file.
- The binary is spawned without a shell, gets the plan on stdin rather than the command line, and is
  stopped if it outlives the pass's time budget by thirty seconds.
- `craft heat/measure --driver=auto|binary|php` chooses the client for one pass.
- **Remote passes**: `craft heat/measure/plan` writes a plan (mode `0600`, valid for up to an hour)
  for `heat-load run` to execute anywhere, and `craft heat/measure/ingest` reads the results back,
  deletes the plan's throwaway account, runs the editor and queue probes here and stores the costs.
  Only results for a plan this site issued, and that hasn't expired, are accepted.
- Every run records which client measured it, shown on the overview, on each run, in the console
  and through MCP.
- A pass that can't run on production is now refused when the button is pressed, with the reason,
  rather than failing later in the queue.

### MCP

- Seven tools on Craft's MCP server, on Craft 5.12.1+: `heat_status`, `heat_project`,
  `heat_mixes_list`, `heat_machine`, `heat_runs_list`, `heat_run_get` and `heat_measure`. Each
  requires control panel access and a Heat permission, and checks both again when it runs.
  `heat_measure` only queues a pass. Nothing registers on earlier Craft, so the plugin still installs
  on 5.3+.
- MCP, GraphQL and `heat/capacity --json` share one presenter, so the three can't drift. The names
  and shapes match Heat 6.

### GraphQL

- `heatCapacity`, `heatRuns`, `heatRun` and `heatMixes`, behind a new `heatProjections:read` scope
  and never answered on the public schema. No machine report, environment details or control panel
  URLs are exposed.

### Console JSON

- `heat/capacity --json` keeps every key it has always printed and adds the presenter's fields
  alongside them. Infinite values — a response time past saturation — are now `null` instead of
  making the encoder fail.
- Console colour follows `NO_COLOR`.

### Control panel sidebar

- `navLabel`, `navIcon` and `navIconSvg` settings for the sidebar label and icon. A pasted SVG is
  sanitised every time it's drawn, and a bad value falls back to the default instead of breaking
  the nav. Craft's own Control Panel Navigation overrides still win.

### Accessibility

- A pass over every screen against WCAG 2.2 AA; see `ACCESSIBILITY.md` for what was checked, what
  changed and what is still open. In short: table captions and header scopes, text colours that
  reach 4.5:1 (the green and orange used before did not), a load percentage beside every load bar,
  a written severity on every coloured note, a live status line for a queued pass, error messages
  tied to their settings fields, and a traffic-mix picker that no longer reloads the page as you
  arrow through it.

## 5.0.0 — 2026-08-17

Initial release.

### The capacity model

- Every finite resource a request passes through is modelled as **servers × demand**: the PHP
  worker pool, the CPU, the database's real query parallelism and its connection limit. The
  smallest ceiling wins, and it is arithmetic rather than a model — it holds for any traffic
  shape.
- **Ranked bottlenecks**, not just the binding one, because the second entry is what makes the
  first actionable: a database that gives out three percent behind the worker pool is a reason not
  to spend the weekend resizing the pool.
- **Response time and percentiles** from an M/M/c queue, solved through a numerically stable
  Erlang-C built on the Erlang-B recurrence — the textbook formula overflows a double at any real
  worker count.
- The site is modelled as a **closed population**: N visitors who pause, then click. An open model
  has no answer past saturation; a closed one produces the curve that actually happens — throughput
  flattens, latency climbs linearly, the site grinds rather than explodes.
- Throughput and response time are tied together by **Little's law**, so a projection row can never
  contradict itself.
- Failure is reported as the thing that actually happens: past the listen backlog it is a 502, past
  the request timeout it is a 504.

### The measurement pass

- Measures what a request actually costs on this machine: wall time, **real CPU time via
  `getrusage()`**, database time and query count, peak memory, and whether PHP ran at all.
- **Not a load test.** Requests go out one at a time, a few dozen in all, because the model needs
  unloaded service demand and does the extrapolation itself. Safe to run against production, which
  matters — production is the only machine whose answer anybody wanted.
- **Two passes, because the profiler is not free.** Yii renders the raw SQL of every statement to
  label it; that cost is charged to the request being measured. Wall, CPU and memory come from
  requests with profiling off, query count and database time from requests with it on, and the two
  compose without reconciliation.
- A 200 with no instrumentation header is read as the most informative outcome available: a proxy,
  a static cache or a CDN edge answered and the origin was never involved.
- The logged-in path uses a throwaway account signed in through the ordinary login action and
  deleted afterwards — no privileged endpoint. Editor and queue costs are measured in-process by
  duplicating a real entry and running a real search-index job, both hard-deleted immediately.
  Orphans from an interrupted run are cleared at the start of the next one.
- Prices a Craft request that does nothing else, so the cost of *arriving* is separated from the
  cost of the templates.
- Trimmed mean rather than median, because throughput arithmetic wants the mean — with the extremes
  discarded at both ends so one GC pause cannot move the answer.
- Refuses to run on production unless explicitly allowed; caps requests, wall-clock time and error
  rate; and reports *why* requests failed rather than only how many.
- Measured costs replace the estimates automatically, everywhere, with no switch to forget to flip.

### What it knows about the machine

- Probes the **PHP-FPM pool** (`pm.max_children` across the layouts Debian, RHEL, Alpine, Homebrew
  and Bitnami each chose) and Apache's `MaxRequestWorkers`, falling back to RAM ÷ `memory_limit`
  and saying so.
- Reads **cgroup v2 and v1 CPU and memory limits** before the host's own figures, so a container is
  sized by the quota that binds rather than by the 32 cores it happens to be scheduled on.
- Reads the database's connection limit, buffer pool and current usage, on MySQL/MariaDB and
  Postgres, and keeps **connection count and query parallelism as separate numbers** — raising the
  first does not add any of the second.
- Every value carries its provenance: read, inferred or defaulted. Nothing inferred is ever
  presented as measured.

### What it knows about Craft

- Flags the configuration that changes capacity before any hardware does: `devMode` left on,
  template caching disabled, a per-machine cache that will not survive a second web server, image
  transforms generated in-request, and **`runQueueAutomatically`** — with which the queue is not a
  background process at all but HTTP requests taking workers from the same pool as your visitors.

### Traffic

- Four preset mixes — normal browsing, launch day with a cold cache, membership site, editorial
  rush — over five request kinds: cached visitor, rendered visitor, logged-in visitor, editor
  saving an entry, queue job.
- **Think time** is a first-class input, because simultaneous visitors and simultaneous requests
  differ by a factor of roughly a hundred and every capacity argument that goes wrong goes wrong
  there.
- A proxy-cache hit is modelled as costing no worker, no connection, no query and no memory, while
  still counting toward the response time a visitor experiences.

### Remediation

- Each bottleneck comes with what to do about it, quoting the numbers measured on this machine —
  including when *not* to act: Heat refuses to recommend a larger worker pool on a box without the
  RAM to hold one, and says which fixes multiply capacity rather than adding to it.

### Control panel

- An overview showing the ceiling, the comfortable and breaking visitor counts, the ranked walls,
  the load ladder and the advice.
- **Runs**: a projection kept with the machine and the assumptions it was taken against, replayed
  from those rather than from today's, so two of them can be compared honestly.
- Machine overrides, so a laptop can project production.

### Console

- `heat/capacity` projects from the command line — run it over SSH on the production host and the
  answer is about production.
- `heat/capacity/machine` shows what Heat could read and what it had to guess.
- `heat/capacity/mixes` lists the traffic mixes.

### Editions

- **Lite** models visitor traffic — cached pages, rendered pages and logged-in visitors — and keeps
  the most recent projection.
- **Pro** adds editor and queue load, and keeps a run history so two projections can be compared.
  A single capacity number is a fact about today; a pair of them is a fact about a change.
- Lite reports a *higher* ceiling than Pro on the same machine, because it is modelling less load
  rather than finding the load cheaper. Every screen says so rather than letting the number stand
  on its own.
