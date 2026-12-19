package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func planJSON(base string, expires time.Time) string {
	return fmt.Sprintf(`{
  "version": 1, "id": "cli-test", "expiresAt": %q,
  "probeHeader": "X-Heat-Probe", "metricsHeader": "X-Heat-Metrics",
  "tokens": {"timing": "t", "composition": "c"},
  "client": {"userAgent": "Heat/5.0", "timeoutSeconds": 2, "connectTimeoutSeconds": 1, "verifyTls": true, "followRedirects": false},
  "limits": {"maxRequests": 50, "maxRunSeconds": 30, "abortErrorRate": 0.25, "abortAfterRequests": 10},
  "phases": [{"scenario": "floor", "urls": [%q], "warmup": 1, "timingSamples": 2, "compositionSamples": 1, "session": null}]
}`, expires.UTC().Format(time.RFC3339), base+"/")
}

func TestRunExitCodes(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	defer srv.Close()

	dead := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	deadURL := dead.URL
	dead.Close()

	soon := time.Now().Add(10 * time.Minute)

	cases := []struct {
		name      string
		args      []string
		stdin     string
		wantCode  int
		wantLines int
		wantErr   string
	}{
		{name: "runs a plan from stdin", args: []string{"run"}, stdin: planJSON(srv.URL, soon), wantCode: 0, wantLines: 6},
		{name: "explicit stdin", args: []string{"run", "--plan", "-"}, stdin: planJSON(srv.URL, soon), wantCode: 0, wantLines: 6},
		{name: "expired plan", args: []string{"run"}, stdin: planJSON(srv.URL, time.Now().Add(-time.Minute)), wantCode: 3, wantErr: "expired"},
		{name: "unknown version", args: []string{"run"}, stdin: `{"version": 9}`, wantCode: 3, wantErr: "version 9"},
		{name: "garbage", args: []string{"run"}, stdin: `not json`, wantCode: 3},
		{name: "missing plan file", args: []string{"run", "--plan", "/nonexistent/plan.json"}, wantCode: 2},
		{name: "unknown flag", args: []string{"run", "--nope"}, wantCode: 2},
		{name: "unreachable site", args: []string{"run"}, stdin: planJSON(deadURL, soon), wantCode: 4, wantLines: 6, wantErr: "could not reach"},
		{name: "unknown command", args: []string{"explode"}, wantCode: 2},
		{name: "no command", args: nil, wantCode: 2},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			var stdout, stderr bytes.Buffer

			code := dispatch(context.Background(), tc.args, strings.NewReader(tc.stdin), &stdout, &stderr)

			if code != tc.wantCode {
				t.Fatalf("exit %d, want %d; stderr: %s", code, tc.wantCode, stderr.String())
			}

			if tc.wantErr != "" && !strings.Contains(stderr.String(), tc.wantErr) {
				t.Errorf("stderr %q does not mention %q", stderr.String(), tc.wantErr)
			}

			// stdout carries JSON Lines and nothing else.
			lines := 0
			sc := bufio.NewScanner(&stdout)

			for sc.Scan() {
				lines++

				if !json.Valid(sc.Bytes()) {
					t.Errorf("stdout line is not JSON: %q", sc.Text())
				}
			}

			if lines != tc.wantLines {
				t.Errorf("stdout has %d lines, want %d", lines, tc.wantLines)
			}
		})
	}
}

func TestRunToFile(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	defer srv.Close()

	dir := t.TempDir()
	planPath := filepath.Join(dir, "plan.json")
	outPath := filepath.Join(dir, "results.jsonl")

	if err := os.WriteFile(planPath, []byte(planJSON(srv.URL, time.Now().Add(time.Minute))), 0o600); err != nil {
		t.Fatal(err)
	}

	var stdout, stderr bytes.Buffer
	if code := dispatch(context.Background(), []string{"run", "--plan", planPath, "--out", outPath}, nil, &stdout, &stderr); code != 0 {
		t.Fatalf("exit %d: %s", code, stderr.String())
	}

	data, err := os.ReadFile(outPath)
	if err != nil {
		t.Fatal(err)
	}

	if stdout.Len() != 0 || !strings.HasPrefix(string(data), `{"type":"start","planId":"cli-test"`) {
		t.Errorf("results should go to the file only; stdout %q, file %q", stdout.String(), data)
	}
}

