package main

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"

	keepiq "github.com/ConductionNL/keepiq/sdk/go"
)

// commandsOf returns the string literals of the case clauses of the switch in
// the named function of main.go: the commands that function dispatches.
func commandsOf(t *testing.T, fn string) []string {
	t.Helper()
	file, err := parser.ParseFile(token.NewFileSet(), "main.go", nil, 0)
	if err != nil {
		t.Fatal(err)
	}
	var out []string
	for _, decl := range file.Decls {
		f, ok := decl.(*ast.FuncDecl)
		if !ok || f.Name.Name != fn {
			continue
		}
		ast.Inspect(f.Body, func(n ast.Node) bool {
			if c, ok := n.(*ast.CaseClause); ok {
				for _, e := range c.List {
					if lit, ok := e.(*ast.BasicLit); ok && lit.Kind == token.STRING {
						s, _ := strconv.Unquote(lit.Value)
						out = append(out, s)
					}
				}
			}
			return true
		})
	}
	if len(out) == 0 {
		t.Fatalf("no commands found in %s", fn)
	}
	return out
}

// TestNoWriteCommandExistsInV1 holds the keepiq-cli spec's read-only promise:
// neither the top-level commands nor the ci subcommands offer a write.
func TestNoWriteCommandExistsInV1(t *testing.T) {
	writes := []string{"create", "add", "new", "edit", "update", "set", "put", "delete", "remove", "rm", "share"}
	for _, fn := range []string{"main", "cmdCI"} {
		for _, cmd := range commandsOf(t, fn) {
			for _, w := range writes {
				if strings.EqualFold(cmd, w) {
					t.Errorf("%s dispatches the write command %q", fn, cmd)
				}
			}
		}
	}
	got := strings.Join(commandsOf(t, "cmdCI"), ",")
	if got != "fetch,run" {
		t.Errorf("ci subcommands = %s, want fetch,run", got)
	}
}

// TestFetchDecryptWorksAgainstALeaseUnawareInstance: an instance whose
// discovery says nothing about leases and sends no lease headers still
// answers a CI fetch, and the CLI reads or renews no lease.
func TestFetchDecryptWorksAgainstALeaseUnawareInstance(t *testing.T) {
	f := loadMachineFixture(t)
	var mu sync.Mutex
	var paths []string
	mux := http.NewServeMux()
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		paths = append(paths, r.Method+" "+r.URL.Path)
		mu.Unlock()
		switch {
		case r.URL.Path == "/apps/keepiq/api/v1/app/.well-known/keepiq":
			_, _ = w.Write([]byte(`{"apiVersion":1,"tokenEndpoint":"/apps/keepiq/api/v1/app/token","assertion":{"alg":"RS256","audience":"keepiq"}}`))
		case r.URL.Path == "/apps/keepiq/api/v1/app/token":
			_, _ = w.Write([]byte(`{"access_token":"tok","token_type":"Bearer"}`))
		case strings.HasPrefix(r.URL.Path, "/apps/keepiq/api/v1/app/secrets/by-name/"):
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write(f.Envelope)
		default:
			http.NotFound(w, r)
		}
	})
	srv := httptest.NewServer(mux)
	t.Cleanup(srv.Close)

	c, err := keepiq.New(srv.URL, "app-cli-fixture", f.PrivateKeyPem)
	if err != nil {
		t.Fatal(err)
	}
	got, err := fetchDecrypt(c, "ci-fixture-db-password")
	if err != nil {
		t.Fatalf("fetchDecrypt: %v", err)
	}
	if got.Key != f.Plaintext["key"] {
		t.Fatalf("value = %q, want %q", got.Key, f.Plaintext["key"])
	}
	if got.Lease != nil {
		t.Fatalf("lease = %+v, want none", got.Lease)
	}
	mu.Lock()
	defer mu.Unlock()
	for _, p := range paths {
		if strings.Contains(strings.ToLower(p), "lease") {
			t.Errorf("the CLI asked the server about a lease: %s", p)
		}
	}
}

// TestCIRunPutsTheSecretInTheChildEnvironmentOnly runs `keepiq ci run <name> --
// <cmd>`: the child sees KEEPIQ_<NAME> with the decrypted value, and no file
// under the working directory, HOME or TMPDIR holds the value afterwards.
func TestCIRunPutsTheSecretInTheChildEnvironmentOnly(t *testing.T) {
	f := loadMachineFixture(t)
	srv := stubKeepiq(t, f.Envelope)
	root := t.TempDir()
	for _, d := range []string{"work", "home", "tmp"} {
		if err := os.Mkdir(filepath.Join(root, d), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	t.Chdir(filepath.Join(root, "work"))
	t.Setenv("HOME", filepath.Join(root, "home"))
	t.Setenv("TMPDIR", filepath.Join(root, "tmp"))
	t.Setenv("KEEPIQ_URL", srv.URL)
	t.Setenv("KEEPIQ_APP_ID", "app-cli-fixture")
	t.Setenv("KEEPIQ_APP_KEY", f.PrivateKeyPem)
	t.Setenv("KEEPIQ_APP_KEY_FILE", "")
	t.Setenv("WANT_VALUE", f.Plaintext["key"])

	// The child exits 0 only when it sees the decrypted value under the derived name.
	err := cmdCIRun([]string{"ci-fixture-db-password", "--", "sh", "-c", `test "$KEEPIQ_CI_FIXTURE_DB_PASSWORD" = "$WANT_VALUE" && test -z "$KEEPIQ_APP_KEY"`})
	if err != nil {
		t.Fatalf("ci run: the child did not see the secret (or saw the application key): %v", err)
	}
	_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, werr error) error {
		if werr != nil || d.IsDir() {
			return werr
		}
		if data, rerr := os.ReadFile(p); rerr == nil && strings.Contains(string(data), f.Plaintext["key"]) {
			t.Errorf("%s holds the decrypted value", p)
		}
		return nil
	})
}
