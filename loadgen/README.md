# heat-load

The HTTP client for Heat’s measurement pass, as a single static binary — and, separately, a way to
check Heat’s prediction against real traffic.

```
heat-load run [--plan FILE|-] [--out FILE]
heat-load validate --site URL --users 10,25,50 [--think 5s] [--step 60s] [--paths /,/about]
                   [--projection FILE] [--max-users 500] [--yes] [--json]
heat-load version
```

## Why it exists

Heat’s measurement pass is **not a load test**, and `heat-load` does not make it one. The model needs
*service demand* — how long one request occupies a worker with nothing else in the way — and does the
extrapolation itself. Measuring under load would hand it a number already contaminated by queueing,
which it would then queue a second time. So the pass sends a few dozen requests, one at a time, and
the site never notices. That is unchanged.

What changes is who sends them. Heat used to make those requests with Guzzle, from PHP, and that has
three problems a separate binary does not:

1. **It occupied a worker it was counting.** When the pass runs from a queue job on the web server,
   the PHP process making the requests is one of the very workers the model is trying to count.
   `heat-load` is not a PHP worker.
2. **It could only run on the server.** The honest place for a client is somewhere else — across the
   network, where visitors are. Heat can now export the pass as a plan, `heat-load` can run it on any
   machine, and Heat ingests the results.
3. **It could not say where the client’s time went.** `heat-load` records DNS, connect, TLS and
   time-to-first-byte for every request, so when the client’s total is far above the server’s own
   figure, it is clear whether the network, the handshake or the site was responsible.

Nothing else moved. Everything that *decides* — which pages to measure, how many samples, the signed
probe tokens, the throwaway account, aggregation, the model — is still PHP. `heat-load` only carries
out a plan, and passes the site’s metrics header back without reading it, so a sample it takes and a
sample Guzzle took become the same measurement. The in-process probes (an editor saving an entry, a
queue job) are still PHP too, because they are not HTTP requests.

If the binary is not installed, Heat uses its built-in PHP client and says so. Nothing breaks.

## Install

Download the binary for your platform from the release, or build it (below), and put it where Heat
will find it. Heat looks, in order, at:

1. the **Load generator path** setting (`loadGeneratorPath`, which may be an environment variable
   such as `$HEAT_LOAD_BINARY`);
2. the `HEAT_LOAD_BINARY` environment variable;
3. `vendor/bin/heat-load` in the project;
4. `heat-load` on the `PATH`.

Only an existing, executable regular file is accepted. Check it with:

```bash
heat-load version
# heat-load 1.0.0
```

The **Load generator** setting (`loadGenerator`) chooses what Heat does with it: `auto` (the default)
uses the binary if it is there and runs, and the PHP client otherwise; `binary` insists on it and
fails the pass with a clear message if it cannot run; `php` ignores it.

## Build

Go 1.23 or later, standard library only — there are no third-party modules.

```bash
make test        # gofmt check, go vet, go test -race
make build       # ./heat-load for this machine
make dist        # every platform into dist/, plus SHA256SUMS
make dist VERSION=1.0.1
```

`make dist` cross-compiles static binaries (`CGO_ENABLED=0`, `-trimpath -ldflags "-s -w -X main.version=…"`)
for linux/amd64, linux/arm64, darwin/arm64, darwin/amd64 and windows/amd64. No Go on the host:

```bash
docker run --rm -v "$PWD":/src -w /src golang:1.26 make test dist
```

## The measurement pass

### Locally — Heat does this for you

When a pass runs (the **Measure** button, `craft heat/measure`, or `php artisan heat:measure`), Heat
spawns `heat-load run` directly — no shell — writes the plan to its stdin, and reads results from its
stdout. The plan travels on stdin because it holds probe tokens and the throwaway account’s password,
and neither argv nor a temporary file is private on a shared host. There is nothing to configure
beyond putting the binary where Heat can find it.

The run’s detail page and the console output say which client took the measurements:
`heat-load 1.0.0` or `php`.

### From another machine

The useful case: run the client from your laptop, a CI runner or a box in another region, so that it
is neither on the server it measures nor competing with it.

**1. Export a plan** on the server:

```bash
php craft heat/measure/plan --out=plan.json --ttl=900      # Craft 5
php artisan heat:measure:plan --out=plan.json --ttl=900    # Craft 6
```

This writes `plan.json` with mode `0600`, creates the throwaway account the logged-in phase signs in
as, and prints the command to run. **The file contains a short-lived credential** and two signed
tokens: copy it over a secure channel, and delete it when you are done. It expires after `--ttl`
seconds (15 minutes by default, an hour at most), after which `heat-load` refuses it, the site
ignores its tokens and the account can no longer sign in. The account is deleted about a minute
later by a queued job, or by garbage collection if the site's queue isn't running, so a plan that is
never brought back doesn't leave a working password behind.

**2. Run it** wherever you like:

```bash
heat-load run --plan plan.json --out results.jsonl
```

Progress is printed while it runs. The requests go out one at a time, exactly as they would from the
server; this is still not a load test.

**3. Ingest the results** back on the server:

```bash
php craft heat/measure/ingest results.jsonl --save          # Craft 5
php artisan heat:measure:ingest results.jsonl --save        # Craft 6
```

Heat checks it issued the plan, deletes the throwaway account, runs the in-process work probes (Pro),
and stores the run exactly as a local pass would. `--save` keeps the projection.

### What it does, precisely

The full contract — every plan field, every result field, the rules and the exit codes — is in
[PROTOCOL.md](PROTOCOL.md). In short, it does what Heat’s PHP client did:

