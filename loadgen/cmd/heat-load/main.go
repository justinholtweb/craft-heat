// Command heat-load is the HTTP client for Heat's measurement pass, and a way to check Heat's
// prediction against real traffic.
//
//	heat-load run [--plan FILE|-] [--out FILE]
//	heat-load validate --site URL --users 10,25,50 --think 5s --step 60s [--paths /,/about]
//	                   [--projection FILE] [--max-users 500] [--yes] [--json]
//	heat-load version
//
// `run` executes a plan Heat wrote and streams results back as JSON Lines; it is what Heat spawns
// locally, and what somebody runs by hand on another machine. `validate` is a separate thing
// entirely: the only mode that sends concurrent traffic, never part of the pass. See README.md.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/url"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/justinholtweb/craft-heat/loadgen/internal/plan"
	"github.com/justinholtweb/craft-heat/loadgen/internal/runner"
	"github.com/justinholtweb/craft-heat/loadgen/internal/validate"
)

// version is set at build time with -ldflags "-X main.version=…". The default is the release this
// source describes, so that `go build` without the Makefile still reports something Heat can read.
var version = "1.0.0"

// Exit codes. Heat reads these, so they are part of the protocol; see PROTOCOL.md.
const (
	exitOK          = 0
	exitUsage       = 2
	exitPlan        = 3
	exitUnreachable = 4
	// exitInterrupted is the shell's convention for "stopped by Ctrl-C". The output written before
	// the signal is complete and valid; the pass or validation is not.
	exitInterrupted = 130
	// exitIO is for output that could not be written — a closed pipe, a full disk.
	exitIO = 1
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	os.Exit(dispatch(ctx, os.Args[1:], os.Stdin, os.Stdout, os.Stderr))
}

func dispatch(ctx context.Context, args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) == 0 {
		usage(stderr)

		return exitUsage
	}

	switch args[0] {
	case "run":
		return cmdRun(ctx, args[1:], stdin, stdout, stderr)
	case "validate":
		return cmdValidate(ctx, args[1:], stdout, stderr)
	case "version", "--version", "-version":
		fmt.Fprintf(stdout, "heat-load %s\n", version)

		return exitOK
	case "help", "--help", "-help", "-h":
		usage(stdout)

		return exitOK
	default:
		fmt.Fprintf(stderr, "heat-load: unknown command %q\n\n", args[0])
		usage(stderr)

		return exitUsage
	}
}

func usage(w io.Writer) {
	fmt.Fprint(w, `heat-load — the HTTP client for Heat's measurement pass.

Usage:
  heat-load run [--plan FILE|-] [--out FILE]
      Execute a plan exported by Heat. Reads the plan from stdin by default and
      writes JSON Lines results to stdout.

  heat-load validate --site URL --users 10,25,50 [--think 5s] [--step 60s]
                     [--paths /,/about] [--projection FILE] [--max-users 500]
                     [--yes] [--json]
      Put a real population of visitors on a site and compare what happens with
      Heat's projection. This is a load test. It is never part of the pass.

  heat-load version
      Print the version.
`)
}

