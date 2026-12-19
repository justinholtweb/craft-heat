package validate

import (
	"bytes"
	"context"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func config(t *testing.T, site string, users ...int) Config {
	t.Helper()

	u, err := url.Parse(site)
	if err != nil {
		t.Fatal(err)
	}

	return Config{
		Site:           u,
		Paths:          []string{"/", "/about"},
		Users:          users,
		Think:          5 * time.Millisecond,
		Step:           250 * time.Millisecond,
		Timeout:        2 * time.Second,
		ConnectTimeout: time.Second,
		UserAgent:      "heat-load test",
		Version:        "test",
	}
}

func TestClosedLoop(t *testing.T) {
	var inFlight, peak, total atomic.Int64
	var probed atomic.Bool

	srv := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) {
		total.Add(1)

		if r.Header.Get("X-Heat-Probe") != "" {
			probed.Store(true)
		}

		n := inFlight.Add(1)
		defer inFlight.Add(-1)

		for {
			p := peak.Load()
			if n <= p || peak.CompareAndSwap(p, n) {
				break
			}
		}

		time.Sleep(10 * time.Millisecond)
	}))
	defer srv.Close()

	report := Run(context.Background(), config(t, srv.URL, 1, 3))

	if len(report.Steps) != 2 || report.Interrupted {
		t.Fatalf("want two complete steps, got %+v", report)
	}

	for _, s := range report.Steps {
		if s.Requests == 0 || s.Succeeded != s.Requests || s.Throughput <= 0 || s.P50Ms == nil || s.P95Ms == nil || s.P99Ms == nil {
			t.Errorf("step %d: %+v", s.Users, s)
		}

		if *s.P50Ms > *s.P95Ms || *s.P95Ms > *s.P99Ms {
			t.Errorf("step %d: percentiles out of order", s.Users)
		}

		if s.DurationSeconds < 0.25 {
			t.Errorf("step %d ended early: %.3fs", s.Users, s.DurationSeconds)
		}
	}

	// A closed population never has more requests in flight than it has visitors.
	if peak.Load() > 3 {
		t.Errorf("peak concurrency %d exceeds the largest population", peak.Load())
	}

	// With ~15ms per cycle, three visitors must get through clearly more than one does.
	if report.Steps[1].Requests <= report.Steps[0].Requests {
		t.Errorf("3 users completed %d requests, 1 user %d", report.Steps[1].Requests, report.Steps[0].Requests)
	}

	if probed.Load() {
		t.Errorf("validate requests must not carry a probe token")
	}

	if int64(report.Steps[0].Requests+report.Steps[1].Requests) != total.Load() {
		t.Errorf("every request the site saw should be reported: site %d, report %d+%d", total.Load(), report.Steps[0].Requests, report.Steps[1].Requests)
	}

	if !report.Responses() {
		t.Errorf("Responses() = false")
	}
}

func TestErrorsAndTimeouts(t *testing.T) {
	cases := []struct {
		name         string
		handler      http.HandlerFunc
		timeout      time.Duration
		wantReason   string
		wantTimeouts bool
	}{
		{
			name:       "server errors",
			handler:    func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusServiceUnavailable) },
			timeout:    time.Second,
			wantReason: "HTTP 503",
		},
		{
			name:         "timeouts",
			handler:      func(http.ResponseWriter, *http.Request) { time.Sleep(150 * time.Millisecond) },
			timeout:      30 * time.Millisecond,
			wantTimeouts: true,
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(tc.handler)
			defer srv.Close()

			cfg := config(t, srv.URL, 2)
			cfg.Step = 150 * time.Millisecond
			cfg.Timeout = tc.timeout

			s := Run(context.Background(), cfg).Steps[0]

			if s.Errors == 0 || s.Errors != s.Requests || s.ErrorRate != 1 || s.Succeeded != 0 || s.Throughput != 0 {
				t.Fatalf("want every request to fail: %+v", s)
			}

			if s.P95Ms != nil {
				t.Errorf("failures must not count toward latency")
			}

			if tc.wantReason != "" && s.FailureReasons[tc.wantReason] != s.Errors {
				t.Errorf("failureReasons = %v", s.FailureReasons)
			}

			if tc.wantTimeouts != (s.Timeouts == s.Errors) {
				t.Errorf("timeouts = %d of %d errors", s.Timeouts, s.Errors)
			}
		})
	}
}

