package main

import (
	"context"
	"database/sql"
	"database/sql/driver"
	"errors"
	"io"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeFlow is an in-memory FlowView database for the concurrency tests, where
// a map query can be held open while other requests run.  It answers the
// signature, cache and map queries of full-scan shards.
type fakeFlow struct {
	mu       sync.Mutex
	seq      int64                               // MAX(sequence) of every partition
	cache    map[string][]driver.Value           // cache rows by partition
	scans    map[string]int                      // map queries run, by partition
	sigReads int                                 // signature reads
	lookups  int                                 // cache lookups
	onScan   func(context.Context, string) error // runs inside each map query
	onLookup func()                              // runs inside each cache lookup
}

func newFakeFlow() *fakeFlow {
	return &fakeFlow{seq: 42, cache: map[string][]driver.Value{}, scans: map[string]int{}}
}

func (f *fakeFlow) open(t *testing.T, maxOpen int) *sql.DB {
	db := sql.OpenDB(fakeConnector{f})
	db.SetMaxOpenConns(maxOpen)
	t.Cleanup(func() { db.Close() })
	return db
}

// waiting tells when the second of two reports of p0, having missed the
// cache, gave its worker slot back to wait rather than scan it too.
func (f *fakeFlow) waiting(s *Settings) func() bool {
	return func() bool {
		f.mu.Lock()
		defer f.mu.Unlock()
		return f.lookups == 2 && f.scans["p0"] == 1 && s.active() == 1
	}
}

func (f *fakeFlow) scanCount(partition string) int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.scans[partition]
}

// partitionOf is the map query's partition: the test map queries are "SELECT col FROM <partition>".
func partitionOf(query string) string {
	return strings.TrimPrefix(query, "SELECT col FROM ")
}

func (f *fakeFlow) query(ctx context.Context, query string, args []driver.NamedValue) (driver.Rows, error) {
	switch {
	case strings.Contains(query, "COUNT(*) AS row_count"):
		f.mu.Lock()
		f.sigReads++
		f.mu.Unlock()
		return &fakeRows{cols: []string{"row_count"}, rows: [][]driver.Value{{int64(5)}}}, nil
	case strings.Contains(query, "MIN(start_time)"):
		f.mu.Lock()
		seq := f.seq
		f.mu.Unlock()
		return &fakeRows{cols: []string{"min_date", "max_date", "max_sequence"},
			rows: [][]driver.Value{{[]byte("2024-01-02 00:00:00"), []byte("2024-01-02 23:00:00"), seq}}}, nil
	case strings.Contains(query, "information_schema.COLUMNS"):
		return &fakeRows{cols: []string{"n"}, rows: [][]driver.Value{{int64(2)}}}, nil
	case strings.Contains(query, "FROM parallel_database_query_shard_cache"):
		if f.onLookup != nil {
			f.onLookup()
		}
		f.mu.Lock()
		defer f.mu.Unlock()
		f.lookups++
		r := &fakeRows{cols: []string{"results", "min_date", "max_date", "max_sequence", "row_count"}}
		if row, ok := f.cache[args[2].Value.(string)]; ok {
			r.rows = [][]driver.Value{row}
		}
		return r, nil
	case strings.HasPrefix(query, "SELECT col FROM "):
		partition := partitionOf(query)
		f.mu.Lock()
		f.scans[partition]++
		f.mu.Unlock()
		if f.onScan != nil {
			if err := f.onScan(ctx, partition); err != nil {
				return nil, err
			}
		}
		return &fakeRows{cols: []string{"col"}, rows: [][]driver.Value{{int64(7)}}}, nil
	}
	return nil, errors.New("unexpected query: " + query)
}

func (f *fakeFlow) exec(query string, args []driver.NamedValue) (driver.Result, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	switch {
	case strings.Contains(query, "INSERT INTO parallel_database_query_shard_cache"):
		// md5sum, map_table, map_partition, min_date, max_date, max_sequence, row_count, results
		f.cache[args[2].Value.(string)] = []driver.Value{args[7].Value, args[3].Value, args[4].Value, args[5].Value, args[6].Value}
	case strings.Contains(query, "DELETE FROM parallel_database_query_shard_cache"):
		delete(f.cache, args[2].Value.(string))
	case strings.Contains(query, "cached_shards = cached_shards + 1"):
	default:
		return nil, errors.New("unexpected statement: " + query)
	}
	return driver.RowsAffected(1), nil
}

type fakeConnector struct{ f *fakeFlow }

func (c fakeConnector) Connect(context.Context) (driver.Conn, error) { return fakeConn{c.f}, nil }
func (c fakeConnector) Driver() driver.Driver                        { return nil }

type fakeConn struct{ f *fakeFlow }

func (c fakeConn) Prepare(string) (driver.Stmt, error) { return nil, errors.New("not supported") }
func (c fakeConn) Close() error                        { return nil }
func (c fakeConn) Begin() (driver.Tx, error)           { return nil, errors.New("not supported") }

