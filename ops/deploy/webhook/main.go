package main

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const (
	repository = "garikgsi/land_lord_service"
	branch     = "refs/heads/main"
	maxPayload = 25 << 20
)

type pushEvent struct {
	Ref        string
	After      string
	Deleted    bool
	Forced     bool
	Repository struct {
		FullName string `json:"full_name"`
	}
}

func webhook(secret []byte, inbox string) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusNoContent)
	})
	mux.HandleFunc("POST /webhooks/github", func(w http.ResponseWriter, r *http.Request) {
		signature, ok := strings.CutPrefix(r.Header.Get("X-Hub-Signature-256"), "sha256=")
		if !ok || len(signature) != hex.EncodedLen(sha256.Size) {
			http.Error(w, "invalid webhook signature", http.StatusUnauthorized)
			return
		}
		digest, err := hex.DecodeString(signature)
		if err != nil {
			http.Error(w, "invalid webhook signature", http.StatusUnauthorized)
			return
		}

		body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, maxPayload))
		if err != nil {
			var limit *http.MaxBytesError
			if errors.As(err, &limit) {
				http.Error(w, "payload too large", http.StatusRequestEntityTooLarge)
			} else {
				http.Error(w, "invalid request body", http.StatusBadRequest)
			}
			return
		}
		mac := hmac.New(sha256.New, secret)
		mac.Write(body)
		if !hmac.Equal(digest, mac.Sum(nil)) {
			http.Error(w, "invalid webhook signature", http.StatusUnauthorized)
			return
		}
		if r.Header.Get("X-GitHub-Event") != "push" {
			w.WriteHeader(http.StatusNoContent)
			return
		}

		var push pushEvent
		if err := json.Unmarshal(body, &push); err != nil {
			http.Error(w, "invalid push payload", http.StatusBadRequest)
			return
		}
		if push.Repository.FullName != repository || push.Ref != branch || push.Deleted || push.Forced {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		revision := strings.ToLower(push.After)
		if _, err := hex.DecodeString(revision); err != nil || len(revision) != 40 || strings.Trim(revision, "0") == "" {
			http.Error(w, "invalid revision", http.StatusBadRequest)
			return
		}

		// The empty file is the receipt. Creating it exclusively makes redelivery idempotent.
		receipt, err := os.OpenFile(filepath.Join(inbox, revision), os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0600)
		if errors.Is(err, os.ErrExist) {
			w.WriteHeader(http.StatusAccepted)
			return
		}
		if err != nil {
			log.Printf("record push %s: %v", revision, err)
			http.Error(w, "cannot record webhook", http.StatusServiceUnavailable)
			return
		}
		if err := receipt.Close(); err != nil {
			log.Printf("close receipt %s: %v", revision, err)
			http.Error(w, "cannot record webhook", http.StatusServiceUnavailable)
			return
		}
		log.Printf("recorded push %s", revision)
		w.WriteHeader(http.StatusAccepted)
	})
	return mux
}

func main() {
	listen := flag.String("listen", "127.0.0.1:18083", "HTTP listen address")
	inbox := flag.String("inbox", "", "directory for accepted push receipts")
	secretFile := flag.String("secret-file", filepath.Join(os.Getenv("CREDENTIALS_DIRECTORY"), "github-secret"), "file with the webhook secret")
	flag.Parse()

	secret, err := os.ReadFile(*secretFile)
	if err != nil {
		log.Fatal(err)
	}
	secret = bytes.TrimSpace(secret)
	if len(secret) < 32 {
		log.Fatal("webhook secret must have at least 32 bytes")
	}
	if *inbox == "" {
		log.Fatal("inbox path is required")
	}
	if err := os.MkdirAll(*inbox, 0700); err != nil {
		log.Fatal(err)
	}
	server := &http.Server{
		Addr:              *listen,
		Handler:           webhook(secret, *inbox),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		WriteTimeout:      15 * time.Second,
		IdleTimeout:       30 * time.Second,
		MaxHeaderBytes:    16 << 10,
	}
	log.Fatal(server.ListenAndServe())
}
