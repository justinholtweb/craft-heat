package validate

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"sort"
)

// Projection is the part of a Heat projection that validate compares against: for each number of
// simultaneous visitors, the throughput and 95th-percentile response time the model predicted.
//
// Two shapes are read, because two are in circulation. `craft heat/capacity --json` in Heat 5.0 wrote
// the model's own Projection::toArray() — rows of {users, throughput, p95Seconds}, with the think
// time under workload.thinkTimeSeconds. The shared Presenter that the console, MCP and GraphQL now
// all go through writes rows of {visitors, rps, p95Ms}, with the think time under assumptions. Either
// may also arrive wrapped in a run, under "projection". Whichever it is, it means the same thing.
type Projection struct {
	// Label names the traffic mix, when the file says.
	Label string
	// ThinkSeconds is the think time the projection assumed, when the file says.
	ThinkSeconds *float64
	// Rows are sorted by Users, ascending, with no duplicates.
	Rows []ProjectionRow
}

// ProjectionRow is one rung of the projected ladder.
type ProjectionRow struct {
	Users      float64
	Throughput float64
	// P95Ms is nil when the model's answer was "unbounded": a saturated system that completes no
	// requests keeps every one of them forever, and Heat writes that infinity as null.
	P95Ms *float64
}

// Prediction is what the projection says should happen at one population size.
type Prediction struct {
	Throughput float64  `json:"throughput"`
	P95Ms      *float64 `json:"p95Ms"`
	// Interpolated is true when the population fell between two of the projection's rungs rather
	// than on one.
	Interpolated bool `json:"interpolated"`
}

// ParseProjection reads a projection file.
func ParseProjection(data []byte) (*Projection, error) {
	var root map[string]any

	if err := json.Unmarshal(data, &root); err != nil {
		return nil, fmt.Errorf("the projection is not a JSON object: %w", err)
	}

	doc := root

	if _, ok := doc["rows"]; !ok {
		if inner, ok := root["projection"].(map[string]any); ok {
			doc = inner
		}
	}

	rawRows, ok := doc["rows"].([]any)
	if !ok || len(rawRows) == 0 {
		return nil, errors.New("the projection has no rows; use the output of `craft heat/capacity --json` or `php artisan heat:capacity --json`")
	}

	p := &Projection{}

	byUsers := map[float64]ProjectionRow{}

	for i, raw := range rawRows {
		row, ok := raw.(map[string]any)
		if !ok {
			return nil, fmt.Errorf("projection row %d is not an object", i+1)
		}

		users, ok := firstNumber(row, "users", "visitors")
		if !ok || users <= 0 {
			return nil, fmt.Errorf("projection row %d has no users or visitors count", i+1)
		}

		throughput, ok := firstNumber(row, "throughput", "rps")
		if !ok {
			return nil, fmt.Errorf("projection row %d has no throughput or rps", i+1)
		}

		r := ProjectionRow{Users: users, Throughput: throughput}

		if ms, ok := firstNumber(row, "p95Ms"); ok {
			r.P95Ms = &ms
		} else if s, ok := firstNumber(row, "p95Seconds"); ok {
			ms := s * 1000
			r.P95Ms = &ms
		}

		byUsers[users] = r
	}

	for _, r := range byUsers {
		p.Rows = append(p.Rows, r)
	}

	sort.Slice(p.Rows, func(i, j int) bool { return p.Rows[i].Users < p.Rows[j].Users })

	for _, holder := range []string{"workload", "assumptions"} {
		if obj, ok := doc[holder].(map[string]any); ok {
			if think, ok := firstNumber(obj, "thinkTimeSeconds"); ok && p.ThinkSeconds == nil {
				p.ThinkSeconds = &think
			}

			if label, ok := obj["label"].(string); ok && p.Label == "" {
				p.Label = label
			}
		}
	}

	if think, ok := firstNumber(doc, "thinkTimeSeconds"); ok && p.ThinkSeconds == nil {
		p.ThinkSeconds = &think
	}

	if p.Label == "" {
		switch mix := doc["mix"].(type) {
		case string:
			p.Label = mix
		case map[string]any:
			if label, ok := mix["label"].(string); ok {
				p.Label = label
			} else if handle, ok := mix["handle"].(string); ok {
				p.Label = handle
			}
		}
	}

	return p, nil
}

// At returns the prediction for a population size, interpolating linearly between the two rungs that
// bracket it.
//
// It refuses to extrapolate. Throughput flattens at the ceiling and response time turns sharply
// upward past it; a straight line drawn beyond the last rung would be wrong in exactly the region
// someone is validating. Outside the ladder the answer is nil, and the report says to project at
// the populations being tested.
//
// Between rungs the line slightly understates throughput below the knee, because the real curve is
// concave there. Projecting the same --users ladder that validate runs removes the question.
func (p *Projection) At(users int) *Prediction {
	n := float64(users)

	for i, row := range p.Rows {
		if row.Users == n {
			return &Prediction{Throughput: row.Throughput, P95Ms: row.P95Ms}
		}

		if row.Users > n {
			if i == 0 {
				return nil
			}

			lo := p.Rows[i-1]
			t := (n - lo.Users) / (row.Users - lo.Users)
			pred := &Prediction{
				Throughput:   lo.Throughput + t*(row.Throughput-lo.Throughput),
				Interpolated: true,
			}

			if lo.P95Ms != nil && row.P95Ms != nil {
				v := *lo.P95Ms + t*(*row.P95Ms-*lo.P95Ms)
				pred.P95Ms = &v
			}

			return pred
		}
	}

	return nil
}

func firstNumber(obj map[string]any, keys ...string) (float64, bool) {
	for _, key := range keys {
		if v, ok := obj[key].(float64); ok && !math.IsNaN(v) && !math.IsInf(v, 0) {
			return v, true
		}
	}

	return 0, false
}
