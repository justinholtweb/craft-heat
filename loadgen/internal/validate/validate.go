// Package validate checks Heat's prediction against the real thing.
//
// It is the one part of heat-load that sends concurrent traffic, and it is never part of the
// measurement pass. The pass measures what one request costs with nothing else in the way and lets
// the model do the extrapolating; feeding load-test numbers back into it would count queueing twice.
// Validate goes the other way. It takes the model's prediction as given, puts a real population of
// visitors on the site, and reports whether the site did what the model said it would — so that the
// prediction is something that can be checked, not just believed.
//
// The population is closed, like the model's: N virtual visitors, each requesting a page, reading it
// for a while, and requesting another. Reading time is exponentially distributed around --think,
// which is what the model assumes, so a disagreement between the two is about the site and not about
// the shape of the traffic.
package validate

import (
	"context"
	"fmt"
	"io"
	"math"
	"math/rand/v2"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"sort"
	"sync"
	"sync/atomic"
	"time"

	"github.com/justinholtweb/craft-heat/loadgen/internal/httpx"
)

// Config is one validate run.
type Config struct {
	Site  *url.URL
	Paths []string
	// Users is the population ladder, run in the order given.
	Users []int
	// Think is the mean pause between one page and the next.
	Think time.Duration
	// Step is how long each population runs.
	Step time.Duration
	// Timeout is how long one request may take before it counts as a timeout.
	Timeout time.Duration
	// ConnectTimeout bounds establishing a connection.
	ConnectTimeout time.Duration
	UserAgent      string
	Projection     *Projection
	// Log receives a line per step as it finishes. Nil means silent.
	Log io.Writer
	// Version is heat-load's own version, for the report.
	Version string
}

// Report is everything a validate run found.
type Report struct {
	HeatLoad     string   `json:"heatLoad"`
	Site         string   `json:"site"`
	Paths        []string `json:"paths"`
	ThinkSeconds float64  `json:"thinkSeconds"`
	StepSeconds  float64  `json:"stepSeconds"`
	StartedAt    string   `json:"startedAt"`
	Interrupted  bool     `json:"interrupted"`
	// Projection describes the file compared against, or is null when there was none.
	Projection *ProjectionInfo `json:"projection"`
	Steps      []Step          `json:"steps"`
}

// ProjectionInfo is what the report says about the projection it compared against.
type ProjectionInfo struct {
	Label        string   `json:"label"`
	ThinkSeconds *float64 `json:"thinkSeconds"`
	// ThinkMismatch is true when the projection assumed a different think time from the one used
	// here. The comparison is still printed, but it is not like for like.
	ThinkMismatch bool `json:"thinkMismatch"`
}

// Step is one population size's results.
//
// Throughput and latency are for requests that succeeded. A fast 503 is not a page served, and
// counting it would make a site that is falling over look quicker than one that is coping.
type Step struct {
	Users           int     `json:"users"`
	DurationSeconds float64 `json:"durationSeconds"`
	// Requests is every request that finished, successful or not.
	Requests  int `json:"requests"`
	Succeeded int `json:"succeeded"`
	// Throughput is successful requests per second.
	Throughput     float64        `json:"throughput"`
	P50Ms          *float64       `json:"p50Ms"`
	P95Ms          *float64       `json:"p95Ms"`
	P99Ms          *float64       `json:"p99Ms"`
	Errors         int            `json:"errors"`
	ErrorRate      float64        `json:"errorRate"`
	Timeouts       int            `json:"timeouts"`
	FailureReasons map[string]int `json:"failureReasons"`
	Interrupted    bool           `json:"interrupted"`
	// Predicted is the projection's answer for this population, or null.
	Predicted *Prediction `json:"predicted"`

	responses int
}

// Responses reports whether any request in the run got an HTTP response at all.
func (r Report) Responses() bool {
	for _, s := range r.Steps {
		if s.responses > 0 {
			return true
		}
	}

	return false
}