func (c fakeConn) QueryContext(ctx context.Context, query string, args []driver.NamedValue) (driver.Rows, error) {
	return c.f.query(ctx, query, args)
}

func (c fakeConn) ExecContext(_ context.Context, query string, args []driver.NamedValue) (driver.Result, error) {
	return c.f.exec(query, args)
}

type fakeRows struct {
	cols []string
	rows [][]driver.Value
}

func (r *fakeRows) Columns() []string { return r.cols }
func (r *fakeRows) Close() error      { return nil }

func (r *fakeRows) Next(dest []driver.Value) error {
	if len(r.rows) == 0 {
		return io.EOF
	}
	copy(dest, r.rows[0])
	r.rows = r.rows[1:]
	return nil
}

// eventually waits for cond, failing the test after a few seconds.
func eventually(t *testing.T, what string, cond func() bool) {
	t.Helper()
	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); time.Sleep(time.Millisecond) {
		if cond() {
			return
		}
	}
	t.Fatalf("timed out waiting until %s", what)
}

func (s *Settings) active() int {
	s.mu.RLock()
	defer s.mu.RUnlock()
	return s.activeShards
}

type shardResult struct {
	rows   []*OrderedRow
	cached bool
	err    error
}

// runShardOf maps one full-scan shard as a worker of RunQuery does, holding a worker slot.
func runShardOf(ctx context.Context, eng *Engine, id int64, md5sum, partition string) <-chan shardResult {
	out := make(chan shardResult, 1)
	go func() {
		if err := eng.settings.acquireShard(ctx); err != nil {
			out <- shardResult{err: err}
			return
		}

		q := &queryRow{ID: id, MD5SumTables: md5sum, MapRangeParams: []byte(testRange)}
		s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: partition, MapQuery: "SELECT col FROM " + partition}
		rows, cached, err := eng.mapShard(ctx, q, s)
		// the slot is given back before the result, so a test that has it sees the slot free
		eng.settings.releaseShard()
		out <- shardResult{rows, cached, err}
	}()
	return out
}

// Two reports that miss the cache of the same partition together scan it once,
// and the second reads it from the cache, unless its flows changed meanwhile.
func TestMapShardScansAColdPartitionOnce(t *testing.T) {
	for name, c := range map[string]struct {
		flowsAdded bool
		scans      int
	}{
		"unchanged":           {false, 1},
		"flows added waiting": {true, 2},
	} {
		t.Run(name, func(t *testing.T) {
			f := newFakeFlow()
			gate := make(chan struct{})
			f.onScan = func(ctx context.Context, partition string) error {
				if f.scanCount(partition) == 1 {
					<-gate
				}
				return nil
			}
			settings := defaultSettings()
			eng := NewEngine(f.open(t, 16), nil, nil, settings)

			first := runShardOf(t.Context(), eng, 1, "sig", "p0")
			eventually(t, "the first report scans", func() bool { return f.scanCount("p0") == 1 })

			second := runShardOf(t.Context(), eng, 2, "sig", "p0")
			// the second gives its worker slot back while it waits for the first
			eventually(t, "the second report waits", f.waiting(settings))

			if c.flowsAdded {
				f.mu.Lock()
				f.seq++
				f.mu.Unlock()
			}
			close(gate)

			a, b := <-first, <-second
			if a.err != nil || b.err != nil || len(a.rows) != 1 || len(b.rows) != 1 {
				t.Fatalf("both reports should stage the row: %+v %+v", a, b)
			}
			if a.cached || b.cached == c.flowsAdded {
				t.Fatalf("first cached=%v, second cached=%v", a.cached, b.cached)
			}
			if n := f.scanCount("p0"); n != c.scans {
				t.Fatalf("map query ran %d times, want %d", n, c.scans)
			}
			if f.sigReads < 3 {
				t.Fatalf("the waiter should read the signature again, %d reads", f.sigReads)
			}
			if settings.active() != 0 {
				t.Fatalf("worker slots held: %d", settings.active())
			}
		})
	}
}

