package runner

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/justinholtweb/craft-heat/loadgen/internal/plan"
)

// seen is what the fake site observed, in order.
type seen struct {
	mu       sync.Mutex
	requests []*http.Request
	forms    []map[string]string
}

func (s *seen) add(r *http.Request) {
	s.mu.Lock()
	defer s.mu.Unlock()

	form := map[string]string{}
	if r.Method == http.MethodPost {
		_ = r.ParseForm()
		for k := range r.PostForm {
			form[k] = r.PostForm.Get(k)
		}
	}

	s.requests = append(s.requests, r)
	s.forms = append(s.forms, form)
}

func (s *seen) paths() []string {
	s.mu.Lock()
	defer s.mu.Unlock()

	out := make([]string, len(s.requests))
	for i, r := range s.requests {
		out[i] = r.URL.Path
	}

	return out
}

// newPlan returns a minimal valid plan with the given phases.
func newPlan(phases ...plan.Phase) *plan.Plan {
	p := &plan.Plan{
		Version:       1,
		ID:            "test-plan",
		ExpiresAt:     time.Now().Add(time.Hour),
		ProbeHeader:   "X-Heat-Probe",
		MetricsHeader: "X-Heat-Metrics",
		Tokens:        plan.Tokens{Timing: "timing-token", Composition: "composition-token"},
		Client: plan.Client{
			UserAgent:             "Heat/5.0 (+capacity measurement; heat-load)",
			Headers:               map[string]string{"Cache-Control": "no-store"},
			TimeoutSeconds:        5,
			ConnectTimeoutSeconds: 2,
			VerifyTLS:             true,
		},
		Limits: plan.Limits{MaxRequests: 400, MaxRunSeconds: 60, AbortErrorRate: 0.25, AbortAfterRequests: 10},
		Phases: phases,
	}

	if err := p.Validate(time.Now()); err != nil {
		panic(err)
	}

	return p
}

// event is a decoded results line; only the fields tests look at.
type event struct {
	Type           string          `json:"type"`
	Scenario       string          `json:"scenario"`
	Step           string          `json:"step"`
	Mode           string          `json:"mode"`
	URL            string          `json:"url"`
	Status         *int            `json:"status"`
	Metrics        *string         `json:"metrics"`
	Warmup         bool            `json:"warmup"`
	Error          *string         `json:"error"`
	Reason         string          `json:"reason"`
	Message        string          `json:"message"`
	Requests       int             `json:"requests"`
	Failures       int             `json:"failures"`
	FailureReasons map[string]int  `json:"failureReasons"`
	Trace          json.RawMessage `json:"trace"`
	PlanID         string          `json:"planId"`
	HeatLoad       string          `json:"heatLoad"`
}

func run(t *testing.T, p *plan.Plan) ([]event, Result) {
	t.Helper()

	var out bytes.Buffer

	result, err := Run(context.Background(), p, Options{Version: "test", Out: &out})
	if err != nil {
		t.Fatal(err)
	}

	var events []event

	sc := bufio.NewScanner(&out)
	for sc.Scan() {
		var e event
		if err := json.Unmarshal(sc.Bytes(), &e); err != nil {
			t.Fatalf("line is not JSON: %q: %v", sc.Text(), err)
		}

		events = append(events, e)
	}

	if len(events) < 2 || events[0].Type != "start" || events[len(events)-1].Type != "end" {
		t.Fatalf("stream must open with start and close with end: %+v", events)
	}

	return events, result
}

func ofType(events []event, typ string) []event {
	var out []event

	for _, e := range events {
		if e.Type == typ {
			out = append(out, e)
		}
	}

	return out
}

