// Package runner carries out a measurement plan: the HTTP half of Heat's measurement pass.
//
// It is a direct translation of what PHP's Measure service does with Guzzle, and it is meant to stay
// one. Requests go out one at a time. Each phase warms up, then takes its timing samples, then its
// composition samples, walking its URLs round-robin with one index shared across all three. The pass
// stops on the same three budgets, tallies failures the same way, and never follows a redirect. The
// only things it adds are a per-request timing breakdown and the ability to run somewhere other than
// on the machine being measured.
//
// What it deliberately does not do is interpret anything. The metrics header is passed back exactly as
// the site sent it; PHP decodes it through the same code path it always has, so a sample taken by
// heat-load and a sample taken by Guzzle become the same Measurement.
package runner

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"sort"
	"strings"
	"time"

	"github.com/justinholtweb/craft-heat/loadgen/internal/httpx"
	"github.com/justinholtweb/craft-heat/loadgen/internal/plan"
)

// Options configures a run.
type Options struct {
	// Version is heat-load's own version, reported in the start event.
	Version string
	// Out receives the JSON Lines results.
	Out io.Writer
	// Log receives human-readable progress. Nil means silent.
	Log io.Writer
	// Transport overrides the HTTP transport. Tests use it; nothing else should.
	Transport http.RoundTripper
}

// Result summarises a finished run for the CLI, which turns it into an exit code.
type Result struct {
	Requests  int
	Failures  int
	Responses int
	// StopReason is one of the Stop* constants, or empty when the plan ran to the end.
	StopReason string
	// Interrupted is true when the context was cancelled (Ctrl-C, or Heat killing the process).
	Interrupted bool
}

// Unreachable reports whether not one request got any HTTP response at all, which the CLI reports as
// "cannot reach the site" rather than as a pass that happened to go badly.
func (r Result) Unreachable() bool {
	return r.Requests > 0 && r.Responses == 0
}

// pass holds the state of one run, the same counters PHP's Measure keeps.
type pass struct {
	plan      *plan.Plan
	out       *emitter
	log       io.Writer
	transport http.RoundTripper

	startedAt time.Time
	requests  int
	failures  int
	responses int
	reasons   map[string]int

	stopReason  string
	interrupted bool
}

// errHalt unwinds the phase loops once the pass has to end. The stop event, if any, has already been
// written by the time it is returned.
var errHalt = errors.New("halt")

// Run executes the plan and writes results to opts.Out.
//
// The returned error is only ever about the output: if the results cannot be written there is no
// point measuring anything else. Everything that goes wrong with the site is a result, not an error.
func Run(ctx context.Context, p *plan.Plan, opts Options) (Result, error) {
	s := &pass{
		plan:      p,
		out:       newEmitter(opts.Out),
		log:       opts.Log,
		transport: opts.Transport,
		reasons:   map[string]int{},
	}

	if s.log == nil {
		s.log = io.Discard
	}

	if s.transport == nil {
		t := newTransport(p.Client)
		defer t.CloseIdleConnections()
		s.transport = t
	}

	s.startedAt = time.Now()

	s.out.emit(StartEvent{
		Type:      "start",
		PlanID:    p.ID,
		HeatLoad:  opts.Version,
		StartedAt: s.startedAt.UTC().Format(time.RFC3339),
	})

	for _, ph := range p.Phases {
		if err := s.phase(ctx, ph); err != nil {
			break
		}
	}

	s.out.emit(EndEvent{
		Type:            "end",
		Requests:        s.requests,
		Failures:        s.failures,
		FailureReasons:  s.reasons,
		DurationSeconds: roundTo(time.Since(s.startedAt).Seconds(), 3),
	})

	s.summarise()

	result := Result{
		Requests:    s.requests,
		Failures:    s.failures,
		Responses:   s.responses,
		StopReason:  s.stopReason,
		Interrupted: s.interrupted,
	}

	if s.out.err != nil {
		return result, fmt.Errorf("could not write results: %w", s.out.err)
	}

	return result, nil
}