// A waiting report whose request is cancelled leaves at once, while the scan
// it waited for goes on.
func TestMapShardCancelledWaiterLeaves(t *testing.T) {
	f := newFakeFlow()
	gate := make(chan struct{})
	f.onScan = func(context.Context, string) error { <-gate; return nil }
	settings := defaultSettings()
	eng := NewEngine(f.open(t, 16), nil, nil, settings)

	first := runShardOf(t.Context(), eng, 1, "sig", "p0")
	eventually(t, "the first report scans", func() bool { return f.scanCount("p0") == 1 })

	ctx, cancel := context.WithCancel(t.Context())
	second := runShardOf(ctx, eng, 2, "sig", "p0")
	eventually(t, "the second report waits", f.waiting(settings))

	cancel()
	select {
	case r := <-second:
		if !errors.Is(r.err, context.Canceled) {
			t.Fatalf("cancelled waiter returned %+v", r)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("cancelled waiter did not leave")
	}
	eventually(t, "the waiter gives its slot back", func() bool { return settings.active() == 1 })

	close(gate)
	if r := <-first; r.err != nil || r.cached {
		t.Fatalf("first report: %+v", r)
	}
	if settings.active() != 0 || f.scanCount("p0") != 1 {
		t.Fatalf("slots held %d, scans %d", settings.active(), f.scanCount("p0"))
	}
}

// A scan that fails or is cancelled releases the partition, and the waiting
// report scans it itself.
func TestMapShardFailedScanReleasesThePartition(t *testing.T) {
	for _, name := range []string{"failed", "cancelled"} {
		t.Run(name, func(t *testing.T) {
			f := newFakeFlow()
			gate := make(chan struct{})
			f.onScan = func(ctx context.Context, partition string) error {
				if f.scanCount(partition) > 1 {
					return nil
				}
				select {
				case <-gate:
					return errors.New("lost connection")
				case <-ctx.Done():
					return ctx.Err()
				}
			}
			settings := defaultSettings()
			eng := NewEngine(f.open(t, 16), nil, nil, settings)

			ctx, cancel := context.WithCancel(t.Context())
			defer cancel()
			first := runShardOf(ctx, eng, 1, "sig", "p0")
			eventually(t, "the first report scans", func() bool { return f.scanCount("p0") == 1 })

			second := runShardOf(t.Context(), eng, 2, "sig", "p0")
			eventually(t, "the second report waits", f.waiting(settings))

			if name == "failed" {
				close(gate)
			} else {
				cancel()
			}

			if r := <-first; r.err == nil {
				t.Fatalf("first report should fail: %+v", r)
			}
			if r := <-second; r.err != nil || r.cached || len(r.rows) != 1 {
				t.Fatalf("second report should scan the partition: %+v", r)
			}
			if n := f.scanCount("p0"); n != 2 || settings.active() != 0 {
				t.Fatalf("scans %d, slots held %d", n, settings.active())
			}
		})
	}
}

// While one report scans a partition and another waits for it, holding neither
// a worker slot nor a connection, another partition is scanned alongside.
func TestMapShardUnrelatedPartitionsStayParallel(t *testing.T) {
	f := newFakeFlow()
	gate := make(chan struct{})
	f.onScan = func(_ context.Context, partition string) error {
		if partition == "p0" {
			<-gate
		}
		return nil
	}

	settings := defaultSettings()
	settings.threads = 2
	// the scan of p0 holds one connection, which leaves one for the rest
	eng := NewEngine(f.open(t, 2), nil, nil, settings)

	first := runShardOf(t.Context(), eng, 1, "sig", "p0")
	eventually(t, "the first report scans", func() bool { return f.scanCount("p0") == 1 })
	second := runShardOf(t.Context(), eng, 2, "sig", "p0")
	eventually(t, "the second report waits", f.waiting(settings))

	select {
	case r := <-runShardOf(t.Context(), eng, 3, "sig", "p1"):
		if r.err != nil || r.cached {
			t.Fatalf("unrelated partition: %+v", r)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("the unrelated partition waited for the scan of another")
	}

	close(gate)
	if a, b := <-first, <-second; a.err != nil || b.err != nil || !b.cached {
		t.Fatalf("p0 reports: %+v %+v", a, b)
	}
	if f.scanCount("p0") != 1 || settings.active() != 0 {
		t.Fatalf("p0 scans %d, slots held %d", f.scanCount("p0"), settings.active())
	}
}

// Warm cache hits of one partition are served together, not one at a time.
func TestMapShardWarmHitsStayParallel(t *testing.T) {
	f := newFakeFlow()
	f.cache["p0"] = []driver.Value{[]byte(`[{"col":7}]`), "2024-01-02 00:00:00", "2024-01-02 23:00:00", int64(42), int64(5)}

	// each lookup waits until both have started
	var arrived sync.WaitGroup
	arrived.Add(2)
	f.onLookup = func() {
		arrived.Done()
		arrived.Wait()
	}
	eng := NewEngine(f.open(t, 16), nil, nil, defaultSettings())

	for _, h := range []<-chan shardResult{runShardOf(t.Context(), eng, 1, "sig", "p0"), runShardOf(t.Context(), eng, 2, "sig", "p0")} {
		select {
		case r := <-h:
			if r.err != nil || !r.cached {
				t.Fatalf("warm hit: %+v", r)
			}
		case <-time.After(5 * time.Second):
			t.Fatal("warm hits did not run together")
		}
	}
	if f.scanCount("p0") != 0 {
		t.Fatalf("a warm partition was scanned %d times", f.scanCount("p0"))
	}
}
