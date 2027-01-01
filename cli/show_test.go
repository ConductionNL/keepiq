package main

import (
	"crypto/rand"
	"crypto/rsa"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/ConductionNL/keepiq/sdk/go/client"
	dcrypto "github.com/ConductionNL/keepiq/sdk/go/crypto"
)

// keepiq-cli "Show decrypts a secret in-process": `show` fetches only
// ciphertext and decrypts it with the unlocked suite key in this process; no
// request carries a plaintext value and no answer holds one.
func TestShowFetchesCiphertextAndDecryptsInProcess(t *testing.T) {
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	const password, login = "s3cr3t-db-pass", "deploy"
	encKey, err := dcrypto.EncryptField(password, &key.PublicKey)
	if err != nil {
		t.Fatal(err)
	}
	encLogin, err := dcrypto.EncryptField(login, &key.PublicKey)
	if err != nil {
		t.Fatal(err)
	}

	var seen []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		seen = append(seen, r.Method+" "+r.URL.Path+" "+string(body))
		answer, _ := json.Marshal(map[string]string{"id": "s1", "name": "Database", "url": "https://db.example", "key": encKey, "login": encLogin})
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write(answer)
		if strings.Contains(string(answer), password) || strings.Contains(string(answer), login) {
			t.Errorf("the server answered a plaintext value")
		}
	}))
	defer srv.Close()

	c := client.New(srv.URL)
	c.WithAppPassword("alice", "app-pass")
	s, err := c.GetSecret("s1")
	if err != nil {
		t.Fatal(err)
	}
	fields := decryptSecret(s, &dcrypto.UnlockedSuite{Key: key})

	if fields["key"] != password || fields["login"] != login {
		t.Fatalf("want the values decrypted in process, got %v", fields)
	}
	if len(seen) != 1 || !strings.HasPrefix(seen[0], "GET /apps/keepiq/api/v1/secrets/s1 ") {
		t.Fatalf("want one GET of the secret, got %q", seen)
	}
	for _, req := range seen {
		if strings.Contains(req, password) || strings.Contains(req, login) {
			t.Fatalf("a request carried a plaintext value: %q", req)
		}
	}
}