// newTransport builds the one transport the whole pass shares.
//
// Shared, so that a sequential pass reuses one keep-alive connection the way a single PHP worker's
// curl handle would. Compression is off because Guzzle does not ask for it either: a sample's size
// and the server's cost of compressing it should be the same whichever client took it.
func newTransport(c plan.Client) *http.Transport {
	connect := seconds(c.ConnectTimeoutSeconds)

	return &http.Transport{
		Proxy:               http.ProxyFromEnvironment,
		DialContext:         httpx.Dialer(connect).DialContext,
		TLSHandshakeTimeout: connect,
		// Turning verification off is the site owner's explicit choice in Heat's settings, for
		// staging hosts with self-signed certificates. It is never the default.
		TLSClientConfig:     &tls.Config{InsecureSkipVerify: !c.VerifyTLS}, //nolint:gosec
		DisableCompression:  true,
		MaxIdleConns:        4,
		MaxIdleConnsPerHost: 1,
		IdleConnTimeout:     90 * time.Second,
	}
}

func (s *pass) client(jar http.CookieJar) *http.Client {
	return &http.Client{
		Transport:     s.transport,
		Jar:           jar,
		Timeout:       seconds(s.plan.Client.TimeoutSeconds),
		CheckRedirect: httpx.NoRedirects,
	}
}

// phase runs one scenario: sign in if it needs to, warm up, then sample in both modes.
func (s *pass) phase(ctx context.Context, ph plan.Phase) error {
	var jar http.CookieJar

	fmt.Fprintf(s.log, "%s: %d warmup, %d timing, %d composition across %d URL(s)\n",
		ph.Scenario, ph.Warmup, ph.TimingSamples, ph.CompositionSamples, len(ph.URLs))

	if ph.Session != nil {
		// A fresh jar per phase, so that a signed-in phase never leaks its session into another and
		// an anonymous phase never carries one at all.
		jar, _ = cookiejar.New(nil)

		ok, err := s.signIn(ctx, ph, s.client(jar))
		if err != nil {
			return err
		}

		if !ok {
			return nil
		}
	}

	client := s.client(jar)
	index := 0

	next := func() string {
		u := ph.URLs[index%len(ph.URLs)]
		index++

		return u
	}

	for range ph.Warmup {
		if err := s.sample(ctx, client, ph, plan.ModeTiming, next(), true); err != nil {
			return err
		}
	}

	for _, round := range []struct {
		mode  string
		count int
	}{
		{plan.ModeTiming, ph.TimingSamples},
		{plan.ModeComposition, ph.CompositionSamples},
	} {
		for range round.count {
			if err := s.sample(ctx, client, ph, round.mode, next(), false); err != nil {
				return err
			}
		}
	}

	return nil
}

// sample takes one measurement and writes it out.
func (s *pass) sample(ctx context.Context, client *http.Client, ph plan.Phase, mode, target string, warmup bool) error {
	if err := s.checkBudget(ctx); err != nil {
		return err
	}

	headers := s.headers(ph.Headers)
	// The probe header goes on last so that nothing in the plan's own headers can displace it.
	// Warmup requests carry the timing token: they are real requests through the instrumented path,
	// they just are not counted.
	headers[http.CanonicalHeaderKey(s.plan.ProbeHeader)] = s.plan.Tokens.For(mode)

	r := s.do(ctx, client, http.MethodGet, target, headers, nil, false)

	if r.cancelled {
		s.interrupted = true

		return errHalt
	}

	s.requests++

	event := SampleEvent{
		Type:     "sample",
		Scenario: ph.Scenario,
		Mode:     mode,
		URL:      target,
		ClientMs: r.clientMs,
		Warmup:   warmup,
		Trace:    r.trace,
	}

	if r.err != nil {
		reason := httpx.Describe(r.err)
		event.Error = &reason
		s.recordFailure(reason)
	} else {
		s.responses++
		event.Status = &r.status

		if value := r.header.Get(s.plan.MetricsHeader); value != "" {
			event.Metrics = &value
		}

		if r.status < 200 || r.status >= 400 {
			s.recordFailure(fmt.Sprintf("HTTP %d", r.status))
		}
	}

	s.out.emit(event)

	if s.out.err != nil {
		return errHalt
	}

	return nil
}

