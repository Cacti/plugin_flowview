package main

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestHandleRunDeadline(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	srv := &Server{eng: NewEngine(flow, nil, nil, defaultSettings())}
	mock.ExpectQuery("SELECT id, md5sum_tables").WithArgs(9).WillReturnError(context.DeadlineExceeded)
	w := httptest.NewRecorder()
	srv.handleRun(w, httptest.NewRequest("POST", "/run", strings.NewReader(`{"query_ids":[9]}`)))
	if w.Code != http.StatusGatewayTimeout {
		t.Fatalf("deadline status = %d, want 504", w.Code)
	}
}
