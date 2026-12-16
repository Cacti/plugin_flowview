package main

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestTimingsBuckets(t *testing.T) {
	var tm timings
	for _, d := range []time.Duration{0, 10 * time.Millisecond, 11 * time.Millisecond, 2 * time.Second, time.Hour} {
		tm.observe(d)
	}

	r := tm.report()
	counts := r["counts"].([]uint64)
	if len(counts) != len(timingBounds)+1 || len(r["bounds_seconds"].([]float64)) != len(timingBounds) {
		t.Fatalf("bucket sizes: %v", r)
	}
	// 0 and 10ms fall in the first bucket, 11ms in the second, 2s under 5s, an hour past the last bound
	want := map[int]uint64{0: 2, 1: 1, 5: 1, len(timingBounds): 1}
	for i, n := range counts {
		if n != want[i] {
			t.Fatalf("bucket %d = %d, want %d (%v)", i, n, want[i], counts)
		}
	}
	if r["count"].(uint64) != 5 || r["sum_seconds"].(float64) < 3602 {
		t.Fatalf("count or sum: %v", r)
	}
}

// expectShards plans query id with n plain (not cacheable) shards whose map
// queries each take delay, and the reduce that follows.
func expectShards(mock sqlmock.Sqlmock, id int64, n int, delay time.Duration) {
	mock.ExpectQuery("SELECT id, md5sum_tables").WithArgs(id).
		WillReturnRows(sqlmock.NewRows([]string{"id", "md5sum_tables", "map_table", "reduce_query", "map_range_params"}).
			AddRow(id, "sig", "map_1", []byte(`{"sql_query":"SELECT x"}`), []byte(testRange)))

	shards := sqlmock.NewRows([]string{"shard_id", "full_scan", "map_table", "map_partition", "map_query", "map_params"})
	for i := 1; i <= n; i++ {
		shards.AddRow(int64(i), 0, "plugin_flowview_raw_2024001", "p0", fmt.Sprintf("SELECT x FROM shard%d", i), []byte("[]"))
	}
	mock.ExpectQuery("FROM parallel_database_query_shard WHERE query_id").WithArgs(id).WillReturnRows(shards)

	for i := 1; i <= n; i++ {
		mock.ExpectExec("SET status = 'running'").WillReturnResult(sqlmock.NewResult(0, 1))
		mock.ExpectQuery(fmt.Sprintf("SELECT x FROM shard%d", i)).WillDelayFor(delay).
			WillReturnRows(sqlmock.NewRows([]string{"x"}).AddRow(int64(i)))
		mock.ExpectExec("INSERT INTO .map_1.").WillReturnResult(sqlmock.NewResult(0, 1))
		mock.ExpectExec("SET status = 'finished'").WillReturnResult(sqlmock.NewResult(0, 1))
		mock.ExpectExec("finished_shards = finished_shards").WillReturnResult(sqlmock.NewResult(0, 1))
	}

	mock.ExpectQuery("SELECT x FROM .map_1.").WillReturnRows(sqlmock.NewRows([]string{"x"}).AddRow(int64(1)))
	mock.ExpectExec("SET results = \\?, status = 'complete'").WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("DELETE FROM parallel_database_query_shard WHERE query_id").WillReturnResult(sqlmock.NewResult(0, 1))
}

type healthReport struct {
	Status  string `json:"status"`
	Threads int    `json:"threads"`
	Metrics struct {
		Shards struct {
			Active  int `json:"active"`
			Limit   int `json:"limit"`
			Waiting int `json:"waiting"`
			Waits   struct {
				Count int     `json:"count"`
				Sum   float64 `json:"sum_seconds"`
			} `json:"waits"`
		} `json:"shards"`
		Requests struct {
			Count int `json:"count"`
		} `json:"requests"`
		Cancelled int `json:"cancelled"`
		CacheHits int `json:"cache_hits"`
		MapScans  int `json:"map_scans"`
		Pools     map[string]struct {
			MaxOpen   int     `json:"max_open"`
			WaitCount int     `json:"wait_count"`
			WaitSecs  float64 `json:"wait_seconds"`
		} `json:"pools"`
	} `json:"metrics"`
}

func health(t *testing.T, srv *Server) healthReport {
	t.Helper()
	w := httptest.NewRecorder()
	srv.handleHealth(w, newRequest("GET", "/health", ""))
	var h healthReport
	if err := json.Unmarshal(w.Body.Bytes(), &h); err != nil {
		t.Fatalf("health: %v: %s", err, w.Body.String())
	}
	if h.Status != "ok" || h.Threads == 0 {
		t.Fatalf("the existing health fields changed: %s", w.Body.String())
	}
	return h
}

// runReport posts one report to /run, as the PHP side does.
func runReport(srv *Server, ctx context.Context, id int64) {
	r := httptest.NewRequest("POST", "/run", strings.NewReader(fmt.Sprintf(`{"query_ids":[%d]}`, id))).WithContext(ctx)
	srv.handleRun(httptest.NewRecorder(), r)
}