// signIn runs a phase's session steps. It returns false, having written a skip event, when the
// account could not be signed in; the phase is then skipped and the pass carries on without it.
func (s *pass) signIn(ctx context.Context, ph plan.Phase, client *http.Client) (bool, error) {
	session := ph.Session

	// 1. A CSRF token, from a JSON body or from a cookie.
	r, err := s.sessionRequest(ctx, client, ph.Scenario, "csrf", http.MethodGet, session.CSRF.URL, session.CSRF.Headers, nil, true)
	if err != nil {
		return false, err
	}

	if r.err != nil || r.status != http.StatusOK {
		return false, s.skip(ph.Scenario, fmt.Sprintf("could not get a CSRF token to sign the throwaway account in (%s)", r.outcome()))
	}

	token, problem := csrfToken(session.CSRF, r.body, client.Jar)
	if problem != "" {
		return false, s.skip(ph.Scenario, "could not get a CSRF token to sign the throwaway account in ("+problem+")")
	}

	// 2. The login itself, through the site's ordinary login action — no privileged shortcut.
	form := url.Values{}
	for name, value := range session.Login.Form {
		form.Set(name, strings.ReplaceAll(value, "{csrf}", token))
	}

	headers := map[string]string{}
	for name, value := range session.Login.Headers {
		headers[name] = strings.ReplaceAll(value, "{csrf}", token)
	}

	headers["Content-Type"] = "application/x-www-form-urlencoded"

	login, err := s.sessionRequest(ctx, client, ph.Scenario, "login", session.Login.LoginMethod(), session.Login.URL, headers, []byte(form.Encode()), false)
	if err != nil {
		return false, err
	}

	if login.err != nil || login.status != http.StatusOK {
		return false, s.skip(ph.Scenario, fmt.Sprintf("the throwaway account could not sign in (login %s)", login.outcome()))
	}

	// 3. Verified by asking the site who it thinks we are, rather than by reading the login response.
	// Login payloads change shape between versions and carry no field that reliably means "you are
	// signed in"; a session endpoint answers the actual question.
	check, err := s.sessionRequest(ctx, client, ph.Scenario, "verify", http.MethodGet, session.Verify.URL, session.Verify.Headers, nil, true)
	if err != nil {
		return false, err
	}

	signedIn := false

	if check.err == nil && check.status == http.StatusOK {
		signedIn = matches(check.body, session.Verify.Pointer, session.Verify.Equals)
	}

	if !signedIn {
		return false, s.skip(ph.Scenario, fmt.Sprintf("the throwaway account could not sign in (login %s)", login.outcome()))
	}

	return true, nil
}

// sessionRequest makes and reports one session request. Session requests count toward the request
// budget but carry no probe token and are not samples, so they are never counted as failures: a
// sign-in that does not work is reported once, as a skip, rather than as a string of failed requests
// that would push the pass toward its error-rate abort.
func (s *pass) sessionRequest(ctx context.Context, client *http.Client, scenario, step, method, target string, extra map[string]string, body []byte, keepBody bool) (response, error) {
	if err := s.checkBudget(ctx); err != nil {
		return response{}, err
	}

	r := s.do(ctx, client, method, target, s.headers(extra), body, keepBody)

	if r.cancelled {
		s.interrupted = true

		return r, errHalt
	}

	s.requests++

	event := SessionEvent{Type: "session", Scenario: scenario, Step: step, ClientMs: r.clientMs}

	if r.err != nil {
		event.Error = ptr(httpx.Describe(r.err))
	} else {
		s.responses++
		event.Status = ptr(r.status)
	}

	s.out.emit(event)

	if s.out.err != nil {
		return r, errHalt
	}

	return r, nil
}

func (s *pass) skip(scenario, reason string) error {
	fmt.Fprintf(s.log, "%s: skipped — %s\n", scenario, reason)
	s.out.emit(SkipEvent{Type: "skip", Scenario: scenario, Reason: reason})

	if s.out.err != nil {
		return errHalt
	}

	return nil
}