func TestRoundRobinAndWarmup(t *testing.T) {
	var site seen

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		site.add(r)
	}))
	defer srv.Close()

	cases := []struct {
		name                        string
		urls                        []string
		warmup, timing, composition int
		wantPaths                   []string
		wantModes                   []string
		wantWarmups                 int
		wantTokens                  []string
	}{
		{
			name: "one index shared across warmup and both modes",
			urls: []string{"/a", "/b", "/c"}, warmup: 2, timing: 3, composition: 2,
			wantPaths:   []string{"/a", "/b", "/c", "/a", "/b", "/c", "/a"},
			wantModes:   []string{"timing", "timing", "timing", "timing", "timing", "composition", "composition"},
			wantWarmups: 2,
			wantTokens:  []string{"timing-token", "timing-token", "timing-token", "timing-token", "timing-token", "composition-token", "composition-token"},
		},
		{
			name: "no warmup",
			urls: []string{"/x", "/y"}, warmup: 0, timing: 1, composition: 2,
			wantPaths:  []string{"/x", "/y", "/x"},
			wantModes:  []string{"timing", "composition", "composition"},
			wantTokens: []string{"timing-token", "composition-token", "composition-token"},
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			site = seen{}

			urls := make([]string, len(tc.urls))
			for i, u := range tc.urls {
				urls[i] = srv.URL + u
			}

			events, result := run(t, newPlan(plan.Phase{
				Scenario: "anon-uncached", URLs: urls, Headers: map[string]string{"Accept": "text/html"},
				Warmup: tc.warmup, TimingSamples: tc.timing, CompositionSamples: tc.composition,
			}))

			if got := strings.Join(site.paths(), ","); got != strings.Join(tc.wantPaths, ",") {
				t.Errorf("paths = %s, want %s", got, strings.Join(tc.wantPaths, ","))
			}

			samples := ofType(events, "sample")
			if len(samples) != len(tc.wantPaths) {
				t.Fatalf("got %d samples, want %d", len(samples), len(tc.wantPaths))
			}

			warmups := 0
			for i, s := range samples {
				if s.Mode != tc.wantModes[i] {
					t.Errorf("sample %d mode = %s, want %s", i, s.Mode, tc.wantModes[i])
				}

				if s.Warmup {
					warmups++
					if i >= tc.wantWarmups {
						t.Errorf("sample %d marked warmup after the warmup ended", i)
					}
				}

				if got := site.requests[i].Header.Get("X-Heat-Probe"); got != tc.wantTokens[i] {
					t.Errorf("request %d token = %q, want %q", i, got, tc.wantTokens[i])
				}

				if len(s.Trace) == 0 || string(s.Trace) == "null" {
					t.Errorf("sample %d has no trace", i)
				}
			}

			if warmups != tc.wantWarmups {
				t.Errorf("warmups = %d, want %d", warmups, tc.wantWarmups)
			}

			end := events[len(events)-1]
			if end.Requests != len(tc.wantPaths) || result.Requests != len(tc.wantPaths) {
				t.Errorf("warmups must count toward requests: end.requests = %d, want %d", end.Requests, len(tc.wantPaths))
			}

			r := site.requests[0]
			if r.Header.Get("User-Agent") != "Heat/5.0 (+capacity measurement; heat-load)" ||
				r.Header.Get("Cache-Control") != "no-store" || r.Header.Get("Accept") != "text/html" {
				t.Errorf("client and phase headers not sent: %v", r.Header)
			}
		})
	}
}

func TestProbeHeaderCannotBeOverridden(t *testing.T) {
	var site seen

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { site.add(r) }))
	defer srv.Close()

	run(t, newPlan(plan.Phase{
		Scenario: "floor", URLs: []string{srv.URL}, TimingSamples: 1,
		Headers: map[string]string{"x-heat-probe": "forged"},
	}))

	if got := site.requests[0].Header.Get("X-Heat-Probe"); got != "timing-token" {
		t.Errorf("probe header = %q, want the plan's token", got)
	}
}

