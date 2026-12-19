package httpx

import (
	"context"
	"errors"
	"net/url"
	"strings"
	"testing"
)

func TestDescribe(t *testing.T) {
	long := strings.Repeat("é", 200)

	cases := []struct {
		name string
		err  error
		want string
	}{
		{"nil", nil, ""},
		{"url error loses its URL", &url.Error{Op: "Get", URL: "https://example.com/?heat=abc", Err: errors.New("dial tcp: lookup example.com: no such host")}, "dial tcp: lookup example.com: no such host"},
		{"first line only", errors.New("  cURL error 60: SSL certificate problem\nfull request follows\nmore"), "cURL error 60: SSL certificate problem"},
		{"windows line endings", errors.New("broken\r\nrest"), "broken"},
		{"160 characters, not bytes", errors.New(long), strings.Repeat("é", 160)},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if got := Describe(tc.err); got != tc.want {
				t.Errorf("Describe() = %q, want %q", got, tc.want)
			}
		})
	}
}

func TestIsTimeout(t *testing.T) {
	cases := []struct {
		err  error
		want bool
	}{
		{nil, false},
		{errors.New("connection refused"), false},
		{context.DeadlineExceeded, true},
		{&url.Error{Op: "Get", URL: "x", Err: context.DeadlineExceeded}, true},
	}

	for _, tc := range cases {
		if got := IsTimeout(tc.err); got != tc.want {
			t.Errorf("IsTimeout(%v) = %t, want %t", tc.err, got, tc.want)
		}
	}
}