// headers merges the plan's client headers, its user agent and a request's own headers, later ones
// winning, the way Guzzle layers request options over client defaults.
func (s *pass) headers(extra map[string]string) map[string]string {
	merged := map[string]string{}

	for name, value := range s.plan.Client.Headers {
		merged[http.CanonicalHeaderKey(name)] = value
	}

	if s.plan.Client.UserAgent != "" {
		merged["User-Agent"] = s.plan.Client.UserAgent
	}

	for name, value := range extra {
		merged[http.CanonicalHeaderKey(name)] = value
	}

	return merged
}

// checkBudget is PHP's Measure::outOfBudget(), checked before every request.
//
// PHP checks only before measured samples, so its warmup and sign-in requests can run a little past
// the limit. Checking before every request keeps the limit a limit; the effect is the same or
// stricter, never looser. Once a budget is spent the whole pass ends — later phases are not started
// just to be stopped again.
func (s *pass) checkBudget(ctx context.Context) error {
	if ctx.Err() != nil {
		s.interrupted = true

		return errHalt
	}

	limits := s.plan.Limits

	switch {
	case s.requests >= limits.MaxRequests:
		return s.stop(StopMaxRequests, fmt.Sprintf(
			"Stopped at the %d-request limit; some scenarios have fewer samples than asked for.",
			limits.MaxRequests,
		))
	case time.Since(s.startedAt).Seconds() >= limits.MaxRunSeconds:
		return s.stop(StopMaxRunSeconds, fmt.Sprintf(
			"Stopped at the %s-second time budget; some scenarios have fewer samples than asked for.",
			trimFloat(limits.MaxRunSeconds),
		))
	case s.requests >= limits.AbortAfterRequests && float64(s.failures)/float64(s.requests) > limits.AbortErrorRate:
		// Past a certain error rate the pass is no longer measuring the site, it is measuring the
		// error page — and doing so while whatever is wrong gets no quieter.
		message := fmt.Sprintf(
			"Stopped: %d of %d requests failed, past the %d%% abort threshold. Nothing measured after that point would describe the site.",
			s.failures, s.requests, int(limits.AbortErrorRate*100+0.5),
		)

		if summary := failureSummary(s.reasons); summary != "" {
			message += " " + summary
		}

		return s.stop(StopErrorRate, message)
	}

	return nil
}

func (s *pass) stop(reason, message string) error {
	s.stopReason = reason
	fmt.Fprintln(s.log, message)
	s.out.emit(StopEvent{Type: "stop", Reason: reason, Message: message})

	return errHalt
}

func (s *pass) recordFailure(reason string) {
	s.failures++
	s.reasons[reason]++
}

func (s *pass) summarise() {
	if s.interrupted {
		fmt.Fprintln(s.log, "Interrupted. The results above are valid but incomplete.")
	}

	fmt.Fprintf(s.log, "%d request(s), %d failure(s), %.1fs.\n", s.requests, s.failures, time.Since(s.startedAt).Seconds())

	if summary := failureSummary(s.reasons); summary != "" {
		fmt.Fprintln(s.log, summary)
	}
}

// failureSummary is PHP's Measure::failureSummary(): the failures, tallied, most common first.
func failureSummary(reasons map[string]int) string {
	if len(reasons) == 0 {
		return ""
	}

	keys := make([]string, 0, len(reasons))
	for k := range reasons {
		keys = append(keys, k)
	}

	sort.Slice(keys, func(i, j int) bool {
		if reasons[keys[i]] != reasons[keys[j]] {
			return reasons[keys[i]] > reasons[keys[j]]
		}

		return keys[i] < keys[j]
	})

	parts := make([]string, len(keys))
	for i, k := range keys {
		parts[i] = fmt.Sprintf("%s (×%d)", k, reasons[k])
	}

	return "What went wrong: " + strings.Join(parts, "; ") + "."
}

// response is what came back from one request.
type response struct {
	status    int
	header    http.Header
	body      []byte
	clientMs  float64
	trace     *httpx.Trace
	err       error
	cancelled bool
}

// outcome describes a session response for a skip reason: "returned 403", or why there was none.
func (r response) outcome() string {
	if r.err != nil {
		return "failed: " + httpx.Describe(r.err)
	}

	return fmt.Sprintf("returned %d", r.status)
}