func TestBudgets(t *testing.T) {
	cases := []struct {
		name        string
		handler     http.HandlerFunc
		limits      plan.Limits
		samples     int
		wantReason  string
		wantSamples int
		wantMessage string
		wantReasons map[string]int
	}{
		{
			name:        "request limit",
			handler:     func(http.ResponseWriter, *http.Request) {},
			limits:      plan.Limits{MaxRequests: 4, MaxRunSeconds: 60, AbortErrorRate: 0.25, AbortAfterRequests: 10},
			samples:     10,
			wantReason:  StopMaxRequests,
			wantSamples: 4,
			wantMessage: "Stopped at the 4-request limit",
		},
		{
			name:        "time budget",
			handler:     func(http.ResponseWriter, *http.Request) { time.Sleep(40 * time.Millisecond) },
			limits:      plan.Limits{MaxRequests: 400, MaxRunSeconds: 0.15, AbortErrorRate: 0.25, AbortAfterRequests: 10},
			samples:     50,
			wantReason:  StopMaxRunSeconds,
			wantSamples: -1, // somewhere between 3 and 5, depending on the machine
			wantMessage: "Stopped at the 0.15-second time budget",
		},
		{
			name:        "error rate",
			handler:     func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusServiceUnavailable) },
			limits:      plan.Limits{MaxRequests: 400, MaxRunSeconds: 60, AbortErrorRate: 0.5, AbortAfterRequests: 3},
			samples:     10,
			wantReason:  StopErrorRate,
			wantSamples: 3,
			wantMessage: "Stopped: 3 of 3 requests failed, past the 50% abort threshold. Nothing measured after that point would describe the site. What went wrong: HTTP 503 (×3).",
			wantReasons: map[string]int{"HTTP 503": 3},
		},
		{
			name:        "error rate not checked before abortAfterRequests",
			handler:     func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusInternalServerError) },
			limits:      plan.Limits{MaxRequests: 400, MaxRunSeconds: 60, AbortErrorRate: 0.25, AbortAfterRequests: 10},
			samples:     5,
			wantReason:  "",
			wantSamples: 8, // five here, then the second phase's warmup and two samples
			wantReasons: map[string]int{"HTTP 500": 8},
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(tc.handler)
			defer srv.Close()

			p := newPlan(
				plan.Phase{Scenario: "floor", URLs: []string{srv.URL}, TimingSamples: tc.samples},
				plan.Phase{Scenario: "anon-cached", URLs: []string{srv.URL}, Warmup: 1, TimingSamples: 2},
			)
			p.Limits = tc.limits

			events, result := run(t, p)
			samples := ofType(events, "sample")
			stops := ofType(events, "stop")

			if tc.wantReason == "" {
				if len(stops) != 0 {
					t.Fatalf("unexpected stop: %+v", stops)
				}
			} else {
				if len(stops) != 1 || stops[0].Reason != tc.wantReason || result.StopReason != tc.wantReason {
					t.Fatalf("stops = %+v, want one %s", stops, tc.wantReason)
				}

				if !strings.HasPrefix(stops[0].Message, tc.wantMessage) {
					t.Errorf("message = %q, want prefix %q", stops[0].Message, tc.wantMessage)
				}

				// The stop is the last thing before end: the next phase is never started.
				if events[len(events)-2].Type != "stop" {
					t.Errorf("stop must be followed only by end")
				}

				for _, s := range samples {
					if s.Scenario != "floor" {
						t.Errorf("a phase after the stop ran: %+v", s)
					}
				}
			}

			if tc.wantSamples >= 0 && len(samples) != tc.wantSamples {
				t.Errorf("samples = %d, want %d", len(samples), tc.wantSamples)
			}

			if tc.wantSamples < 0 && (len(samples) < 2 || len(samples) > 6) {
				t.Errorf("time budget let %d samples through", len(samples))
			}

			if tc.wantReasons != nil {
				end := events[len(events)-1]
				if fmt.Sprint(end.FailureReasons) != fmt.Sprint(tc.wantReasons) {
					t.Errorf("failureReasons = %v, want %v", end.FailureReasons, tc.wantReasons)
				}
			}
		})
	}
}

// craftSite is a fake Craft session endpoint and login action.
func craftSite(t *testing.T, site *seen, csrfSource string, loginStatus int, signsIn bool) *httptest.Server {
	t.Helper()

	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		site.add(r)

		_, noSession := r.Cookie("session")
		hasSession := noSession == nil

		switch r.URL.Path {
		case "/session-info":
			if csrfSource == "cookie" {
				// Laravel URL-encodes the token; a literal "+" must survive decoding.
				http.SetCookie(w, &http.Cookie{Name: "XSRF-TOKEN", Value: "tok%2Ben+%3D", Path: "/"})
			}

			w.Header().Set("Content-Type", "application/json")
			fmt.Fprintf(w, `{"isGuest":%t,"csrfTokenValue":"tok-json"}`, !(hasSession && signsIn))
		case "/login":
			if loginStatus == http.StatusOK {
				http.SetCookie(w, &http.Cookie{Name: "session", Value: "yes", Path: "/"})
			}

			w.WriteHeader(loginStatus)
		case "/page":
			if !hasSession {
				t.Errorf("a signed-in sample arrived without the session cookie")
			}
		}
	}))
}

