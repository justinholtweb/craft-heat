package runner

import (
	"encoding/json"
	"io"
	"sync"

	"github.com/justinholtweb/craft-heat/loadgen/internal/httpx"
)

// The results stream is JSON Lines: one event per line, in the order things happened, flushed as
// each one is written. Heat reads them as they arrive, so a pass that is killed halfway still leaves
// behind everything it measured up to that point.
//
// Field order in these structs is the order on the wire. Fields that can be absent are pointers
// without omitempty, so they are written as null rather than left out: a reader in another
// language should never have to wonder whether a missing key means "none" or "this build forgot".

// StartEvent opens the stream.
type StartEvent struct {
	Type      string `json:"type"`
	PlanID    string `json:"planId"`
	HeatLoad  string `json:"heatLoad"`
	StartedAt string `json:"startedAt"`
}

// SessionEvent is one request made while signing the throwaway account in.
type SessionEvent struct {
	Type     string  `json:"type"`
	Scenario string  `json:"scenario"`
	Step     string  `json:"step"`
	Status   *int    `json:"status"`
	ClientMs float64 `json:"clientMs"`
	Error    *string `json:"error"`
}

// SampleEvent is one measured (or warmup) request.
type SampleEvent struct {
	Type     string       `json:"type"`
	Scenario string       `json:"scenario"`
	Mode     string       `json:"mode"`
	URL      string       `json:"url"`
	Status   *int         `json:"status"`
	ClientMs float64      `json:"clientMs"`
	Metrics  *string      `json:"metrics"`
	Warmup   bool         `json:"warmup"`
	Error    *string      `json:"error"`
	Trace    *httpx.Trace `json:"trace"`
}

// SkipEvent says a phase did not run, and why.
type SkipEvent struct {
	Type     string `json:"type"`
	Scenario string `json:"scenario"`
	Reason   string `json:"reason"`
}

// StopEvent says the budget ran out. It is followed only by the end event.
type StopEvent struct {
	Type    string `json:"type"`
	Reason  string `json:"reason"`
	Message string `json:"message"`
}

// EndEvent closes the stream with the pass's totals.
type EndEvent struct {
	Type            string         `json:"type"`
	Requests        int            `json:"requests"`
	Failures        int            `json:"failures"`
	FailureReasons  map[string]int `json:"failureReasons"`
	DurationSeconds float64        `json:"durationSeconds"`
}

// Stop reasons, matching the three ways PHP's Measure::outOfBudget() can end a pass.
const (
	StopMaxRequests   = "maxRequests"
	StopMaxRunSeconds = "maxRunSeconds"
	StopErrorRate     = "errorRate"
)

// emitter writes events one line at a time.
type emitter struct {
	mu  sync.Mutex
	enc *json.Encoder
	err error
}

func newEmitter(w io.Writer) *emitter {
	enc := json.NewEncoder(w)
	// URLs and error messages are written as they are; "&" escaped as \u0026 is valid JSON but
	// needlessly hard to read in a results file somebody may open by hand.
	enc.SetEscapeHTML(false)

	return &emitter{enc: enc}
}

func (e *emitter) emit(v any) {
	e.mu.Lock()
	defer e.mu.Unlock()

	if e.err != nil {
		return
	}

	// Encode writes the value and its newline in a single Write, so a reader never sees half a line.
	e.err = e.enc.Encode(v)
}

func ptr[T any](v T) *T {
	return &v
}