func TestVersion(t *testing.T) {
	var stdout bytes.Buffer

	if code := dispatch(context.Background(), []string{"version"}, nil, &stdout, &bytes.Buffer{}); code != 0 || stdout.String() != "heat-load "+version+"\n" {
		t.Errorf("version: exit %d, %q", code, stdout.String())
	}
}

func TestValidateArguments(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	defer srv.Close()

	projection := filepath.Join(t.TempDir(), "projection.json")
	if err := os.WriteFile(projection, []byte(`{"rows":[{"users":1,"throughput":5,"p95Seconds":0.01},{"users":2,"throughput":9,"p95Seconds":0.02}]}`), 0o600); err != nil {
		t.Fatal(err)
	}

	cases := []struct {
		name     string
		args     []string
		wantCode int
		wantErr  string
		wantJSON bool
	}{
		{name: "no site", args: []string{"--users", "1"}, wantCode: 2, wantErr: "--site is required"},
		{name: "no users", args: []string{"--site", srv.URL}, wantCode: 2, wantErr: "--users is required"},
		{name: "relative site", args: []string{"--site", "example.com", "--users", "1"}, wantCode: 2, wantErr: "not an absolute"},
		{name: "bad users", args: []string{"--site", srv.URL, "--users", "10,lots"}, wantCode: 2, wantErr: `"lots"`},
		{name: "over the cap", args: []string{"--site", srv.URL, "--users", "10,501"}, wantCode: 2, wantErr: "above --max-users (500)"},
		{name: "cap raised", args: []string{"--site", srv.URL, "--users", "2", "--max-users", "1"}, wantCode: 2, wantErr: "above --max-users (1)"},
		{name: "bad projection", args: []string{"--site", srv.URL, "--users", "1", "--projection", "/nonexistent.json"}, wantCode: 2},
		{
			name:     "tiny run, as JSON",
			args:     []string{"--site", srv.URL, "--users", "1,2", "--think", "5ms", "--step", "100ms", "--yes", "--json", "--projection", projection},
			wantCode: 0, wantErr: "is a load test", wantJSON: true,
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			var stdout, stderr bytes.Buffer

			code := dispatch(context.Background(), append([]string{"validate"}, tc.args...), nil, &stdout, &stderr)

			if code != tc.wantCode {
				t.Fatalf("exit %d, want %d; stderr: %s", code, tc.wantCode, stderr.String())
			}

			if tc.wantErr != "" && !strings.Contains(stderr.String(), tc.wantErr) {
				t.Errorf("stderr does not mention %q:\n%s", tc.wantErr, stderr.String())
			}

			if !tc.wantJSON {
				return
			}

			var report struct {
				Steps []struct {
					Users     int `json:"users"`
					Requests  int `json:"requests"`
					Predicted *struct {
						Throughput float64 `json:"throughput"`
					} `json:"predicted"`
				} `json:"steps"`
			}

			if err := json.Unmarshal(stdout.Bytes(), &report); err != nil {
				t.Fatalf("stdout is not the JSON report: %v\n%s", err, stdout.String())
			}

			if len(report.Steps) != 2 || report.Steps[1].Predicted == nil || report.Steps[1].Predicted.Throughput != 9 {
				t.Errorf("report: %+v", report)
			}

			if !strings.Contains(stderr.String(), "predicted req/s") {
				t.Errorf("with --json the human table goes to stderr")
			}
		})
	}
}