func sessionPhase(base, source, pointer string) plan.Phase {
	return plan.Phase{
		Scenario: "user", URLs: []string{base + "/page"}, Warmup: 1, TimingSamples: 2, CompositionSamples: 1,
		Session: &plan.Session{
			CSRF: plan.CSRFStep{URL: base + "/session-info", Source: source, Pointer: pointer, Headers: map[string]string{"Accept": "application/json"}},
			Login: plan.LoginStep{
				URL: base + "/login", Method: "POST",
				Headers: map[string]string{"X-XSRF-TOKEN": "{csrf}", "Accept": "application/json"},
				Form:    map[string]string{"loginName": "heat-probe-xyz", "password": "secret", "CRAFT_CSRF_TOKEN": "{csrf}"},
			},
			Verify: plan.VerifyStep{URL: base + "/session-info", Pointer: "/isGuest", Equals: json.RawMessage("false")},
		},
	}
}

func TestSession(t *testing.T) {
	cases := []struct {
		name        string
		source      string
		pointer     string
		loginStatus int
		signsIn     bool
		wantToken   string
		wantSkip    string
		wantSteps   string
	}{
		{name: "json csrf", source: "json", pointer: "/csrfTokenValue", loginStatus: 200, signsIn: true, wantToken: "tok-json", wantSteps: "csrf,login,verify"},
		{name: "cookie csrf", source: "cookie", pointer: "XSRF-TOKEN", loginStatus: 200, signsIn: true, wantToken: "tok+en+=", wantSteps: "csrf,login,verify"},
		{
			name: "verify fails", source: "json", pointer: "/csrfTokenValue", loginStatus: 200, signsIn: false, wantToken: "tok-json",
			wantSkip: "the throwaway account could not sign in (login returned 200)", wantSteps: "csrf,login,verify",
		},
		{
			name: "login refused", source: "json", pointer: "/csrfTokenValue", loginStatus: 403, wantToken: "tok-json",
			wantSkip: "the throwaway account could not sign in (login returned 403)", wantSteps: "csrf,login",
		},
		{
			name: "no csrf token at pointer", source: "json", pointer: "/missing", loginStatus: 200,
			wantSkip: "could not get a CSRF token", wantSteps: "csrf",
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			var site seen

			srv := craftSite(t, &site, tc.source, tc.loginStatus, tc.signsIn)
			defer srv.Close()

			after := plan.Phase{Scenario: "anon-cached", URLs: []string{srv.URL + "/after"}, TimingSamples: 1}
			events, result := run(t, newPlan(sessionPhase(srv.URL, tc.source, tc.pointer), after))

			var steps []string
			for _, e := range ofType(events, "session") {
				steps = append(steps, e.Step)
			}

			if got := strings.Join(steps, ","); got != tc.wantSteps {
				t.Errorf("session steps = %s, want %s", got, tc.wantSteps)
			}

			if tc.wantToken != "" {
				var login map[string]string
				var loginReq *http.Request

				for i, r := range site.requests {
					if r.URL.Path == "/login" {
						login, loginReq = site.forms[i], r
					}
				}

				if login["CRAFT_CSRF_TOKEN"] != tc.wantToken || login["loginName"] != "heat-probe-xyz" {
					t.Errorf("login form = %v, want token %q", login, tc.wantToken)
				}

				if loginReq.Header.Get("X-XSRF-TOKEN") != tc.wantToken {
					t.Errorf("{csrf} not substituted in headers: %q", loginReq.Header.Get("X-XSRF-TOKEN"))
				}

				if loginReq.Header.Get("X-Heat-Probe") != "" {
					t.Errorf("session requests must not carry a probe token")
				}
			}

			userSamples := 0
			for _, s := range ofType(events, "sample") {
				if s.Scenario == "user" {
					userSamples++
				}
			}

			skips := ofType(events, "skip")

			if tc.wantSkip == "" {
				if len(skips) != 0 || userSamples != 4 {
					t.Fatalf("want the phase to run: skips %+v, %d user samples", skips, userSamples)
				}
			} else {
				if len(skips) != 1 || !strings.HasPrefix(skips[0].Reason, tc.wantSkip) || skips[0].Scenario != "user" {
					t.Fatalf("skips = %+v, want one starting %q", skips, tc.wantSkip)
				}

				if userSamples != 0 {
					t.Errorf("a skipped phase took %d samples", userSamples)
				}
			}

			// Whatever happened to the session, the pass carries on with the next phase, and session
			// requests count toward the total without counting as failures.
			if got := len(ofType(events, "sample")) - userSamples; got != 1 {
				t.Errorf("the phase after the session phase took %d samples, want 1", got)
			}

			if result.Requests != len(steps)+len(ofType(events, "sample")) || result.Failures != 0 {
				t.Errorf("requests = %d, failures = %d", result.Requests, result.Failures)
			}
		})
	}
}