// Run works through the population ladder. Cancelling ctx stops it at once; the report then holds
// every finished step and the partial one, marked as interrupted.
func Run(ctx context.Context, cfg Config) Report {
	log := cfg.Log
	if log == nil {
		log = io.Discard
	}

	report := Report{
		HeatLoad:     cfg.Version,
		Site:         cfg.Site.String(),
		Paths:        cfg.Paths,
		ThinkSeconds: cfg.Think.Seconds(),
		StepSeconds:  cfg.Step.Seconds(),
		StartedAt:    time.Now().UTC().Format(time.RFC3339),
		Steps:        []Step{},
	}

	if cfg.Projection != nil {
		info := &ProjectionInfo{Label: cfg.Projection.Label, ThinkSeconds: cfg.Projection.ThinkSeconds}

		if info.ThinkSeconds != nil && math.Abs(*info.ThinkSeconds-cfg.Think.Seconds()) > 0.01*math.Max(1, *info.ThinkSeconds) {
			info.ThinkMismatch = true
		}

		report.Projection = info
	}

	targets := make([]string, len(cfg.Paths))
	for i, p := range cfg.Paths {
		targets[i] = resolve(cfg.Site, p)
	}

	for _, users := range cfg.Users {
		fmt.Fprintf(log, "%d virtual visitors for %s…\n", users, cfg.Step)

		step := runStep(ctx, cfg, users, targets)

		if cfg.Projection != nil {
			step.Predicted = cfg.Projection.At(users)
		}

		report.Steps = append(report.Steps, step)

		fmt.Fprintf(log, "  %d requests, %.2f req/s, %d error(s)\n", step.Requests, step.Throughput, step.Errors)

		if step.Interrupted {
			report.Interrupted = true

			break
		}
	}

	return report
}

func resolve(site *url.URL, path string) string {
	ref, err := url.Parse(path)
	if err != nil {
		return site.String()
	}

	return site.ResolveReference(ref).String()
}

// outcome is one finished request.
type outcome struct {
	ms      float64
	ok      bool
	timeout bool
	reason  string
	// responded is false for a transport error, where nothing came back at all.
	responded bool
}

// runStep holds a population of the given size on the site for cfg.Step.
func runStep(ctx context.Context, cfg Config, users int, targets []string) Step {
	// Two clocks. The step's deadline stops anyone *starting* a request; the outer context, which is
	// only ever cancelled by Ctrl-C, is what in-flight requests run under. A request that is mid-way
	// when the step ends is allowed to finish and is counted, rather than cut off and recorded as an
	// error the site never made.
	stepCtx, cancel := context.WithTimeout(ctx, cfg.Step)
	defer cancel()

	var (
		mu       sync.Mutex
		outcomes []outcome
		wg       sync.WaitGroup
		next     atomic.Uint64
	)

	started := time.Now()

	for range users {
		wg.Add(1)

		go func() {
			defer wg.Done()

			visitor(ctx, stepCtx, cfg, func() string {
				return targets[int(next.Add(1)-1)%len(targets)]
			}, func(o outcome) {
				mu.Lock()
				outcomes = append(outcomes, o)
				mu.Unlock()
			})
		}()
	}

	wg.Wait()

	return summarise(users, time.Since(started), outcomes, ctx.Err() != nil)
}

// visitor is one simulated person.
func visitor(ctx, stepCtx context.Context, cfg Config, nextURL func() string, record func(outcome)) {
	// Each visitor has its own connections and its own cookies, as a real one would. Sharing a
	// connection pool across the population would be a nicer number and a less honest one.
	transport := &http.Transport{
		Proxy:               http.ProxyFromEnvironment,
		DialContext:         httpx.Dialer(cfg.ConnectTimeout).DialContext,
		TLSHandshakeTimeout: cfg.ConnectTimeout,
		ForceAttemptHTTP2:   true,
		MaxIdleConnsPerHost: 1,
		IdleConnTimeout:     90 * time.Second,
	}
	defer transport.CloseIdleConnections()

	jar, _ := cookiejar.New(nil)
	client := &http.Client{Transport: transport, Jar: jar, Timeout: cfg.Timeout, CheckRedirect: httpx.NoRedirects}

	// Everybody starts mid-read rather than all at once. A population that fires its first N
	// requests in the same millisecond measures a thundering herd, not N people; because the
	// exponential distribution has no memory, starting each visitor part-way through a pause is
	// exactly the steady state.
	if !pause(stepCtx, cfg.Think) {
		return
	}

	for stepCtx.Err() == nil {
		o, cancelled := fetch(ctx, client, cfg.UserAgent, nextURL())
		if cancelled {
			return
		}

		record(o)

		if !pause(stepCtx, cfg.Think) {
			return
		}
	}
}

