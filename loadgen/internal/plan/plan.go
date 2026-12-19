// Package plan reads and checks the plan Heat hands to heat-load.
//
// A plan is the whole of what heat-load is allowed to do: which URLs, how many times, with which
// headers, inside which budget. Everything that *decides* — which pages are representative, how many
// samples are enough, what the throwaway account is called — was decided in PHP before the plan was
// written. heat-load only carries it out, which is what lets the same binary run on the web server
// itself or on a laptop on the other side of the world and still produce numbers Heat can trust.
//
// The format is documented, field by field, in PROTOCOL.md. This file is the code that enforces it.
package plan

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"strings"
	"time"
)

// Version is the only plan format this build understands.
//
// A plan is refused outright rather than read on a best-effort basis when its version differs. A
// field silently ignored here is a request sent without the header that made it a measurement, and
// the result of that would look exactly like a real number.
const Version = 1

// Measurement modes. They match the PHP Measurement::MODE_* constants, and select which token a
// request carries.
const (
	ModeTiming      = "timing"
	ModeComposition = "composition"
)

// Plan is version 1 of the plan format.
type Plan struct {
	Version       int       `json:"version"`
	ID            string    `json:"id"`
	Generator     string    `json:"generator"`
	CreatedAt     time.Time `json:"createdAt"`
	ExpiresAt     time.Time `json:"expiresAt"`
	Environment   string    `json:"environment"`
	ProbeHeader   string    `json:"probeHeader"`
	MetricsHeader string    `json:"metricsHeader"`
	Tokens        Tokens    `json:"tokens"`
	Client        Client    `json:"client"`
	Limits        Limits    `json:"limits"`
	Phases        []Phase   `json:"phases"`
}

// Tokens holds one signed probe token per measurement mode.
type Tokens struct {
	Timing      string `json:"timing"`
	Composition string `json:"composition"`
}

// For returns the token a request in the given mode carries.
func (t Tokens) For(mode string) string {
	if mode == ModeComposition {
		return t.Composition
	}

	return t.Timing
}

// Client describes how requests are made, so the binary behaves the way the PHP client it replaces
// did — same user agent, same refusal to follow redirects, same timeouts.
type Client struct {
	UserAgent             string            `json:"userAgent"`
	Headers               map[string]string `json:"headers"`
	TimeoutSeconds        float64           `json:"timeoutSeconds"`
	ConnectTimeoutSeconds float64           `json:"connectTimeoutSeconds"`
	VerifyTLS             bool              `json:"verifyTls"`
	FollowRedirects       bool              `json:"followRedirects"`
}

// Limits is the budget for the whole pass. It mirrors PHP's Measure::outOfBudget().
//
// The second limits are floats so that tests can use fractions of a second; PHP always writes whole
// numbers.
type Limits struct {
	MaxRequests        int     `json:"maxRequests"`
	MaxRunSeconds      float64 `json:"maxRunSeconds"`
	AbortErrorRate     float64 `json:"abortErrorRate"`
	AbortAfterRequests int     `json:"abortAfterRequests"`
}

// Phase is one scenario's worth of requests.
type Phase struct {
	Scenario           string            `json:"scenario"`
	URLs               []string          `json:"urls"`
	Headers            map[string]string `json:"headers"`
	Warmup             int               `json:"warmup"`
	TimingSamples      int               `json:"timingSamples"`
	CompositionSamples int               `json:"compositionSamples"`
	Session            *Session          `json:"session"`
}

// Session signs a throwaway account in before a phase runs.
type Session struct {
	CSRF   CSRFStep   `json:"csrf"`
	Login  LoginStep  `json:"login"`
	Verify VerifyStep `json:"verify"`
}

// CSRFStep fetches the token the login form needs.
type CSRFStep struct {
	URL     string            `json:"url"`
	Headers map[string]string `json:"headers"`
	// Source is "json" (Pointer is a JSON Pointer into the response body, as Craft's session-info
	// answers) or "cookie" (Pointer is a cookie name, as Laravel's XSRF-TOKEN is).
	Source  string `json:"source"`
	Pointer string `json:"pointer"`
}

// LoginStep posts the credentials. "{csrf}" in any form or header value is replaced with the token.
type LoginStep struct {
	URL     string            `json:"url"`
	Method  string            `json:"method"`
	Headers map[string]string `json:"headers"`
	Form    map[string]string `json:"form"`
}

// VerifyStep asks the site who it thinks the client is, and compares one value in the answer.
type VerifyStep struct {
	URL     string            `json:"url"`
	Headers map[string]string `json:"headers"`
	Pointer string            `json:"pointer"`
	Equals  json.RawMessage   `json:"equals"`
}

// Error is a plan that cannot be run. The CLI maps it to exit code 3.
type Error struct {
	Reason string
}

func (e *Error) Error() string {
	return "plan refused: " + e.Reason
}

func invalid(format string, args ...any) error {
	return &Error{Reason: fmt.Sprintf(format, args...)}
}

// Read parses a plan and checks it against the clock.
func Read(r io.Reader, now time.Time) (*Plan, error) {
	data, err := io.ReadAll(io.LimitReader(r, 8<<20))
	if err != nil {
		return nil, invalid("could not read it: %v", err)
	}

	return Parse(data, now)
}