func TestMetricsPassthroughAndRedirects(t *testing.T) {
	const raw = "eyJ3YWxsTXMiOjEyLjV9" // passed through untouched, never decoded

	var site seen

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		site.add(r)

		switch r.URL.Path {
		case "/measured":
			w.Header().Set("X-Heat-Metrics", raw)
		case "/redirect":
			w.Header().Set("X-Heat-Metrics", raw)
			http.Redirect(w, r, "/elsewhere", http.StatusFound)
		case "/elsewhere":
			t.Errorf("a redirect was followed")
		}
	}))
	defer srv.Close()

	events, result := run(t, newPlan(plan.Phase{
		Scenario: "anon", URLs: []string{srv.URL + "/measured", srv.URL + "/cached", srv.URL + "/redirect"}, TimingSamples: 3,
	}))

	samples := ofType(events, "sample")

	cases := []struct {
		path        string
		wantStatus  int
		wantMetrics *string
	}{
		{"/measured", 200, ptr(raw)},
		{"/cached", 200, nil},
		{"/redirect", 302, ptr(raw)},
	}

	for i, tc := range cases {
		s := samples[i]

		if !strings.HasSuffix(s.URL, tc.path) || s.Status == nil || *s.Status != tc.wantStatus {
			t.Errorf("%s: url %s status %v, want %d", tc.path, s.URL, s.Status, tc.wantStatus)
		}

		if (s.Metrics == nil) != (tc.wantMetrics == nil) || (s.Metrics != nil && *s.Metrics != *tc.wantMetrics) {
			t.Errorf("%s: metrics = %v, want %v", tc.path, s.Metrics, tc.wantMetrics)
		}

		if s.Error != nil {
			t.Errorf("%s: unexpected error %q", tc.path, *s.Error)
		}
	}

	if result.Failures != 0 {
		t.Errorf("a 302 is not a failure, got %d failures", result.Failures)
	}
}

func TestUnreachable(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	url := srv.URL
	srv.Close()

	p := newPlan(plan.Phase{Scenario: "floor", URLs: []string{url + "/a", url + "/b"}, TimingSamples: 4})
	events, result := run(t, p)

	if !result.Unreachable() {
		t.Fatalf("want unreachable, got %+v", result)
	}

	end := events[len(events)-1]
	if len(end.FailureReasons) != 1 {
		t.Errorf("one cause, on two URLs, must tally as one reason: %v", end.FailureReasons)
	}

	for reason := range end.FailureReasons {
		if strings.Contains(reason, url) || strings.Contains(reason, "\n") || len([]rune(reason)) > 160 {
			t.Errorf("reason should be the cause alone: %q", reason)
		}
	}

	for _, s := range ofType(events, "sample") {
		if s.Status != nil || s.Error == nil {
			t.Errorf("a transport error has no status and an error: %+v", s)
		}
	}
}

func TestInterrupted(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())

	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { cancel() }))
	defer srv.Close()

	var out bytes.Buffer

	result, err := Run(ctx, newPlan(plan.Phase{Scenario: "floor", URLs: []string{srv.URL}, TimingSamples: 5}), Options{Out: &out})
	if err != nil {
		t.Fatal(err)
	}

	if !result.Interrupted || !strings.Contains(out.String(), `"type":"end"`) {
		t.Errorf("want an interrupted run that still closes its stream; got %+v\n%s", result, out.String())
	}
}