// pause waits an exponentially distributed time with the given mean. It returns false if the step
// ended first.
func pause(ctx context.Context, mean time.Duration) bool {
	if mean <= 0 {
		return ctx.Err() == nil
	}

	timer := time.NewTimer(time.Duration(rand.ExpFloat64() * float64(mean)))
	defer timer.Stop()

	select {
	case <-ctx.Done():
		return false
	case <-timer.C:
		return true
	}
}

func fetch(ctx context.Context, client *http.Client, userAgent, target string) (outcome, bool) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, target, nil)
	if err != nil {
		return outcome{reason: httpx.Describe(err)}, false
	}

	// No probe token: these are meant to be ordinary visitors, unmeasured, costing what a visitor
	// costs. A measured request pays for its own instrumentation.
	req.Header.Set("User-Agent", userAgent)
	req.Header.Set("Accept", "text/html,application/xhtml+xml,*/*;q=0.8")

	started := time.Now()

	res, err := client.Do(req)
	if err == nil {
		_, err = io.Copy(io.Discard, res.Body)
		res.Body.Close()
	}

	ms := httpx.Ms(time.Since(started))

	if ctx.Err() != nil {
		return outcome{}, true
	}

	if err != nil {
		return outcome{ms: ms, timeout: httpx.IsTimeout(err), reason: httpx.Describe(err), responded: res != nil}, false
	}

	if res.StatusCode < 200 || res.StatusCode >= 400 {
		return outcome{ms: ms, reason: fmt.Sprintf("HTTP %d", res.StatusCode), responded: true}, false
	}

	return outcome{ms: ms, ok: true, responded: true}, false
}

func summarise(users int, elapsed time.Duration, outcomes []outcome, interrupted bool) Step {
	step := Step{
		Users:           users,
		DurationSeconds: round(elapsed.Seconds(), 3),
		Requests:        len(outcomes),
		FailureReasons:  map[string]int{},
		Interrupted:     interrupted,
	}

	var latencies []float64

	for _, o := range outcomes {
		if o.responded {
			step.responses++
		}

		if o.ok {
			latencies = append(latencies, o.ms)

			continue
		}

		step.Errors++
		step.FailureReasons[o.reason]++

		if o.timeout {
			step.Timeouts++
		}
	}

	step.Succeeded = len(latencies)

	if elapsed > 0 {
		step.Throughput = round(float64(step.Succeeded)/elapsed.Seconds(), 3)
	}

	if step.Requests > 0 {
		step.ErrorRate = round(float64(step.Errors)/float64(step.Requests), 4)
	}

	sort.Float64s(latencies)
	step.P50Ms = percentile(latencies, 0.50)
	step.P95Ms = percentile(latencies, 0.95)
	step.P99Ms = percentile(latencies, 0.99)

	return step
}

// percentile is the nearest-rank percentile of sorted values, or nil when there are none.
func percentile(sorted []float64, p float64) *float64 {
	if len(sorted) == 0 {
		return nil
	}

	rank := int(math.Ceil(p*float64(len(sorted)))) - 1
	rank = max(0, min(rank, len(sorted)-1))
	v := sorted[rank]

	return &v
}

func round(v float64, places int) float64 {
	scale := math.Pow(10, float64(places))

	return math.Round(v*scale) / scale
}
