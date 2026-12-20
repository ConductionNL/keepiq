package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// vault-policies "The CLI gets the same answer": under the two-factor policy
// the server sends the suite without its wrapped key and with unlockBlocked
// two_factor_required; `keepiq list` with an app password exits with an error
// naming two_factor_required, and asks for no secret.
//
// @spec openspec/specs/vault-policies/spec.md#scenario-the-cli-gets-the-same-answer
func TestListExitsNamingTwoFactorRequired(t *testing.T) {
	var paths []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.URL.Path)
		w.Header().Set("Content-Type", "application/json")
		if r.URL.Path == "/apps/keepiq/api/v1/suites" {
			_, _ = w.Write([]byte(`[{"id":"s1","status":"active","certificate":"C","unlockBlocked":"two_factor_required"}]`))
			return
		}
		http.NotFound(w, r)
	}))
	defer srv.Close()

	home := t.TempDir()
	cfgDir := filepath.Join(home, "keepiq")
	if err := os.MkdirAll(cfgDir, 0o700); err != nil {
		t.Fatal(err)
	}
	cfg, _ := json.Marshal(config{URL: srv.URL, User: "frank", AppPassword: "app-pass"})
	if err := os.WriteFile(filepath.Join(cfgDir, "config.json"), cfg, 0o600); err != nil {
		t.Fatal(err)
	}

	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, os.Args[0], "list")
	cmd.Env = append(os.Environ(), "KEEPIQ_TEST_RUN_MAIN=1", "XDG_CONFIG_HOME="+home, "HOME="+home)
	cmd.Stdin = strings.NewReader("master password\n")
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	err := cmd.Run()

	var exit *exec.ExitError
	if !errors.As(err, &exit) || exit.ExitCode() != 1 {
		t.Fatalf("want exit code 1, got %v (stderr %q)", err, stderr.String())
	}
	if !strings.Contains(stderr.String(), "two_factor_required") {
		t.Fatalf("the error does not name two_factor_required: %q", stderr.String())
	}
	for _, p := range paths {
		if strings.Contains(p, "/secrets") {
			t.Fatalf("asked for secrets after the refusal: %v", paths)
		}
	}
}
