# Builds heat-load.
#
# The binaries are static (CGO_ENABLED=0), so one file per platform runs anywhere that platform does,
# with nothing to install alongside it: the point of heat-load is that it can be copied onto a machine
# that is not the one being measured and simply run.
#
# No Go on the host? Build in Docker:
#   docker run --rm -v "$PWD":/src -w /src golang:1.26 make dist

VERSION ?= 1.0.0
PLATFORMS := linux/amd64 linux/arm64 darwin/arm64 darwin/amd64 windows/amd64
LDFLAGS := -s -w -X main.version=$(VERSION)

.PHONY: all build test dist clean

all: test build

## build: heat-load for this machine, in ./heat-load
build:
	CGO_ENABLED=0 go build -trimpath -ldflags "$(LDFLAGS)" -o heat-load ./cmd/heat-load

## test: formatting, vet and the race-enabled test suite
test:
	@test -z "$$(gofmt -l .)" || { echo "gofmt needed:"; gofmt -l .; exit 1; }
	go vet ./...
	go test -race ./...

## dist: every supported platform into dist/, with SHA-256 checksums
dist:
	@mkdir -p dist
	@for platform in $(PLATFORMS); do \
		os=$${platform%/*}; arch=$${platform#*/}; \
		ext=""; [ "$$os" = "windows" ] && ext=".exe"; \
		out="dist/heat-load-$(VERSION)-$$os-$$arch$$ext"; \
		echo "building $$out"; \
		CGO_ENABLED=0 GOOS=$$os GOARCH=$$arch go build -trimpath -ldflags "$(LDFLAGS)" -o "$$out" ./cmd/heat-load || exit 1; \
	done
	@cd dist && if command -v sha256sum >/dev/null; then sha256sum heat-load-* > SHA256SUMS; else shasum -a 256 heat-load-* > SHA256SUMS; fi
	@echo "checksums in dist/SHA256SUMS"

## clean: remove build output
clean:
	rm -rf dist heat-load heat-load.exe