func TestInterrupt(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())

	var hits atomic.Int64

	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {
		if hits.Add(1) == 5 {
			cancel()
		}
	}))
	defer srv.Close()

	cfg := config(t, srv.URL, 2, 4, 8)
	cfg.Step = 5 * time.Second

	started := time.Now()
	report := Run(ctx, cfg)

	if time.Since(started) > 2*time.Second {
		t.Errorf("Ctrl-C took %s to stop", time.Since(started))
	}

	if !report.Interrupted || len(report.Steps) != 1 || !report.Steps[0].Interrupted {
		t.Fatalf("want one partial step, got %+v", report)
	}

	if report.Steps[0].Errors != 0 {
		t.Errorf("requests cut off by Ctrl-C are not errors the site made: %+v", report.Steps[0])
	}
}

func TestReportTable(t *testing.T) {
	p, err := ParseProjection([]byte(craft5Projection))
	if err != nil {
		t.Fatal(err)
	}

	cfg := config(t, "https://example.com", 10, 25, 200)
	cfg.Projection = p
	cfg.Think = 2 * time.Second

	ms := func(v float64) *float64 { return &v }

	report := Report{
		Site: "https://example.com/", Paths: []string{"/"}, ThinkSeconds: 2, StepSeconds: 60,
		Projection: &ProjectionInfo{Label: "Brochure", ThinkSeconds: p.ThinkSeconds, ThinkMismatch: true},
		Steps: []Step{
			{Users: 10, Requests: 100, Succeeded: 100, Throughput: 1.9, P50Ms: ms(120), P95Ms: ms(240), P99Ms: ms(1500), Predicted: p.At(10)},
			{Users: 200, Requests: 10, Succeeded: 5, Errors: 5, ErrorRate: 0.5, Throughput: 0.1, P50Ms: ms(1), P95Ms: ms(2), P99Ms: ms(3), Predicted: p.At(200), Interrupted: true},
		},
		Interrupted: true,
	}

	var out bytes.Buffer
	WriteTable(&out, report)
	text := out.String()

	for _, want := range []string{"predicted req/s", "outside projection", "240ms", "1.50s", "5 (50%)", "200 (partial)", "“Brochure”", "not like for like", "Interrupted"} {
		if !strings.Contains(text, want) {
			t.Errorf("table missing %q:\n%s", want, text)
		}
	}

	var warn bytes.Buffer
	Warn(&warn, cfg)

	if !strings.Contains(warn.String(), "example.com") || !strings.Contains(warn.String(), "up to 200 simultaneous") {
		t.Errorf("warning must name the host and the peak: %s", warn.String())
	}
}

func TestCountdownCancelled(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	cancel()

	var out bytes.Buffer
	if Countdown(ctx, &out, 5) {
		t.Fatal("a cancelled countdown must not start the run")
	}

	if !strings.Contains(out.String(), "Nothing was sent") {
		t.Errorf("countdown output: %q", out.String())
	}
}

func TestPercentile(t *testing.T) {
	values := []float64{1, 2, 3, 4, 5, 6, 7, 8, 9, 10}

	cases := []struct {
		p    float64
		want float64
	}{{0.5, 5}, {0.95, 10}, {0.99, 10}, {0.1, 1}}

	for _, tc := range cases {
		if got := percentile(values, tc.p); got == nil || *got != tc.want {
			t.Errorf("p%.0f = %v, want %v", tc.p*100, got, tc.want)
		}
	}

	if percentile(nil, 0.5) != nil {
		t.Errorf("no values, no percentile")
	}
}
