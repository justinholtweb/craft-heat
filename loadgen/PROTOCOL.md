# heat-load protocol, version 1

This is the contract between Heat (PHP, in the Craft 5 plugin and the Craft 6 port) and `heat-load`
(Go). Heat writes a **plan**; `heat-load run` carries it out and writes **results** as JSON Lines;
Heat reads the results and turns them into a measurement run exactly as it would have if its own
PHP client had made the requests.

The division of labour is strict, and it is the reason the protocol is this shape. Everything that
*decides* stays in PHP: which pages are representative, how many samples are enough, the signed probe
tokens, the throwaway account, aggregation and the model. `heat-load` only executes. It never decodes
the metrics the site sends back, never chooses a URL, and never retries anything on its own initiative.
That keeps one implementation of every judgement, in one language, and lets the binary be dropped
onto any machine without it needing to know anything about Craft.

- [The plan](#the-plan)
- [Executing a plan](#executing-a-plan)
- [The results](#the-results)
- [Exit codes](#exit-codes)
- [Compatibility](#compatibility)

---

## The plan

A single JSON object. When Heat spawns `heat-load` on the same machine, the plan is written to the
process's **stdin** — never passed as an argument and never written to a temporary file, because it
holds probe tokens and a throwaway account's password, and both argv and `/tmp` are readable by other
users on many hosts. For remote use, `craft heat/measure/plan` (Craft 5) or
`php artisan heat:measure:plan` (Craft 6) writes it to a file with mode `0600`.

```json
{
  "version": 1,
  "id": "a1b2c3d4e5f6a7b8",
  "generator": "Heat 5.0.0 (Craft 5.8.1)",
  "createdAt": "2026-12-19T10:00:00Z",
  "expiresAt": "2026-12-19T10:15:00Z",
  "environment": "production",
  "probeHeader": "X-Heat-Probe",
  "metricsHeader": "X-Heat-Metrics",
  "tokens": { "timing": "<signed>", "composition": "<signed>" },
  "client": {
    "userAgent": "Heat/5.0 (+capacity measurement; heat-load)",
    "headers": { "Cache-Control": "no-store" },
    "timeoutSeconds": 30,
    "connectTimeoutSeconds": 10,
    "verifyTls": true,
    "followRedirects": false
  },
  "limits": { "maxRequests": 400, "maxRunSeconds": 120, "abortErrorRate": 0.25, "abortAfterRequests": 10 },
  "phases": [
    {
      "scenario": "floor",
      "urls": ["https://example.com/actions/users/session-info"],
      "headers": { "Accept": "application/json" },
      "warmup": 0, "timingSamples": 6, "compositionSamples": 3,
      "session": null
    },
    {
      "scenario": "anon-uncached",
      "urls": ["https://example.com/?heat=abc"],
      "headers": {},
      "warmup": 3, "timingSamples": 12, "compositionSamples": 6,
      "session": null
    },
    {
      "scenario": "user",
      "urls": ["https://example.com/"],
      "headers": {},
      "warmup": 3, "timingSamples": 12, "compositionSamples": 6,
      "session": {
        "csrf": {
          "url": "https://example.com/actions/users/session-info",
          "headers": { "Accept": "application/json" },
          "source": "json",
          "pointer": "/csrfTokenValue"
        },
        "login": {
          "url": "https://example.com/actions/users/login",
          "method": "POST",
          "headers": { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" },
          "form": { "loginName": "heat-probe-xyz", "password": "…", "CRAFT_CSRF_TOKEN": "{csrf}" }
        },
        "verify": {
          "url": "https://example.com/actions/users/session-info",
          "headers": { "Accept": "application/json" },
          "pointer": "/isGuest",
          "equals": false
        }
      }
    }
  ]
}
```

### Top-level fields

| field | type | required | meaning |
| --- | --- | --- | --- |
| `version` | integer | yes | Always `1` for this document. Any other value, or none, is refused (exit 3). |
| `id` | string | yes | Identifies the plan. Echoed in the `start` event so Heat can refuse results for a plan it did not issue. |
| `generator` | string | no | Who wrote the plan, for people reading it. Not interpreted. |
| `createdAt` | RFC 3339 time | no | When the plan was written. Not interpreted. |
| `expiresAt` | RFC 3339 time | yes | After this moment the plan is refused (exit 3). The tokens expire at the same time, so an expired plan could only produce unmeasured requests — which read exactly like a site served entirely from cache. |
| `environment` | string | no | The Craft environment the plan was made in, shown to whoever runs it. Not interpreted. |
| `probeHeader` | string | yes | Request header that carries the probe token. |
| `metricsHeader` | string | yes | Response header whose value is passed back as `metrics`. |
| `tokens.timing` | string | yes | Signed token for timing-mode requests (and for warmup requests). |
| `tokens.composition` | string | yes | Signed token for composition-mode requests. |
| `client` | object | yes | How requests are made; see below. |
| `limits` | object | yes | The pass's budget; see below. |
| `phases` | array | yes, non-empty | What to request, in order. |

### `client`

| field | type | default | meaning |
| --- | --- | --- | --- |
| `userAgent` | string | none | `User-Agent` on every request. |
| `headers` | object of strings | `{}` | Sent on every request, including session requests. |
| `timeoutSeconds` | number | `30` | Whole-request timeout, from sending to the last byte of the body. |
| `connectTimeoutSeconds` | number | `10` | Time allowed to connect, and separately to complete a TLS handshake. |
| `verifyTls` | boolean | `false` if absent | Whether certificates are checked. Heat always writes this explicitly; `false` is only ever the site owner's own choice in Heat's settings. |
| `followRedirects` | boolean | `false` | Must be `false`. A plan with `true` is refused (exit 3): a redirect is measured as itself, never followed, or the sample would describe a different page from the one it names. |

### `limits`

These mirror PHP's `Measure::outOfBudget()`.

| field | type | rule |
| --- | --- | --- |
| `maxRequests` | integer > 0 | Stop once this many requests have been made. Warmup and session requests count. |
| `maxRunSeconds` | number > 0 | Stop once this many seconds have passed since the `start` event. |
| `abortErrorRate` | number 0–1 | Stop when the share of failed requests is *above* this… |
| `abortAfterRequests` | integer ≥ 1 | …but only once at least this many requests have been made, so that one early failure cannot end a pass. |

### Phases

| field | type | meaning |
| --- | --- | --- |
| `scenario` | string | Heat's scenario key (the PHP `Presets` constants). Opaque to `heat-load`; echoed on every event the phase produces. |
| `urls` | array of absolute http(s) URLs, non-empty | Requested round-robin. |
| `headers` | object of strings | Added to this phase's requests, over `client.headers`. |
| `warmup` | integer ≥ 0 | Requests made first and reported with `"warmup": true`. Never samples, but they count toward `maxRequests`. |
| `timingSamples` | integer ≥ 0 | Requests in timing mode. |
| `compositionSamples` | integer ≥ 0 | Requests in composition mode, after the timing ones. |
| `session` | object or `null` | Sign a throwaway account in before the phase; see below. |

### `session`

Run before the phase, with a fresh cookie jar that the session steps and then all of the phase's
requests share. Phases without a session have no cookie jar at all, so an anonymous phase never
carries a cookie.

| field | meaning |
| --- | --- |
| `csrf.url`, `csrf.headers` | A GET that yields a CSRF token. |
| `csrf.source` | `"json"`: `csrf.pointer` is a JSON Pointer ([RFC 6901](https://www.rfc-editor.org/rfc/rfc6901)) into the response body, and the value there must be a non-empty string. `"cookie"`: `csrf.pointer` is the name of a cookie the response set (Laravel's `XSRF-TOKEN`), whose value is URL-decoded. A literal `+` stays a `+`. |
| `login.url`, `login.method` | The login request. `method` defaults to `POST`. |
| `login.headers` | Sent on the login request. `{csrf}` in any value is replaced with the token. |
| `login.form` | Sent as `application/x-www-form-urlencoded`. `{csrf}` in any value is replaced with the token. |
| `verify.url`, `verify.headers` | A GET made after logging in, asking the site who it thinks the client is. |
| `verify.pointer`, `verify.equals` | A JSON Pointer into the verify response and the JSON value expected there. Compared structurally: `false` matches `false`, `1` matches `1.0`. |

The account counts as signed in only if the csrf request returns 200 with a token, the login returns
**200**, and the verify request returns 200 with the expected value. Otherwise the phase is skipped
with a `skip` event and the pass moves on to the next phase. If the login itself does not return 200,
the verify request is not made — PHP never made it either.

Session requests carry no probe token, are reported as `session` events, and count toward
`maxRequests` and toward `requests` in the `end` event. They are **not** counted as failures, even
when they fail: a sign-in that does not work is reported once, as a skip, rather than as a run of
failed requests that would push the pass toward its error-rate abort.

---

## Executing a plan

1. Requests are made **one at a time**. Never two at once. One keep-alive connection may be reused.
2. Phases run in the order given.
3. Within a phase: the session (if any); then `warmup` requests; then `timingSamples` requests in
   timing mode; then `compositionSamples` in composition mode. A single index walks `urls`
   round-robin across all three, so with three URLs, two warmups and three timing samples the order
   is *a b | c a b*. This is what PHP's `Measure::sample()` does.
4. Headers, later ones winning: `client.headers`, then `User-Agent: client.userAgent`, then the
   request's own headers (`phase.headers`, or the session step's `headers`), then — on warmup and
   sample requests only — `probeHeader: tokens[mode]`. Warmup requests use the timing token. Nothing
   in the plan can displace the probe header.
5. Redirects are never followed. A 3xx is a response like any other, and is not a failure.
6. Response compression is not requested (no `Accept-Encoding`), as the PHP client did not request
   it. The whole body is read before a request is considered finished; `clientMs` runs to the last byte.
7. **A failure** is a transport error (nothing usable came back, including a body that stopped
   halfway) or a status outside 200–399. Failures on warmup and sample requests are tallied by
   reason: `"HTTP 503"` for a status, the error text for a transport error.
8. **Budgets** are checked before every request — warmup, sample and session — in this order:
   `requests ≥ maxRequests`, then `elapsed ≥ maxRunSeconds`, then
   `requests ≥ abortAfterRequests and failures ÷ requests > abortErrorRate`. The first that trips ends
   the whole pass: a `stop` event is written, then the `end` event. Later phases are not started.

   PHP checks only before measured samples, so its warmup and sign-in requests could run a few past
   the limit. Checking before every request makes the limit a limit; the result is the same or
   stricter, never looser.
9. **Interruption.** On SIGINT or SIGTERM the request in flight is abandoned (and not reported), no
   more are made, and the `end` event is written with the totals so far. There is no `stop` event:
   the three stop reasons are about the budget, and an interruption is not one of them.

### Error text

A transport error is reported as its cause, cut to the first line and to 160 characters, as PHP's
`Measure::describe()` does. Go's own prefix naming the method and URL is removed first — cache-busted
URLs differ on every request, and keeping the prefix would turn a hundred identical timeouts into a
hundred different reasons. A typical reason reads `dial tcp: lookup example.test: no such host` or
`context deadline exceeded (Client.Timeout exceeded while awaiting headers)`.

---

## The results

JSON Lines on **stdout**: one JSON object per line, UTF-8, `\n`-terminated, written and flushed as
each thing happens. stdout carries nothing else; anything meant for a person goes to stderr, and only
when stderr is a terminal. (When Heat spawns the binary it keeps stderr as the failure message, and a
page of progress would bury the one line that matters.)

Every line has a `type`. Fields that can be empty are present with `null`, never omitted.

### `start` — always first

```json
{"type":"start","planId":"a1b2c3d4e5f6a7b8","heatLoad":"1.0.0","startedAt":"2026-12-19T10:00:03Z"}
```

| field | meaning |
| --- | --- |
| `planId` | The plan's `id`. |
| `heatLoad` | The binary's version. Heat records the client as `heat-load <version>`. |
| `startedAt` | RFC 3339, UTC, whole seconds. `maxRunSeconds` counts from here. |

### `session` — one per session request

```json
{"type":"session","scenario":"user","step":"login","status":200,"clientMs":41.2,"error":null}
```

| field | meaning |
| --- | --- |
| `scenario` | The phase's scenario. |
| `step` | `"csrf"`, `"login"` or `"verify"`. |
| `status` | HTTP status, or `null` on a transport error. |
| `clientMs` | Client-side time, to the microsecond. |
| `error` | Transport error text (see above), or `null`. |

### `sample` — one per warmup or sample request

```json
{"type":"sample","scenario":"anon-uncached","mode":"timing","url":"https://example.com/?heat=abc","status":200,
 "clientMs":182.4,"metrics":"eyJ3YWxsTXMiOjE3NS4xLC4uLn0=","warmup":false,"error":null,
 "trace":{"dnsMs":0,"connectMs":0,"tlsMs":0,"ttfbMs":176.0,"reused":true}}
```

| field | meaning |
| --- | --- |
| `scenario` | The phase's scenario. |
| `mode` | `"timing"` or `"composition"`. Warmups are `"timing"`. |
| `url` | Exactly the URL from the plan. |
| `status` | HTTP status, or `null` on a transport error. |
| `clientMs` | What the client saw, including the network. A sanity check, not the measurement. |
| `metrics` | The raw value of `metricsHeader`, untouched, or `null` when the response did not have one. `heat-load` never decodes it. PHP base64-decodes and parses it through `Measurement::fromResponse()`, the same path the PHP client uses — so a missing header still means what it always has: PHP never ran, and something in front answered. |
| `warmup` | `true` for warmup requests, which Heat must not count as samples. |
| `error` | Transport error text, or `null`. A 503 is not an error here — it has a status — but it is a failure in the tally. |
| `trace` | Where the client's time went, or `null` if no connection was ever obtained. `dnsMs`, `connectMs` and `tlsMs` are `0` for phases that did not happen (all three on a reused connection). `ttfbMs` is from the start of the request to the first response byte. `reused` says whether a kept-alive connection was used. |

### `skip` — a phase did not run

```json
{"type":"skip","scenario":"user","reason":"the throwaway account could not sign in (login returned 403)"}
```

`reason` is a short lower-case clause for Heat to put into its own sentence. Its forms:

- `the throwaway account could not sign in (login returned <status>)` — the login did not return 200,
  or it did and the verify check failed (the status is then 200).
- `the throwaway account could not sign in (login failed: <error>)` — the login request itself failed.
- `could not get a CSRF token to sign the throwaway account in (<detail>)` — the csrf request failed or
  had no token where the plan said it would be.

### `stop` — the budget ran out

```json
{"type":"stop","reason":"maxRequests","message":"Stopped at the 400-request limit; some scenarios have fewer samples than asked for."}
```

`reason` is exactly one of `maxRequests`, `maxRunSeconds`, `errorRate`. `message` is the sentence
PHP's `Measure::outOfBudget()` would have added to the run's notes; for `errorRate` it ends with the
failure tally (`What went wrong: HTTP 503 (×7).`). At most one `stop` is written, and only `end`
follows it.

### `end` — always last

```json
{"type":"end","requests":63,"failures":2,"failureReasons":{"HTTP 503":2},"durationSeconds":21.4}
```

| field | meaning |
| --- | --- |
| `requests` | Every request made: session, warmup and sample. Equals the number of `session` plus `sample` events. |
| `failures` | Failed warmup and sample requests. |
| `failureReasons` | The tally of those failures by reason. `{}` when there were none. |
| `durationSeconds` | From `start`, to the millisecond. |

A stream with a `start` and no `end` was cut off — the process was killed. Everything before the cut
is still valid.

---

## Exit codes

| code | meaning | stdout |
| --- | --- | --- |
| `0` | The plan ran, to the end or until a budget stopped it. A pass full of 503s still exits 0: the results say so. | complete stream |
| `1` | The results could not be written (closed pipe, full disk). | partial |
| `2` | Usage error: unknown command or flag, a `--plan` or `--out` file that cannot be opened. | empty |
| `3` | The plan was refused: not JSON, unknown or missing `version`, expired, or invalid. The reason is on stderr. | empty |
| `4` | The site could not be reached at all: requests were made and not one got any HTTP response. | complete stream |
| `130` | Interrupted by SIGINT or SIGTERM. | complete stream, cut short |

`validate` uses `0`, `2`, `4` and `130` with the same meanings (`2` also covers an unreadable
projection file).

---

## Compatibility

- Within version 1, new **optional** plan fields may be added; `heat-load` ignores fields it does not
  know. Anything that changes what a request is, or how results must be read, is a new `version`.
- Within version 1, new event types and new fields on existing events may be added. Readers must
  ignore what they do not recognise.
- `heat-load version` prints `heat-load <version>` on one line, for Heat to check that the binary is
  present and runnable.
