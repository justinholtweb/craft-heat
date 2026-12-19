// Package httpx holds the small pieces of HTTP handling the measurement pass and validate share:
// how a failure is described, and how one request's timing is broken down.
package httpx

import (
	"context"
	"crypto/tls"
	"errors"
	"net"
	"net/http"
	"net/http/httptrace"
	"net/url"
	"strings"
	"time"
	"unicode/utf8"
)

// MaxReasonLength is how long a failure reason may be, in characters. It matches PHP's
// Measure::describe() so that a tally built from heat-load results reads the same as one built by
// the PHP client.
const MaxReasonLength = 160

// Describe turns a transport error into a failure reason short enough to tally and specific enough
// to act on.
//
// Go wraps every client error in a *url.Error whose message starts with the method and the full URL.
// That prefix is dropped: the cache-busted URLs differ on every request, so keeping it would turn a
// hundred identical timeouts into a hundred different reasons, which is the exact thing the tally
// exists to prevent. What is left is the cause — "dial tcp: lookup example.test: no such host" —
// cut to its first line and 160 characters, as PHP does.
func Describe(err error) string {
	if err == nil {
		return ""
	}

	var ue *url.Error
	if errors.As(err, &ue) && ue.Err != nil {
		err = ue.Err
	}

	message := err.Error()

	if i := strings.IndexAny(message, "\r\n"); i >= 0 {
		message = message[:i]
	}

	message = strings.TrimSpace(message)

	if utf8.RuneCountInString(message) > MaxReasonLength {
		runes := []rune(message)
		message = string(runes[:MaxReasonLength])
	}

	return message
}

// IsTimeout reports whether a transport error was the client giving up waiting.
func IsTimeout(err error) bool {
	if err == nil {
		return false
	}

	if errors.Is(err, context.DeadlineExceeded) {
		return true
	}

	var ne net.Error

	return errors.As(err, &ne) && ne.Timeout()
}

// Trace is where one request's time went, from the client's side.
//
// It is reported alongside the server's own figures rather than instead of them. Heat's model runs
// on what the server says the request cost; this is what lets somebody see, when the client's total
// is far above the server's, whether the difference was DNS, the TLS handshake or the network.
type Trace struct {
	DNSMs     float64 `json:"dnsMs"`
	ConnectMs float64 `json:"connectMs"`
	TLSMs     float64 `json:"tlsMs"`
	TTFBMs    float64 `json:"ttfbMs"`
	Reused    bool    `json:"reused"`
}

// Recorder collects a Trace for a single request.
type Recorder struct {
	start                time.Time
	dnsStart, dnsDone    time.Time
	connStart, connDone  time.Time
	tlsStart, tlsDone    time.Time
	firstByte            time.Time
	reused, gotConnFired bool
}

// Attach starts the clock and returns a context that records into r.
func (r *Recorder) Attach(ctx context.Context) context.Context {
	r.start = time.Now()

	return httptrace.WithClientTrace(ctx, &httptrace.ClientTrace{
		DNSStart: func(httptrace.DNSStartInfo) { r.dnsStart = time.Now() },
		DNSDone:  func(httptrace.DNSDoneInfo) { r.dnsDone = time.Now() },
		ConnectStart: func(string, string) {
			// With several addresses Go may race more than one dial. The first start and the last
			// finish bound the time spent connecting, which is the number anyone wants.
			if r.connStart.IsZero() {
				r.connStart = time.Now()
			}
		},
		ConnectDone:          func(string, string, error) { r.connDone = time.Now() },
		TLSHandshakeStart:    func() { r.tlsStart = time.Now() },
		TLSHandshakeDone:     func(tls.ConnectionState, error) { r.tlsDone = time.Now() },
		GotConn:              func(info httptrace.GotConnInfo) { r.reused, r.gotConnFired = info.Reused, true },
		GotFirstResponseByte: func() { r.firstByte = time.Now() },
	})
}

// Start is when Attach was called.
func (r *Recorder) Start() time.Time {
	return r.start
}

// Trace returns what was recorded. Phases that did not happen (DNS and connect on a reused
// connection, TLS on plain HTTP) are zero.
func (r *Recorder) Trace() *Trace {
	if !r.gotConnFired && r.firstByte.IsZero() {
		return nil
	}

	return &Trace{
		DNSMs:     span(r.dnsStart, r.dnsDone),
		ConnectMs: span(r.connStart, r.connDone),
		TLSMs:     span(r.tlsStart, r.tlsDone),
		TTFBMs:    span(r.start, r.firstByte),
		Reused:    r.reused,
	}
}

func span(from, to time.Time) float64 {
	if from.IsZero() || to.IsZero() || to.Before(from) {
		return 0
	}

	return Ms(to.Sub(from))
}

// Ms converts a duration to milliseconds, rounded to the microsecond. Finer than that is noise.
func Ms(d time.Duration) float64 {
	return float64(d.Round(time.Microsecond).Microseconds()) / 1000
}

// SetHeaders copies headers onto a request, honouring Host, which net/http takes from a field rather
// than the header map.
func SetHeaders(req *http.Request, headers map[string]string) {
	for name, value := range headers {
		if strings.EqualFold(name, "Host") {
			req.Host = value

			continue
		}

		req.Header.Set(name, value)
	}
}

// NoRedirects is a CheckRedirect that hands back the redirect itself.
//
// A redirect is measured as what it is. Following it would attach the cost of a different page to
// the URL that was asked for, and the PHP client never followed one either.
func NoRedirects(*http.Request, []*http.Request) error {
	return http.ErrUseLastResponse
}

// Dialer returns a dialer with the given connect timeout.
func Dialer(connectTimeout time.Duration) *net.Dialer {
	return &net.Dialer{Timeout: connectTimeout, KeepAlive: 30 * time.Second}
}
