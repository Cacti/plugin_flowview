package main

import (
	"context"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestHealthIsOpen(t *testing.T) {
	srv := &Server{eng: NewEngine(nil, nil, nil, defaultSettings()), authToken: "tok"}
	w := httptest.NewRecorder()
	srv.handleHealth(w, newRequest("GET", "/health", ""))
	if w.Code != http.StatusOK {
		t.Fatalf("health status = %d, want 200", w.Code)
	}
}

func TestGuardRejectsNonPost(t *testing.T) {
	srv := &Server{}
	w := httptest.NewRecorder()
	if srv.guard(w, newRequest("GET", "/run", "")) {
		t.Fatalf("guard should reject GET")
	}
	if w.Code != http.StatusMethodNotAllowed {
		t.Fatalf("status = %d, want 405", w.Code)
	}
}

func TestGuardAllowsPostWhenNoToken(t *testing.T) {
	srv := &Server{}
	w := httptest.NewRecorder()
	if !srv.guard(w, newRequest("POST", "/run", "")) {
		t.Fatalf("guard should allow POST when no token configured")
	}
}

func TestGuardRequiresToken(t *testing.T) {
	srv := &Server{authToken: "sekret"}

	w := httptest.NewRecorder()
	if srv.guard(w, newRequest("POST", "/run", "")) {
		t.Fatalf("missing token should be rejected")
	}
	if w.Code != http.StatusUnauthorized {
		t.Fatalf("status = %d, want 401", w.Code)
	}

	w = httptest.NewRecorder()
	if srv.guard(w, newRequest("POST", "/run", "Bearer wrong")) {
		t.Fatalf("wrong token should be rejected")
	}

	w = httptest.NewRecorder()
	if !srv.guard(w, newRequest("POST", "/run", "Bearer sekret")) {
		t.Fatalf("correct token should be accepted")
	}
}

func TestHandleRunBadJSON(t *testing.T) {
	srv := &Server{}
	w := httptest.NewRecorder()
	r := httptest.NewRequest("POST", "/run", http.NoBody)
	srv.handleRun(w, r)
	if w.Code != http.StatusBadRequest {
		t.Fatalf("bad body status = %d, want 400", w.Code)
	}
}

func TestHandleMaintenanceRequiresPost(t *testing.T) {
	srv := &Server{}
	w := httptest.NewRecorder()
	srv.handleMaintenance(w, newRequest("GET", "/maintenance", ""))
	if w.Code != http.StatusMethodNotAllowed {
		t.Fatalf("status = %d, want 405", w.Code)
	}
}

func TestHandleInvalidate(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())
	srv := &Server{eng: eng, sched: &Scheduler{eng: eng}}

	mock.ExpectExec("DELETE FROM parallel_database_query_shard_cache WHERE md5sum").
		WithArgs("abc").
		WillReturnResult(sqlmock.NewResult(0, 2))

	w := httptest.NewRecorder()
	srv.handleInvalidate(w, newRequest("POST", "/cache/invalidate?md5sum=abc", ""))
	if w.Code != http.StatusOK {
		t.Fatalf("invalidate status = %d, want 200", w.Code)
	}
}

type watchedListener struct {
	net.Listener
	closed chan struct{}
}

func (l *watchedListener) Close() error {
	err := l.Listener.Close()
	close(l.closed)
	return err
}

func TestServeHTTPShutdown(t *testing.T) {
	for _, tc := range []struct {
		name    string
		grace   time.Duration
		wantErr error
	}{
		{"report finishes", 5 * time.Second, nil},
		{"grace expires", 50 * time.Millisecond, context.DeadlineExceeded},
	} {
		t.Run(tc.name, func(t *testing.T) {
			raw, err := net.Listen("tcp", "127.0.0.1:0")
			if err != nil {
				t.Fatal(err)
			}
			ln := &watchedListener{raw, make(chan struct{})}
			ctx, stop := context.WithCancel(t.Context())
			defer stop()
			started := make(chan struct{})
			release := make(chan struct{})
			done := make(chan error, 1)
			handler := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				close(started)
				select {
				case <-release:
					io.WriteString(w, "finished")
				case <-r.Context().Done():
				}
			})
			go func() { done <- serveHTTP(ctx, ln, handler, tc.grace) }()

			body := make(chan string, 1)
			go func() {
				client := &http.Client{Timeout: 5 * time.Second}
				resp, err := client.Get("http://" + ln.Addr().String())
				if err != nil {
					body <- err.Error()
					return
				}
				defer resp.Body.Close()
				b, err := io.ReadAll(resp.Body)
				if err != nil {
					body <- err.Error()
					return
				}
				body <- string(b)
			}()
			select {
			case <-started:
			case msg := <-body:
				t.Fatalf("request failed: %s", msg)
			}
			stop()
			select {
			case <-ln.closed:
			case <-time.After(time.Second):
				t.Fatal("listener still accepting connections")
			}
			if tc.wantErr == nil {
				select {
				case err := <-done:
					t.Fatalf("returned before report finished: %v", err)
				default:
				}
				close(release)
			}
			select {
			case err := <-done:
				if !errors.Is(err, tc.wantErr) {
					t.Fatalf("shutdown returned %v, want %v", err, tc.wantErr)
				}
			case <-time.After(2 * time.Second):
				t.Fatal("shutdown did not finish")
			}
			if got := <-body; tc.wantErr == nil && got != "finished" {
				t.Fatalf("report response: %q", got)
			}
		})
	}
}

func TestServeHTTPListenerFailure(t *testing.T) {
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	ln.Close()
	done := make(chan error, 1)
	go func() { done <- serveHTTP(t.Context(), ln, http.NotFoundHandler(), 5*time.Second) }()
	select {
	case err := <-done:
		if !errors.Is(err, net.ErrClosed) {
			t.Fatalf("expected listener error, got %v", err)
		}
	case <-time.After(time.Second):
		t.Fatal("listener error waited for shutdown signal")
	}
}