// cmdRun executes a plan.
func cmdRun(ctx context.Context, args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("run", flag.ContinueOnError)
	fs.SetOutput(stderr)

	planPath := fs.String("plan", "-", "plan file, or - for stdin")
	outPath := fs.String("out", "-", "results file, or - for stdout")

	if err := fs.Parse(args); err != nil {
		return exitUsage
	}

	if fs.NArg() > 0 {
		fmt.Fprintf(stderr, "heat-load run: unexpected argument %q\n", fs.Arg(0))

		return exitUsage
	}

	in := stdin

	if *planPath != "-" {
		f, err := os.Open(*planPath)
		if err != nil {
			fmt.Fprintf(stderr, "heat-load run: %v\n", err)

			return exitUsage
		}

		defer f.Close()
		in = f
	}

	p, err := plan.Read(in, time.Now())
	if err != nil {
		fmt.Fprintf(stderr, "heat-load run: %v\n", err)

		return exitPlan
	}

	out := stdout

	if *outPath != "-" {
		// 0600: results carry no credentials, but they do describe the site in some detail, and
		// nothing about them needs to be readable by anyone but whoever ran the pass.
		f, err := os.OpenFile(*outPath, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
		if err != nil {
			fmt.Fprintf(stderr, "heat-load run: %v\n", err)

			return exitUsage
		}

		defer f.Close()
		out = f
	}

	// Progress goes to stderr only when a person is watching. When Heat spawns the binary it
	// captures stderr as the failure message, and a page of progress lines would bury the one line
	// that says what went wrong.
	var log io.Writer
	if isTerminal(stderr) {
		log = stderr
		fmt.Fprintf(stderr, "Plan %s (%s, %s), expires %s.\n",
			p.ID, orUnknown(p.Generator), orUnknown(p.Environment), p.ExpiresAt.Local().Format(time.RFC1123))
	}

	result, err := runner.Run(ctx, p, runner.Options{Version: version, Out: out, Log: log})
	if err != nil {
		fmt.Fprintf(stderr, "heat-load run: %v\n", err)

		return exitIO
	}

	switch {
	case result.Interrupted:
		return exitInterrupted
	case result.Unreachable():
		fmt.Fprintln(stderr, "heat-load run: could not reach the site at all — every request failed before any response came back.")

		return exitUnreachable
	}

	return exitOK
}

// cmdValidate runs a closed-population load test.
func cmdValidate(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("validate", flag.ContinueOnError)
	fs.SetOutput(stderr)

	site := fs.String("site", "", "site URL, e.g. https://example.com")
	users := fs.String("users", "", "comma-separated population sizes, e.g. 10,25,50")
	think := fs.Duration("think", 5*time.Second, "mean think time between one page and the next")
	step := fs.Duration("step", 60*time.Second, "how long each population runs")
	paths := fs.String("paths", "/", "comma-separated paths to request, round-robin")
	projection := fs.String("projection", "", "JSON from `craft heat/capacity --json` to compare against")
	maxUsers := fs.Int("max-users", 500, "refuse any population above this")
	yes := fs.Bool("yes", false, "skip the five-second countdown")
	asJSON := fs.Bool("json", false, "write the report as JSON on stdout")

	if err := fs.Parse(args); err != nil {
		return exitUsage
	}

	cfg, err := validateConfig(*site, *users, *paths, *think, *step, *maxUsers)
	if err != nil {
		fmt.Fprintf(stderr, "heat-load validate: %v\n", err)

		return exitUsage
	}

	if *projection != "" {
		data, err := os.ReadFile(*projection)
		if err == nil {
			cfg.Projection, err = validate.ParseProjection(data)
		}

		if err != nil {
			fmt.Fprintf(stderr, "heat-load validate: %v\n", err)

			return exitUsage
		}
	}

	cfg.Version = version
	cfg.UserAgent = "Heat/5.0 (+capacity validation; heat-load " + version + ")"
	cfg.Timeout = 30 * time.Second
	cfg.ConnectTimeout = 10 * time.Second
	cfg.Log = stderr

	validate.Warn(stderr, cfg)

	if !*yes && !validate.Countdown(ctx, stderr, 5) {
		return exitInterrupted
	}

	report := validate.Run(ctx, cfg)

	if *asJSON {
		enc := json.NewEncoder(stdout)
		enc.SetIndent("", "  ")
		enc.SetEscapeHTML(false)

		if err := enc.Encode(report); err != nil {
			fmt.Fprintf(stderr, "heat-load validate: %v\n", err)

			return exitIO
		}

		validate.WriteTable(stderr, report)
	} else {
		validate.WriteTable(stdout, report)
	}

	switch {
	case report.Interrupted:
		return exitInterrupted
	case len(report.Steps) > 0 && !report.Responses():
		fmt.Fprintln(stderr, "heat-load validate: could not reach the site at all — no request got a response.")

		return exitUnreachable
	}

	return exitOK
}

func validateConfig(site, users, paths string, think, step time.Duration, maxUsers int) (validate.Config, error) {
	var cfg validate.Config

	if site == "" {
		return cfg, errors.New("--site is required")
	}

	u, err := parseSite(site)
	if err != nil {
		return cfg, err
	}

	cfg.Site = u

	if strings.TrimSpace(users) == "" {
		return cfg, errors.New("--users is required: say how many simultaneous visitors to try, e.g. --users 10,25,50")
	}

	for _, part := range strings.Split(users, ",") {
		n, err := strconv.Atoi(strings.TrimSpace(part))
		if err != nil || n < 1 {
			return cfg, fmt.Errorf("--users: %q is not a positive whole number", part)
		}

		// The cap is a guard against a typo turning 50 into 5000. It is not a statement about what
		// the site can take; raise it with --max-users when the larger number is meant.
		if n > maxUsers {
			return cfg, fmt.Errorf("--users: %d is above --max-users (%d); raise --max-users if you really mean it", n, maxUsers)
		}

		cfg.Users = append(cfg.Users, n)
	}

	for _, part := range strings.Split(paths, ",") {
		if part = strings.TrimSpace(part); part != "" {
			cfg.Paths = append(cfg.Paths, part)
		}
	}

	if len(cfg.Paths) == 0 {
		cfg.Paths = []string{"/"}
	}

	if think < 0 {
		return cfg, errors.New("--think cannot be negative")
	}

	if step <= 0 {
		return cfg, errors.New("--step must be above zero")
	}

	cfg.Think = think
	cfg.Step = step

	return cfg, nil
}

func parseSite(raw string) (*url.URL, error) {
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return nil, fmt.Errorf("--site: %q is not an absolute http or https URL", raw)
	}

	if u.Path == "" {
		u.Path = "/"
	}

	return u, nil
}

// isTerminal reports whether w is an interactive terminal, using only the standard library.
func isTerminal(w io.Writer) bool {
	f, ok := w.(*os.File)
	if !ok {
		return false
	}

	info, err := f.Stat()

	return err == nil && info.Mode()&os.ModeCharDevice != 0
}

func orUnknown(s string) string {
	if s == "" {
		return "unknown"
	}

	return s
}
