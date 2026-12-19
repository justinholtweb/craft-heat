package runner

import (
	"fmt"
	"strconv"
	"strings"
)

// lookup resolves an RFC 6901 JSON Pointer against a decoded JSON document.
//
// The plan names values in responses by pointer rather than by a Craft-specific field name so that
// the same binary signs in to Craft 5 (where the CSRF token is at /csrfTokenValue) and to anything
// else, without heat-load having to know which it is talking to.
func lookup(doc any, pointer string) (any, error) {
	if pointer == "" {
		return doc, nil
	}

	if !strings.HasPrefix(pointer, "/") {
		return nil, fmt.Errorf("JSON Pointer %q does not start with /", pointer)
	}

	current := doc

	for _, token := range strings.Split(pointer[1:], "/") {
		token = strings.ReplaceAll(strings.ReplaceAll(token, "~1", "/"), "~0", "~")

		switch node := current.(type) {
		case map[string]any:
			next, ok := node[token]
			if !ok {
				return nil, fmt.Errorf("the response has no %q", pointer)
			}

			current = next
		case []any:
			index, err := strconv.Atoi(token)
			if err != nil || index < 0 || index >= len(node) || (len(token) > 1 && token[0] == '0') {
				return nil, fmt.Errorf("the response has no %q", pointer)
			}

			current = node[index]
		default:
			return nil, fmt.Errorf("the response has no %q", pointer)
		}
	}

	return current, nil
}
