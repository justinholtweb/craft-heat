package plan

import (
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"
)

var now = time.Date(2026, 12, 19, 10, 5, 0, 0, time.UTC)

// valid returns a complete, in-date plan as a generic map, so each case can break one thing.
func valid() map[string]any {
	return map[string]any{
		"version":       1,
		"id":            "a1b2c3d4e5f6a7b8",
		"generator":     "Heat 5.0.0 (Craft 5.8.1)",
		"createdAt":     "2026-12-19T10:00:00Z",
		"expiresAt":     "2026-12-19T10:15:00Z",
		"environment":   "production",
		"probeHeader":   "X-Heat-Probe",
		"metricsHeader": "X-Heat-Metrics",
		"tokens":        map[string]any{"timing": "t", "composition": "c"},
		"client": map[string]any{
			"userAgent": "Heat/5.0", "headers": map[string]any{"Cache-Control": "no-store"},
			"timeoutSeconds": 30, "connectTimeoutSeconds": 10, "verifyTls": true, "followRedirects": false,
		},
		"limits": map[string]any{"maxRequests": 400, "maxRunSeconds": 120, "abortErrorRate": 0.25, "abortAfterRequests": 10},
		"phases": []any{
			map[string]any{
				"scenario": "floor", "urls": []any{"https://example.com/actions/users/session-info"},
				"headers": map[string]any{"Accept": "application/json"}, "warmup": 0, "timingSamples": 6,
				"compositionSamples": 3, "session": nil,
			},
			map[string]any{
				"scenario": "user", "urls": []any{"https://example.com/"}, "headers": map[string]any{},
				"warmup": 3, "timingSamples": 12, "compositionSamples": 6,
				"session": map[string]any{
					"csrf":   map[string]any{"url": "https://example.com/csrf", "source": "json", "pointer": "/csrfTokenValue"},
					"login":  map[string]any{"url": "https://example.com/login", "method": "POST", "form": map[string]any{"a": "{csrf}"}},
					"verify": map[string]any{"url": "https://example.com/csrf", "pointer": "/isGuest", "equals": false},
				},
			},
		},
	}
}

func encode(t *testing.T, m map[string]any) []byte {
	t.Helper()

	data, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}

	return data
}

func TestParse(t *testing.T) {
	cases := []struct {
		name    string
		mutate  func(m map[string]any)
		raw     string
		wantErr string
	}{
		{name: "valid plan", mutate: func(map[string]any) {}},
		{name: "empty input", raw: "  ", wantErr: "it is empty"},
		{name: "not JSON", raw: "{nope", wantErr: "not valid JSON"},
		{name: "no version", mutate: func(m map[string]any) { delete(m, "version") }, wantErr: "has no version"},
		{name: "unknown version", mutate: func(m map[string]any) { m["version"] = 2 }, wantErr: "version 2 is not one"},
		{name: "string version", mutate: func(m map[string]any) { m["version"] = "1" }, wantErr: "is not one"},
		{name: "expired", mutate: func(m map[string]any) { m["expiresAt"] = "2026-12-19T10:04:59Z" }, wantErr: "expired at 2026-12-19T10:04:59Z"},
		{name: "expires this instant", mutate: func(m map[string]any) { m["expiresAt"] = "2026-12-19T10:05:00Z" }, wantErr: "expired"},
		{name: "no expiry", mutate: func(m map[string]any) { delete(m, "expiresAt") }, wantErr: "no expiresAt"},
		{name: "no id", mutate: func(m map[string]any) { m["id"] = "" }, wantErr: "no id"},
		{name: "missing token", mutate: func(m map[string]any) { m["tokens"] = map[string]any{"timing": "t"} }, wantErr: "token for both"},
		{name: "follow redirects", mutate: func(m map[string]any) { m["client"].(map[string]any)["followRedirects"] = true }, wantErr: "followRedirects must be false"},
		{name: "no budget", mutate: func(m map[string]any) { m["limits"].(map[string]any)["maxRequests"] = 0 }, wantErr: "maxRequests"},
		{name: "error rate above one", mutate: func(m map[string]any) { m["limits"].(map[string]any)["abortErrorRate"] = 1.5 }, wantErr: "abortErrorRate"},
		{name: "no phases", mutate: func(m map[string]any) { m["phases"] = []any{} }, wantErr: "no phases"},
		{name: "relative url", mutate: func(m map[string]any) { phase(m, 0)["urls"] = []any{"/about"} }, wantErr: "not an absolute http"},
		{name: "no urls", mutate: func(m map[string]any) { phase(m, 0)["urls"] = []any{} }, wantErr: "no urls"},
		{name: "negative samples", mutate: func(m map[string]any) { phase(m, 0)["warmup"] = -1 }, wantErr: "cannot be negative"},
		{name: "bad csrf source", mutate: func(m map[string]any) { session(m)["csrf"].(map[string]any)["source"] = "header" }, wantErr: "csrf.source"},
		{name: "missing verify value", mutate: func(m map[string]any) { delete(session(m)["verify"].(map[string]any), "equals") }, wantErr: "verify.equals"},
		{name: "cookie csrf needs no slash", mutate: func(m map[string]any) {
			csrf := session(m)["csrf"].(map[string]any)
			csrf["source"], csrf["pointer"] = "cookie", "XSRF-TOKEN"
		}},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			data := []byte(tc.raw)

			if tc.mutate != nil {
				m := valid()
				tc.mutate(m)
				data = encode(t, m)
			}

			p, err := Parse(data, now)

			if tc.wantErr == "" {
				if err != nil {
					t.Fatalf("unexpected error: %v", err)
				}

				if len(p.Phases) != 2 || p.Phases[1].Session == nil {
					t.Fatalf("plan not fully decoded: %+v", p)
				}

				return
			}

			var planErr *Error
			if !errors.As(err, &planErr) {
				t.Fatalf("want a plan error containing %q, got %v", tc.wantErr, err)
			}

			if !strings.Contains(err.Error(), tc.wantErr) {
				t.Fatalf("want error containing %q, got %q", tc.wantErr, err.Error())
			}
		})
	}
}

func TestDefaults(t *testing.T) {
	m := valid()
	c := m["client"].(map[string]any)
	delete(c, "timeoutSeconds")
	delete(c, "connectTimeoutSeconds")
	delete(session(m)["login"].(map[string]any), "method")

	p, err := Parse(encode(t, m), now)
	if err != nil {
		t.Fatal(err)
	}

	if p.Client.TimeoutSeconds != 30 || p.Client.ConnectTimeoutSeconds != 10 {
		t.Errorf("timeouts not defaulted: %+v", p.Client)
	}

	if got := p.Phases[1].Session.Login.LoginMethod(); got != "POST" {
		t.Errorf("login method = %q, want POST", got)
	}

	if p.Tokens.For(ModeComposition) != "c" || p.Tokens.For(ModeTiming) != "t" {
		t.Errorf("tokens.For picked the wrong token")
	}
}

func phase(m map[string]any, i int) map[string]any {
	return m["phases"].([]any)[i].(map[string]any)
}

func session(m map[string]any) map[string]any {
	return phase(m, 1)["session"].(map[string]any)
}
