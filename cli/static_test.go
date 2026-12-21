package main

import (
	"debug/elf"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

// TestBinaryRunsWithNoRuntimeDependency builds the CLI the way the release
// does (CGO_ENABLED=0), proves the result is a static executable with no
// dynamic loader, and runs it with an empty environment and no PATH, as on a
// clean base image with no PHP or Node.
func TestBinaryRunsWithNoRuntimeDependency(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("the static-ELF check reads a Linux binary")
	}
	goTool, err := exec.LookPath("go")
	if err != nil {
		t.Skip("no go tool to build the binary with")
	}

	binary := filepath.Join(t.TempDir(), "keepiq")
	build := exec.Command(goTool, "build", "-o", binary, ".")
	build.Env = append(os.Environ(), "CGO_ENABLED=0")
	if out, err := build.CombinedOutput(); err != nil {
		t.Fatalf("build failed: %v\n%s", err, out)
	}

	file, err := elf.Open(binary)
	if err != nil {
		t.Fatalf("not an ELF binary: %v", err)
	}
	defer file.Close()
	for _, prog := range file.Progs {
		if prog.Type == elf.PT_INTERP {
			t.Fatal("the binary asks for a dynamic loader, so it is not statically linked")
		}
	}
	if libs, err := file.ImportedLibraries(); err != nil || len(libs) != 0 {
		t.Fatalf("the binary imports shared libraries %v (err %v)", libs, err)
	}

	run := exec.Command(binary, "help")
	run.Env = []string{}
	out, err := run.CombinedOutput()
	if err != nil {
		t.Fatalf("running with an empty environment failed: %v\n%s", err, out)
	}
	if !strings.Contains(strings.ToLower(string(out)), "keepiq") {
		t.Fatalf("help did not name the program:\n%s", out)
	}
}