// Parse decodes a plan and validates it.
func Parse(data []byte, now time.Time) (*Plan, error) {
	if len(bytes.TrimSpace(data)) == 0 {
		return nil, invalid("it is empty")
	}

	// The version is read on its own first, so that a plan from a newer Heat is refused for being
	// newer rather than for whatever field it happens to have changed.
	var probe struct {
		Version json.RawMessage `json:"version"`
	}

	if err := json.Unmarshal(data, &probe); err != nil {
		return nil, invalid("it is not valid JSON: %v", err)
	}

	if string(probe.Version) != "1" {
		if len(probe.Version) == 0 {
			return nil, invalid("it has no version")
		}

		return nil, invalid("version %s is not one this heat-load understands (it reads version %d); update heat-load or Heat so they match", probe.Version, Version)
	}

	var p Plan

	if err := json.Unmarshal(data, &p); err != nil {
		return nil, invalid("it does not match plan version 1: %v", err)
	}

	if err := p.Validate(now); err != nil {
		return nil, err
	}

	return &p, nil
}

// Validate checks that the plan is complete, sane and still in date, and fills in defaults for the
// two client timeouts, which are meaningless at zero.
func (p *Plan) Validate(now time.Time) error {
	if p.Version != Version {
		return invalid("version %d is not one this heat-load understands", p.Version)
	}

	if strings.TrimSpace(p.ID) == "" {
		return invalid("it has no id, so Heat would have no way to recognise the results")
	}

	if p.ExpiresAt.IsZero() {
		return invalid("it has no expiresAt")
	}

	// An expired plan is refused before a single request goes out. Its tokens are already dead, so
	// every request would come back unmeasured, and a pass of unmeasured requests reads exactly like
	// a site served entirely from cache.
	if !now.Before(p.ExpiresAt) {
		return invalid("it expired at %s; export a fresh one from Heat", p.ExpiresAt.UTC().Format(time.RFC3339))
	}

	if strings.TrimSpace(p.ProbeHeader) == "" || strings.TrimSpace(p.MetricsHeader) == "" {
		return invalid("probeHeader and metricsHeader are both required")
	}

	if p.Tokens.Timing == "" || p.Tokens.Composition == "" {
		return invalid("it needs a token for both the timing and the composition modes")
	}

	if p.Client.FollowRedirects {
		return invalid("followRedirects must be false: a redirect is measured as itself, never followed, or the sample would describe a different page from the one it names")
	}

	if p.Client.TimeoutSeconds <= 0 {
		p.Client.TimeoutSeconds = 30
	}

	if p.Client.ConnectTimeoutSeconds <= 0 {
		p.Client.ConnectTimeoutSeconds = 10
	}

	if p.Limits.MaxRequests <= 0 || p.Limits.MaxRunSeconds <= 0 {
		return invalid("limits.maxRequests and limits.maxRunSeconds must both be above zero; a pass without a budget is not a measurement pass")
	}

	if p.Limits.AbortErrorRate < 0 || p.Limits.AbortErrorRate > 1 {
		return invalid("limits.abortErrorRate must be between 0 and 1")
	}

	if p.Limits.AbortAfterRequests < 1 {
		return invalid("limits.abortAfterRequests must be at least 1")
	}

	if len(p.Phases) == 0 {
		return invalid("it has no phases")
	}

	for i, ph := range p.Phases {
		if err := ph.validate(); err != nil {
			return invalid("phase %d (%q): %s", i+1, ph.Scenario, err)
		}
	}

	return nil
}

func (ph Phase) validate() error {
	if strings.TrimSpace(ph.Scenario) == "" {
		return errors.New("it has no scenario")
	}

	if len(ph.URLs) == 0 {
		return errors.New("it has no urls")
	}

	for _, u := range ph.URLs {
		if err := checkURL(u); err != nil {
			return err
		}
	}

	if ph.Warmup < 0 || ph.TimingSamples < 0 || ph.CompositionSamples < 0 {
		return errors.New("warmup and sample counts cannot be negative")
	}

	if ph.Session == nil {
		return nil
	}

	s := ph.Session

	for _, u := range []string{s.CSRF.URL, s.Login.URL, s.Verify.URL} {
		if err := checkURL(u); err != nil {
			return fmt.Errorf("session: %w", err)
		}
	}

	if s.CSRF.Source != "json" && s.CSRF.Source != "cookie" {
		return fmt.Errorf("session.csrf.source must be \"json\" or \"cookie\", not %q", s.CSRF.Source)
	}

	if s.CSRF.Pointer == "" {
		return errors.New("session.csrf.pointer is required")
	}

	if s.CSRF.Source == "json" && !strings.HasPrefix(s.CSRF.Pointer, "/") {
		return errors.New("session.csrf.pointer must be a JSON Pointer starting with \"/\" when the source is json")
	}

	if !strings.HasPrefix(s.Verify.Pointer, "/") {
		return errors.New("session.verify.pointer must be a JSON Pointer starting with \"/\"")
	}

	if len(bytes.TrimSpace(s.Verify.Equals)) == 0 {
		return errors.New("session.verify.equals is required")
	}

	if !json.Valid(s.Verify.Equals) {
		return errors.New("session.verify.equals is not a JSON value")
	}

	return nil
}

func checkURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return fmt.Errorf("%q is not an absolute http or https URL", raw)
	}

	return nil
}

// LoginMethod returns the login request's method, POST unless the plan says otherwise.
func (l LoginStep) LoginMethod() string {
	if l.Method == "" {
		return "POST"
	}

	return strings.ToUpper(l.Method)
}
