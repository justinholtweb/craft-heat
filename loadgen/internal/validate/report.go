package validate

import (
	"context"
	"fmt"
	"io"
	"strings"
	"text/tabwriter"
	"time"
)

// Warn prints what is about to happen, naming the host and the peak population.
//
// The measurement pass is safe to point at production because it sends a few dozen requests one at a
// time. This is not that. It is deliberately the kind of traffic the pass avoids, and the person
// running it should see, in words, exactly how much of it is about to go where.
func Warn(w io.Writer, cfg Config) {
	peak := 0
	for _, n := range cfg.Users {
		peak = max(peak, n)
	}

	total := time.Duration(len(cfg.Users)) * cfg.Step

	fmt.Fprintf(w, "\nheat-load validate is a load test.\n\n")
	fmt.Fprintf(w, "It is about to send real, unmeasured traffic to %s: up to %d simultaneous virtual visitors, in %d step(s) of %s (%s in all).\n",
		cfg.Site.Host, peak, len(cfg.Users), cfg.Step, total)
	fmt.Fprintf(w, "Unlike Heat’s measurement pass, this will be noticed: by the site, by anyone using it, and possibly by your host. "+
		"Run it against staging, or against production at a quiet hour and with the owner’s agreement.\n\n")
}

// Countdown waits the given number of seconds, printing each one, so there is time to read the
// warning and press Ctrl-C. It returns false if ctx was cancelled first, in which case nothing has
// been sent.
func Countdown(ctx context.Context, w io.Writer, secs int) bool {
	fmt.Fprint(w, "Press Ctrl-C to cancel. Starting in")

	for i := secs; i > 0; i-- {
		fmt.Fprintf(w, " %d…", i)

		select {
		case <-ctx.Done():
			fmt.Fprintln(w, " cancelled. Nothing was sent.")

			return false
		case <-time.After(time.Second):
		}
	}

	fmt.Fprintln(w, " go.")

	return true
}

// WriteTable prints the report for a person to read.
//
// Every figure is a word or a number; nothing depends on colour, so it reads the same piped into a
// file, in a screen reader, or on a terminal that has none.
func WriteTable(w io.Writer, r Report) {
	fmt.Fprintf(w, "\nValidation of %s\n", r.Site)
	fmt.Fprintf(w, "Closed population, exponential think time averaging %s, %s per step, paths: %s\n\n",
		seconds(r.ThinkSeconds), seconds(r.StepSeconds), strings.Join(r.Paths, ", "))

	tw := tabwriter.NewWriter(w, 0, 0, 2, ' ', tabwriter.AlignRight)

	header := "users\trequests\treq/s\tp50\tp95\tp99\terrors\ttimeouts\t"
	if r.Projection != nil {
		header += "predicted req/s\tpredicted p95\tobserved vs predicted\t"
	}

	fmt.Fprintln(tw, header)

	for _, s := range r.Steps {
		users := fmt.Sprintf("%d", s.Users)
		if s.Interrupted {
			users += " (partial)"
		}

		line := fmt.Sprintf("%s\t%d\t%.2f\t%s\t%s\t%s\t%s\t%d\t",
			users, s.Requests, s.Throughput,
			duration(s.P50Ms), duration(s.P95Ms), duration(s.P99Ms),
			errorCell(s), s.Timeouts)

		if r.Projection != nil {
			if s.Predicted == nil {
				line += "outside projection\t—\t—\t"
			} else {
				line += fmt.Sprintf("%.2f\t%s\t%s\t", s.Predicted.Throughput, unbounded(s.Predicted.P95Ms), ratio(s.Throughput, s.Predicted.Throughput))
			}
		}

		fmt.Fprintln(tw, line)
	}

	tw.Flush()

	fmt.Fprintln(w)
	fmt.Fprintln(w, "req/s, p50, p95 and p99 cover successful requests only: a fast error is not a page served.")

	if r.Projection != nil {
		if r.Projection.Label != "" {
			fmt.Fprintf(w, "Compared against the projection for “%s”.\n", r.Projection.Label)
		}

		fmt.Fprintln(w, "Between the projection’s rows the prediction is interpolated; outside them it is not given.")

		if r.Projection.ThinkMismatch && r.Projection.ThinkSeconds != nil {
			fmt.Fprintf(w, "Warning: the projection assumed %s of think time and this run used %s, so the comparison is not like for like. "+
				"Re-project with the same think time, or re-run with --think %s.\n",
				seconds(*r.Projection.ThinkSeconds), seconds(r.ThinkSeconds), seconds(*r.Projection.ThinkSeconds))
		}

		fmt.Fprintln(w, "The projection models a mix of visitors, some signed in; validate sends anonymous requests to the paths given, so expect it to be the gentler of the two.")
	}

	if r.Interrupted {
		fmt.Fprintln(w, "Interrupted: the last step is partial and the rest did not run.")
	}
}

func errorCell(s Step) string {
	if s.Requests == 0 {
		return "0"
	}

	return fmt.Sprintf("%d (%.0f%%)", s.Errors, s.ErrorRate*100)
}

func ratio(observed, predicted float64) string {
	if predicted <= 0 {
		return "—"
	}

	return fmt.Sprintf("%.0f%%", observed/predicted*100)
}

// duration formats milliseconds the way Heat's console does: "182ms" below a second, "1.24s" above.
func duration(ms *float64) string {
	if ms == nil {
		return "—"
	}

	if *ms >= 1000 {
		return fmt.Sprintf("%.2fs", *ms/1000)
	}

	return fmt.Sprintf("%.0fms", *ms)
}

func unbounded(ms *float64) string {
	if ms == nil {
		return "unbounded"
	}

	return duration(ms)
}

func seconds(s float64) string {
	return (time.Duration(s * float64(time.Second))).String()
}