// maxSessionBody bounds how much of a session response is kept for reading a token from. Session
// endpoints answer in a few hundred bytes; anything far larger is not the endpoint the plan meant.
const maxSessionBody = 1 << 20

// do makes one request and reads the whole response.
//
// The client time runs until the last byte of the body, as Guzzle's did: a page is not served until
// it has all arrived.
func (s *pass) do(ctx context.Context, client *http.Client, method, target string, headers map[string]string, body []byte, keepBody bool) response {
	var rec httpx.Recorder

	var reader io.Reader
	if body != nil {
		reader = bytes.NewReader(body)
	}

	req, err := http.NewRequestWithContext(rec.Attach(ctx), method, target, reader)
	if err != nil {
		return response{err: err}
	}

	httpx.SetHeaders(req, headers)

	res, err := client.Do(req)
	if err != nil {
		return response{err: err, clientMs: httpx.Ms(time.Since(rec.Start())), trace: rec.Trace(), cancelled: ctx.Err() != nil}
	}

	defer res.Body.Close()

	var kept []byte

	if keepBody {
		kept, err = io.ReadAll(io.LimitReader(res.Body, maxSessionBody))
		if err == nil {
			_, err = io.Copy(io.Discard, res.Body)
		}
	} else {
		_, err = io.Copy(io.Discard, res.Body)
	}

	elapsed := httpx.Ms(time.Since(rec.Start()))

	if err != nil {
		// The headers arrived and the body did not. Guzzle reports that as a failed request, so
		// this does too; a sample that stopped halfway is not a page served.
		return response{err: err, clientMs: elapsed, trace: rec.Trace(), cancelled: ctx.Err() != nil}
	}

	return response{status: res.StatusCode, header: res.Header, body: kept, clientMs: elapsed, trace: rec.Trace()}
}

// csrfToken reads the token from the csrf response. It returns a reason instead when there is none.
func csrfToken(step plan.CSRFStep, body []byte, jar http.CookieJar) (string, string) {
	if step.Source == "cookie" {
		u, err := url.Parse(step.URL)
		if err != nil || jar == nil {
			return "", "no cookie jar"
		}

		for _, c := range jar.Cookies(u) {
			if c.Name != step.Pointer {
				continue
			}

			// Laravel URL-encodes its XSRF-TOKEN cookie. PathUnescape rather than QueryUnescape,
			// because a token is base64 and a literal "+" in it must stay a "+".
			value, err := url.PathUnescape(c.Value)
			if err != nil {
				value = c.Value
			}

			if value != "" {
				return value, ""
			}
		}

		return "", fmt.Sprintf("the response set no %s cookie", step.Pointer)
	}

	var doc any
	if err := json.Unmarshal(body, &doc); err != nil {
		return "", "the response was not JSON"
	}

	value, err := lookup(doc, step.Pointer)
	if err != nil {
		return "", err.Error()
	}

	token, ok := value.(string)
	if !ok || token == "" {
		return "", fmt.Sprintf("%s was not a string", step.Pointer)
	}

	return token, ""
}

// matches reports whether the value at pointer in a JSON body equals the expected JSON value.
func matches(body []byte, pointer string, expected json.RawMessage) bool {
	var doc, want any

	if json.Unmarshal(body, &doc) != nil || json.Unmarshal(expected, &want) != nil {
		return false
	}

	got, err := lookup(doc, pointer)
	if err != nil {
		return false
	}

	return jsonEqual(got, want)
}

// jsonEqual compares two decoded JSON values structurally.
func jsonEqual(a, b any) bool {
	ab, err1 := json.Marshal(a)
	bb, err2 := json.Marshal(b)

	return err1 == nil && err2 == nil && bytes.Equal(ab, bb)
}

func seconds(v float64) time.Duration {
	return time.Duration(v * float64(time.Second))
}

func roundTo(v float64, places int) float64 {
	scale := 1.0
	for range places {
		scale *= 10
	}

	return float64(int64(v*scale+0.5)) / scale
}

func trimFloat(v float64) string {
	return strings.TrimSuffix(strings.TrimRight(fmt.Sprintf("%.3f", v), "0"), ".")
}
