package validate

import (
	"math"
	"strings"
	"testing"
)

// craft5Projection is the shape `craft heat/capacity --json` writes in Heat 5.0: the model's own
// Projection::toArray(), trimmed to the fields validate reads plus a few it must ignore.
const craft5Projection = `{
  "resources": {"phpWorkers": 8},
  "workload": {"label": "Brochure", "thinkTimeSeconds": 5, "entries": []},
  "rows": [
    {"users": 50, "throughput": 9.0, "p95Seconds": 0.42, "verdict": "ok"},
    {"users": 10, "throughput": 1.9, "p95Seconds": 0.21, "verdict": "ok"},
    {"users": 100, "throughput": 12.0, "p95Seconds": null, "verdict": "failing"}
  ],
  "maxThroughput": 12.0,
  "comfortableUsers": 50,
  "breakingUsers": 100,
  "measured": true
}`

// presenterProjection is the shared Presenter's shape, used by console --json, MCP and GraphQL.
const presenterProjection = `{
  "mix": "brochure",
  "assumptions": {"thinkTimeSeconds": 2},
  "rows": [
    {"visitors": 10, "rps": 4.5, "p95Ms": 180},
    {"visitors": 20, "rps": 8.5, "p95Ms": 380}
  ]
}`

func TestParseProjection(t *testing.T) {
	cases := []struct {
		name      string
		json      string
		wantErr   string
		wantLabel string
		wantThink float64
		wantRows  int
	}{
		{name: "craft 5 console", json: craft5Projection, wantLabel: "Brochure", wantThink: 5, wantRows: 3},
		{name: "presenter", json: presenterProjection, wantLabel: "brochure", wantThink: 2, wantRows: 2},
		{name: "wrapped in a run", json: `{"id": 4, "projection": ` + presenterProjection + `}`, wantLabel: "brochure", wantThink: 2, wantRows: 2},
		{name: "not JSON", json: `[`, wantErr: "not a JSON object"},
		{name: "no rows", json: `{"rows": []}`, wantErr: "has no rows"},
		{name: "row without users", json: `{"rows": [{"throughput": 1}]}`, wantErr: "no users or visitors"},
		{name: "row without throughput", json: `{"rows": [{"users": 1}]}`, wantErr: "no throughput or rps"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			p, err := ParseProjection([]byte(tc.json))

			if tc.wantErr != "" {
				if err == nil || !strings.Contains(err.Error(), tc.wantErr) {
					t.Fatalf("want error %q, got %v", tc.wantErr, err)
				}

				return
			}

			if err != nil {
				t.Fatal(err)
			}

			if p.Label != tc.wantLabel || p.ThinkSeconds == nil || *p.ThinkSeconds != tc.wantThink || len(p.Rows) != tc.wantRows {
				t.Errorf("got label %q think %v rows %d", p.Label, p.ThinkSeconds, len(p.Rows))
			}

			for i := 1; i < len(p.Rows); i++ {
				if p.Rows[i].Users <= p.Rows[i-1].Users {
					t.Errorf("rows not sorted by users")
				}
			}
		})
	}
}

func TestProjectionAt(t *testing.T) {
	p, err := ParseProjection([]byte(craft5Projection))
	if err != nil {
		t.Fatal(err)
	}

	cases := []struct {
		name             string
		users            int
		wantNil          bool
		wantThroughput   float64
		wantP95          float64 // NaN for "unbounded"
		wantInterpolated bool
	}{
		{name: "exact rung", users: 10, wantThroughput: 1.9, wantP95: 210},
		{name: "between rungs", users: 30, wantThroughput: 5.45, wantP95: 315, wantInterpolated: true},
		{name: "toward an unbounded rung", users: 75, wantThroughput: 10.5, wantP95: math.NaN(), wantInterpolated: true},
		{name: "on an unbounded rung", users: 100, wantThroughput: 12, wantP95: math.NaN()},
		{name: "below the ladder", users: 5, wantNil: true},
		{name: "above the ladder", users: 101, wantNil: true},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := p.At(tc.users)

			if tc.wantNil {
				if got != nil {
					t.Fatalf("want no prediction outside the ladder, got %+v", got)
				}

				return
			}

			if got == nil {
				t.Fatal("want a prediction")
			}

			if math.Abs(got.Throughput-tc.wantThroughput) > 1e-9 || got.Interpolated != tc.wantInterpolated {
				t.Errorf("got %+v, want throughput %v", got, tc.wantThroughput)
			}

			if math.IsNaN(tc.wantP95) {
				if got.P95Ms != nil {
					t.Errorf("want unbounded p95, got %v", *got.P95Ms)
				}
			} else if got.P95Ms == nil || math.Abs(*got.P95Ms-tc.wantP95) > 1e-9 {
				t.Errorf("p95 = %v, want %v", got.P95Ms, tc.wantP95)
			}
		})
	}
}
