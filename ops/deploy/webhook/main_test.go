package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestWebhookRecordsOnlySignedMainPush(t *testing.T) {
	secret := []byte("isolated-webhook-test-secret-0123456789")
	inbox := t.TempDir()
	handler := webhook(secret, inbox)
	revision := strings.Repeat("ab", 20)
	push := func(repo, ref string) string {
		return fmt.Sprintf(`{"ref":%q,"after":%q,"repository":{"full_name":%q}}`, ref, revision, repo)
	}

	tests := []struct {
		name, event, body string
		valid             bool
		status, receipts  int
	}{
		{"unsigned main", "push", push(repository, branch), false, http.StatusUnauthorized, 0},
		{"ping", "ping", "{}", true, http.StatusNoContent, 0},
		{"other branch", "push", push(repository, "refs/heads/dev"), true, http.StatusNoContent, 0},
		{"other repository", "push", push("owner/other", branch), true, http.StatusNoContent, 0},
		{"main", "push", push(repository, branch), true, http.StatusAccepted, 1},
		{"redelivery", "push", push(repository, branch), true, http.StatusAccepted, 1},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			request := httptest.NewRequest(http.MethodPost, "/webhooks/github", strings.NewReader(test.body))
			request.Header.Set("X-GitHub-Event", test.event)
			mac := hmac.New(sha256.New, secret)
			if test.valid {
				mac.Write([]byte(test.body))
			}
			request.Header.Set("X-Hub-Signature-256", "sha256="+hex.EncodeToString(mac.Sum(nil)))
			response := httptest.NewRecorder()
			handler.ServeHTTP(response, request)
			if response.Code != test.status {
				t.Fatalf("status %d, want %d", response.Code, test.status)
			}
			entries, err := os.ReadDir(inbox)
			if err != nil || len(entries) != test.receipts {
				t.Fatalf("receipts %v (%v), want %d files", entries, err, test.receipts)
			}
		})
	}
	if _, err := os.Stat(filepath.Join(inbox, revision)); err != nil {
		t.Fatal(err)
	}
}