// With one worker slot, the second shard waits for a slot and not for a
// connection; with one connection and enough slots it is the other way round.
func TestHealthTellsSlotWaitsFromConnectionWaits(t *testing.T) {
	for _, c := range []struct {
		name             string
		threads, maxOpen int
		slotBound        bool
	}{
		{"worker slots", 1, 0, true},
		{"database connections", 2, 1, false},
	} {
		t.Run(c.name, func(t *testing.T) {
			flow, mock, cleanup := newMock(t)
			defer cleanup()
			flow.SetMaxOpenConns(c.maxOpen)

			settings := defaultSettings()
			settings.threads = c.threads
			srv := &Server{eng: NewEngine(flow, nil, nil, settings)}

			expectShards(mock, 7, 2, 50*time.Millisecond)
			runReport(srv, t.Context(), 7)

			h := health(t, srv)
			m := h.Metrics
			slotWaits, connWaits := m.Shards.Waits.Count, m.Pools["flowview"].WaitCount
			if c.slotBound && (slotWaits == 0 || m.Shards.Waits.Sum <= 0 || connWaits != 0) {
				t.Fatalf("slot waits %d, connection waits %d", slotWaits, connWaits)
			}
			if !c.slotBound && (slotWaits != 0 || connWaits == 0 || m.Pools["flowview"].WaitSecs <= 0) {
				t.Fatalf("slot waits %d, connection waits %d", slotWaits, connWaits)
			}
			if m.Shards.Active != 0 || m.Shards.Waiting != 0 || m.Shards.Limit != c.threads {
				t.Fatalf("shards: %+v", m.Shards)
			}
			if m.MapScans != 2 || m.CacheHits != 0 || m.Requests.Count != 1 || m.Cancelled != 0 {
				t.Fatalf("counters: %+v", m)
			}
		})
	}
}

// A report cancelled while its shard waits for a worker slot leaves no shard
// active or waiting.
func TestHealthGaugesReturnToZeroOnCancel(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()

	settings := defaultSettings()
	settings.threads = 1
	srv := &Server{eng: NewEngine(flow, nil, nil, settings)}

	mock.ExpectQuery("SELECT id, md5sum_tables").WithArgs(int64(8)).
		WillReturnRows(sqlmock.NewRows([]string{"id", "md5sum_tables", "map_table", "reduce_query", "map_range_params"}).
			AddRow(int64(8), "sig", "map_8", []byte(`{"sql_query":"SELECT x"}`), []byte(testRange)))
	mock.ExpectQuery("FROM parallel_database_query_shard WHERE query_id").WithArgs(int64(8)).
		WillReturnRows(sqlmock.NewRows([]string{"shard_id", "full_scan", "map_table", "map_partition", "map_query", "map_params"}).
			AddRow(int64(1), 0, "plugin_flowview_raw_2024001", "p0", "SELECT x FROM shard1", []byte("[]")))

	// another report holds the only slot
	if err := settings.acquireShard(t.Context()); err != nil {
		t.Fatal(err)
	}

	ctx, cancel := context.WithCancel(t.Context())
	done := make(chan struct{})
	go func() {
		runReport(srv, ctx, 8)
		close(done)
	}()

	for deadline := time.Now().Add(5 * time.Second); health(t, srv).Metrics.Shards.Waiting != 1; time.Sleep(time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatal("the shard never waited for a slot")
		}
	}

	cancel()
	<-done
	settings.releaseShard()

	m := health(t, srv).Metrics
	if m.Shards.Active != 0 || m.Shards.Waiting != 0 || m.Shards.Waits.Count != 1 || m.Cancelled != 1 || m.Requests.Count != 1 {
		t.Fatalf("after cancel: %+v", m)
	}
}

// A run that reaches its limit counts as cancelled, also when the driver
// reports an error that does not name the deadline.
func TestHealthCountsARunPastItsLimit(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()

	mock.ExpectQuery("SELECT id, md5sum_tables").WithArgs(int64(9)).
		WillDelayFor(200 * time.Millisecond).WillReturnError(errors.New("invalid connection"))

	settings := defaultSettings()
	settings.runLimit = 20 * time.Millisecond
	srv := &Server{eng: NewEngine(flow, nil, nil, settings)}

	w := httptest.NewRecorder()
	srv.handleRun(w, httptest.NewRequest("POST", "/run", strings.NewReader(`{"query_ids":[9]}`)))

	if m := health(t, srv).Metrics; w.Code != http.StatusInternalServerError || m.Cancelled != 1 {
		t.Fatalf("status %d, metrics %+v", w.Code, m)
	}
}

// Each distinct pool is reported once, under its own name.
func TestHealthReportsEachPoolOnce(t *testing.T) {
	flow, _, cleanup := newMock(t)
	defer cleanup()
	other, _, cleanupOther := newMock(t)
	defer cleanupOther()

	for _, c := range []struct {
		name               string
		flow, cacti, scale *sql.DB
		want               []string
	}{
		{"shared cacti database", flow, flow, nil, []string{"flowview"}},
		{"separate databases and maxscale", flow, other, other, []string{"cacti", "flowview", "maxscale"}},
	} {
		t.Run(c.name, func(t *testing.T) {
			h := health(t, &Server{eng: NewEngine(c.flow, c.scale, c.cacti, defaultSettings())})
			if len(h.Metrics.Pools) != len(c.want) {
				t.Fatalf("pools %v, want %v", h.Metrics.Pools, c.want)
			}
			for _, name := range c.want {
				if _, ok := h.Metrics.Pools[name]; !ok {
					t.Fatalf("pools %v, want %v", h.Metrics.Pools, c.want)
				}
			}
		})
	}
}