- one request at a time, one keep-alive connection;
- per phase: optional sign-in, then warmup, then timing samples, then composition samples, walking
  the URLs round-robin with one index shared by all three;
- redirects never followed; compression not requested; the whole body read;
- a failure is a transport error or a status outside 200–399, tallied by reason, with transport
  errors cut to their first line and 160 characters;
- stops on the same three budgets: requests, seconds, and error rate.

## validate

`validate` is the opposite of the pass, on purpose. **It is a load test**: the one part of
`heat-load` that sends concurrent traffic, and never part of the measurement pass. Its job is not to
feed Heat’s model — load-test numbers would count queueing twice — but to **check** it. The model
said the site would complete so many requests per second at 50 simultaneous visitors, with a 95th
percentile of so many milliseconds; `validate` puts 50 visitors on the site and reports what actually
happened, next to what was predicted.

```bash
php craft heat/capacity --users=10,25,50,100 --think=5 --json > projection.json
heat-load validate --site https://staging.example.com --users 10,25,50,100 --think 5s --step 60s \
                   --paths /,/about,/news --projection projection.json
```

```
  users  requests  req/s    p50    p95    p99   errors  timeouts  predicted req/s  predicted p95  observed vs predicted
     10       118   1.97  182ms  240ms  301ms   0 (0%)         0             1.98          230ms                   99%
     25       291   4.85  190ms  262ms  340ms   0 (0%)         0             4.92          251ms                   99%
     50       502   8.36  410ms  1.21s  1.90s   0 (0%)         0             9.10          1.05s                   92%
    100       511   8.51  5.80s  9.40s 12.10s  31 (6%)         4            11.20      unbounded                   76%
```

### How the traffic is shaped

A **closed population**, like the model’s: N virtual visitors, each requesting a page, pausing for a
think time drawn from an exponential distribution with mean `--think`, and requesting the next. The
model assumes exactly this, so a disagreement between the two columns is about the site, not about
the shape of the traffic. Each population runs for `--step`; populations run in the order given.

Each virtual visitor has its own connections and cookie jar, as a real visitor would, and starts part
way through a pause rather than all at once, so the first second of a step is not a thundering herd.
Requests carry **no probe token**: they are ordinary, unmeasured visits. Redirects are not followed, so
give paths that answer directly.

Per step it reports completed requests, successful requests per second, p50/p95/p99 latency, errors
(and the error rate), and timeouts (30 seconds). Throughput and latency count **successful requests
only** — a fast 503 is not a page served, and counting it would make a site that is falling over look
quicker than one that is coping.

### Comparing with the projection

`--projection FILE` reads the JSON from `craft heat/capacity --json` or `php artisan heat:capacity --json`
(either the model’s own row shape — `users`, `throughput`, `p95Seconds` — or the Presenter shape —
`visitors`, `rps`, `p95Ms`; a saved run with a `projection` inside works too). For each population it
shows the predicted throughput and p95, interpolated linearly between the projection’s rows. Outside
the projection’s range it shows nothing rather than extrapolating, because past the ceiling a straight
line is wrong in exactly the region being checked: **project at the same populations you validate.**

Two things to keep in mind when reading the comparison:

- **Use the same think time.** If the projection assumed a different one, `validate` says so; the
  comparison is still printed, but it is not like for like.
- **The projection models a mix**, some of it signed-in visitors and editors. `validate` sends
  anonymous requests to the paths you give. Expect the site to do somewhat better than the projection
  — and treat it as a finding worth understanding if it does much worse.

### Safety

- `--users` is required, and any population above `--max-users` (default 500) is refused. The cap
  guards against a typo turning 50 into 5000; raise it when the larger number is meant.
- Before anything is sent, a warning naming the host and the peak population is printed to stderr,
  followed by a five-second countdown. `--yes` skips the countdown, not the warning.
- Ctrl-C stops at once — requests in flight are abandoned, not counted as errors — and prints what it
  has, with the last step marked partial.
- Run it against staging, or against production at a quiet hour with the owner’s agreement. Unlike the
  measurement pass, this one will be noticed.

### Output

The table goes to stdout. With `--json`, a JSON report goes to stdout instead and the table to stderr:

```json
{
  "heatLoad": "1.0.0", "site": "https://staging.example.com/", "paths": ["/"],
  "thinkSeconds": 5, "stepSeconds": 60, "startedAt": "2026-12-19T10:00:00Z", "interrupted": false,
  "projection": { "label": "Brochure site", "thinkSeconds": 5, "thinkMismatch": false },
  "steps": [
    { "users": 10, "durationSeconds": 60.2, "requests": 118, "succeeded": 118, "throughput": 1.96,
      "p50Ms": 182.1, "p95Ms": 240.3, "p99Ms": 301.0, "errors": 0, "errorRate": 0, "timeouts": 0,
      "failureReasons": {}, "interrupted": false,
      "predicted": { "throughput": 1.98, "p95Ms": 230.0, "interpolated": false } }
  ]
}
```

Percentiles are `null` when no request succeeded; `predicted` is `null` without a projection or outside
its range, and `predicted.p95Ms` is `null` where the model’s answer was unbounded.

Exit codes: `0` finished, `2` usage error, `4` no request got any response, `130` interrupted.

## Layout

```
cmd/heat-load/       the CLI: flags, exit codes, signals
internal/plan/       reading and checking a plan
internal/runner/     executing a plan; the JSON Lines results
internal/validate/   the closed-population load test and the projection comparison
internal/httpx/      shared HTTP pieces: failure reasons, timing trace
```
