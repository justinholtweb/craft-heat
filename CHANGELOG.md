# Changelog

All notable changes to Heat are documented here.

Heat follows [semantic versioning](https://semver.org). The major version tracks Craft, so 5.x
supports Craft 5 — the same convention the rest of the family uses.

## 5.0.0 — unreleased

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
