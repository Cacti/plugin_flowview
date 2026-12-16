package main

import (
	"context"
	"strconv"
	"testing"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestRunQuerySingleShardNoCache(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()

	settings := defaultSettings()
	settings.threads = 1
	eng := NewEngine(flow, nil, nil, settings)

	// fetchQuery
	reduce := `{"sql_query":"SELECT a, b","sql_params":[]}`
	mock.ExpectQuery("SELECT id, md5sum_tables").
		WithArgs(int64(5)).
		WillReturnRows(sqlmock.NewRows([]string{"id", "md5sum_tables", "map_table", "reduce_query", "map_range_params"}).
			AddRow(int64(5), "sig", "map_5", []byte(reduce), []byte(`["2024-01-01 00:00:00","2024-01-05 00:00:00"]`)))

	// fetchShards: one non-full-scan shard
	mock.ExpectQuery("FROM parallel_database_query_shard WHERE query_id").
		WithArgs(int64(5)).
		WillReturnRows(sqlmock.NewRows([]string{"shard_id", "full_scan", "map_table", "map_partition", "map_query", "map_params"}).
			AddRow(int64(1), 0, "map_5", "part0", "SELECT x FROM part0", []byte("[]")))

	// runShard: status=running
	mock.ExpectExec("SET status = 'running'").
		WithArgs(int64(5), int64(1)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	// mapShard: the map query (non-full-scan, no cache)
	mock.ExpectQuery("SELECT x FROM part0").
		WillReturnRows(sqlmock.NewRows([]string{"x"}).AddRow(int64(11)))

	// insertRows into the intermediary table
	mock.ExpectExec("INSERT INTO .map_5.").
		WithArgs(int64(11)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	// status=finished
	mock.ExpectExec("SET status = 'finished'").
		WithArgs(int64(5), int64(1)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	// finished_shards++
	mock.ExpectExec("finished_shards = finished_shards").
		WithArgs(int64(5)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	// reduce query
	mock.ExpectQuery("SELECT a, b FROM .map_5.").
		WillReturnRows(sqlmock.NewRows([]string{"a", "b"}).AddRow(int64(1), "y"))

	// store results + mark complete
	mock.ExpectExec("SET results = \\?, status = 'complete'").
		WillReturnResult(sqlmock.NewResult(0, 1))

	// clear shards
	mock.ExpectExec("DELETE FROM parallel_database_query_shard WHERE query_id").
		WithArgs(int64(5)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	st, err := eng.RunQuery(context.Background(), 5)
	if err != nil {
		t.Fatalf("RunQuery: %v", err)
	}
	if st.Shards != 1 || st.Cached != 0 || st.Threads != 1 {
		t.Fatalf("unexpected stats: %#v", st)
	}
}

func TestRunQueriesWrapsStats(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()

	settings := defaultSettings()
	settings.threads = 1
	eng := NewEngine(flow, nil, nil, settings)

	reduce := `{"sql_query":"SELECT a","sql_params":[]}`
	mock.ExpectQuery("SELECT id, md5sum_tables").
		WithArgs(int64(9)).
		WillReturnRows(sqlmock.NewRows([]string{"id", "md5sum_tables", "map_table", "reduce_query", "map_range_params"}).
			AddRow(int64(9), "sig", "map_9", []byte(reduce), nil))
	// No shards.
	mock.ExpectQuery("FROM parallel_database_query_shard WHERE query_id").
		WithArgs(int64(9)).
		WillReturnRows(sqlmock.NewRows([]string{"shard_id", "full_scan", "map_table", "map_partition", "map_query", "map_params"}))
	mock.ExpectQuery("SELECT a FROM .map_9.").
		WillReturnRows(sqlmock.NewRows([]string{"a"}).AddRow(int64(1)))
	mock.ExpectExec("SET results = \\?, status = 'complete'").
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("DELETE FROM parallel_database_query_shard WHERE query_id").
		WithArgs(int64(9)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	resp, err := eng.RunQueries(context.Background(), []int64{9})
	if err != nil {
		t.Fatalf("RunQueries: %v", err)
	}
	if len(resp.Completed) != 1 || resp.Completed[0] != 9 {
		t.Fatalf("completed mismatch: %#v", resp.Completed)
	}
	if _, ok := resp.Stats["9"]; !ok {
		t.Fatalf("stats missing key: %#v", resp.Stats)
	}
}

// the range of the test queries, and a partition whose flows all lie inside it
const testRange = `["2024-01-01 00:00:00","2024-01-05 00:00:00"]`

func expectSignature(mock sqlmock.Sqlmock, maxDate string, seq int64) {
	mock.ExpectQuery("SELECT COUNT\\(\\*\\) AS row_count FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"row_count"}).AddRow(int64(5)))
	mock.ExpectQuery("SELECT MIN\\(start_time\\) AS min_date, MAX\\(end_time\\) AS max_date, MAX\\(sequence\\) AS max_sequence FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"min_date", "max_date", "max_sequence"}).AddRow([]byte("2024-01-02 00:00:00.000000"), []byte(maxDate), []byte(strconv.FormatInt(seq, 10))))
}

func expectSequenceKept(mock sqlmock.Sqlmock) {
	mock.ExpectQuery("information_schema.COLUMNS").
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(2))
}

func TestMapShardCacheHit(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT 1"}

	expectSignature(mock, "2024-01-02 23:00:00.000000", 10)
	expectSequenceKept(mock)

	cached := `[{"x":7}]`
	mock.ExpectQuery("SELECT results, min_date, max_date, max_sequence, row_count FROM parallel_database_query_shard_cache").
		WithArgs("sig", "plugin_flowview_raw_2024001", "p0").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}).
			AddRow([]byte(cached), "2024-01-02 00:00:00", "2024-01-02 23:00:00", int64(10), int64(5)))
	mock.ExpectExec("cached_shards = cached_shards").
		WithArgs(int64(3)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	rows, wasCached, err := eng.mapShard(context.Background(), q, s)
	if err != nil {
		t.Fatalf("mapShard: %v", err)
	}
	if !wasCached {
		t.Fatalf("expected cache hit")
	}
	if len(rows) != 1 || rows[0].Vals["x"] == nil {
		t.Fatalf("unexpected cached rows: %#v", rows)
	}
}

func TestMapShardCacheMissPopulates(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

	expectSignature(mock, "2024-01-02 23:00:00.000000", 42)
	expectSequenceKept(mock)
	mock.ExpectQuery("FROM parallel_database_query_shard_cache").
		WithArgs("sig", "plugin_flowview_raw_2024001", "p0").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}))
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(int64(42)))
	// the signature read before the scan is what is cached
	mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache\\s+\\(md5sum, map_table, map_partition, min_date, max_date, max_sequence, row_count, results\\)").
		WithArgs("sig", "plugin_flowview_raw_2024001", "p0", "2024-01-02 00:00:00.000000", "2024-01-02 23:00:00.000000", int64(42), int64(5), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(0, 1))

	rows, wasCached, err := eng.mapShard(context.Background(), q, s)
	if err != nil {
		t.Fatalf("mapShard: %v", err)
	}
	if wasCached {
		t.Fatalf("expected cache miss")
	}
	if len(rows) != 1 {
		t.Fatalf("expected one mapped row, got %d", len(rows))
	}
}

func TestMapShardRebuildsMalformedCache(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())
	q := &queryRow{ID: 3, MD5SumTables: "sig", MapRangeParams: []byte(testRange)}
	shard := shardRow{FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

	expectSignature(mock, "2024-01-02 23:00:00.000000", 42)
	expectSequenceKept(mock)
	mock.ExpectQuery("FROM parallel_database_query_shard_cache").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}).
			AddRow([]byte(`[{"col":1}]junk`), "2024-01-02 00:00:00", "2024-01-02 23:00:00", 42, 5))
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(1).AddRow(2))
	mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache").
		WillReturnResult(sqlmock.NewResult(0, 1))

	rows, cached, err := eng.mapShard(t.Context(), q, shard)
	if err != nil || cached || len(rows) != 2 {
		t.Fatalf("expected both rows from a fresh scan, got %d, cached=%v err=%v", len(rows), cached, err)
	}
}

func TestMapShardRebuildsAStaleCachedShard(t *testing.T) {
	type cachedSignature struct{ seq, count int64 }
	for name, c := range map[string]cachedSignature{
		"flows added since":                      {8, 5},
		"cached before max_sequence was kept":    {0, 0},
		"a flow committed out of sequence order": {10, 4},
	} {
		t.Run(name, func(t *testing.T) {
			flow, mock, cleanup := newMock(t)
			defer cleanup()
			eng := NewEngine(flow, nil, nil, defaultSettings())

			q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
			s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

			expectSignature(mock, "2024-01-02 23:00:00.000000", 10)
			expectSequenceKept(mock)
			mock.ExpectQuery("SELECT results, min_date, max_date, max_sequence, row_count").
				WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}).
					AddRow([]byte(`[{"x":7}]`), "2024-01-02 00:00:00", "2024-01-02 23:00:00", c.seq, c.count))
			mock.ExpectExec("DELETE FROM parallel_database_query_shard_cache WHERE md5sum").
				WithArgs("sig", "plugin_flowview_raw_2024001", "p0").
				WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectQuery("SELECT col FROM raw").
				WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(int64(1)))
			mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache").
				WillReturnResult(sqlmock.NewResult(0, 1))

			if _, wasCached, err := eng.mapShard(context.Background(), q, s); err != nil || wasCached {
				t.Fatalf("expected a fresh scan, got cached=%v err=%v", wasCached, err)
			}
		})
	}
}

func TestMapShardNeitherUsesNorFillsTheCacheOutsideTheRange(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

	// a flow past the end of the range arrived after the planning
	expectSignature(mock, "2024-01-06 00:00:00.000000", 12)
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(int64(1)))

	if _, wasCached, err := eng.mapShard(context.Background(), q, s); err != nil || wasCached {
		t.Fatalf("expected an uncached scan, got cached=%v err=%v", wasCached, err)
	}
}

func TestMapShardScansWhatItCachesOnThePrimary(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	ms, _, cleanupM := newMock(t)
	defer cleanupM()

	settings := defaultSettings()
	settings.useMaxScale = true
	eng := NewEngine(flow, ms, nil, settings)

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

	// the signature and the scan both on the primary; MaxScale is not used
	expectSignature(mock, "2024-01-02 23:00:00.000000", 10)
	expectSequenceKept(mock)
	mock.ExpectQuery("FROM parallel_database_query_shard_cache").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}))
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(int64(1)))
	mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache").
		WillReturnResult(sqlmock.NewResult(0, 1))

	if _, _, err := eng.mapShard(context.Background(), q, s); err != nil {
		t.Fatalf("mapShard: %v", err)
	}
}

func TestMapShardBeforeTheCacheKeepsMaxSequence(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "p0", MapQuery: "SELECT col FROM raw"}

	// until the upgrade adds max_sequence, a cached shard is checked by its time range alone
	expectSignature(mock, "2024-01-02 23:00:00.000000", 10)
	mock.ExpectQuery("information_schema.COLUMNS").
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(1))
	mock.ExpectQuery("information_schema.COLUMNS").
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(1))
	mock.ExpectQuery("SELECT results, min_date, max_date FROM parallel_database_query_shard_cache").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date"}))
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}).AddRow(int64(1)))
	mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache\\s+\\(md5sum, map_table, map_partition, min_date, max_date, results\\)").
		WillReturnResult(sqlmock.NewResult(0, 1))

	if _, _, err := eng.mapShard(context.Background(), q, s); err != nil {
		t.Fatalf("mapShard: %v", err)
	}
}

func TestSignatureReadsOnlyARawPartition(t *testing.T) {
	flow, _, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	// no query is run for anything but a raw flow partition
	if sig := eng.signature(context.Background(), "map_3; DROP TABLE x"); sig.ok {
		t.Fatalf("expected no signature for a table that is not a raw partition")
	}
}

func TestPartitionWithinRangeIgnoresTheHostsDaylightSaving(t *testing.T) {
	ny, err := time.LoadLocation("America/New_York")
	if err != nil {
		t.Skip("no time zone data")
	}
	saved := time.Local
	time.Local = ny
	defer func() { time.Local = saved }()

	// 02:15 does not exist in New York that night; read in the host's zone it became 01:15 and let a 01:45 flow in
	sig := partitionSignature{minDate: "2026-03-08 01:45:00", maxDate: "2026-03-08 03:00:00", ok: true}
	if sig.within([]byte(`["2026-03-08 02:15:00","2026-03-08 04:00:00"]`)) {
		t.Fatalf("a flow before the start of the range must keep the partition out of the cache")
	}
}

func TestSignatureReadsTheDriversValues(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	// over the binary protocol the counts arrive as int64, and an empty partition has no bounds
	mock.ExpectQuery("COUNT\\(\\*\\) AS row_count FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"row_count"}).AddRow(int64(3)))
	mock.ExpectQuery("MAX\\(sequence\\) AS max_sequence FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"min_date", "max_date", "max_sequence"}).AddRow("2024-01-02 00:00:00", "2024-01-02 23:00:00", int64(7)))
	if sig := eng.signature(context.Background(), "plugin_flowview_raw_2024001"); !sig.ok || sig.maxSequence != 7 || sig.rowCount != 3 {
		t.Fatalf("unexpected signature %#v", sig)
	}

	mock.ExpectQuery("COUNT\\(\\*\\) AS row_count FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"row_count"}).AddRow(int64(0)))
	mock.ExpectQuery("MAX\\(sequence\\) AS max_sequence FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"min_date", "max_date", "max_sequence"}).AddRow(nil, nil, nil))
	if sig := eng.signature(context.Background(), "plugin_flowview_raw_2024001"); !sig.ok || !sig.empty {
		t.Fatalf("an empty partition has an empty signature, got %#v", sig)
	}

	// a first flow committed between the two reads shows in MAX(sequence), so the partition is not taken for empty
	mock.ExpectQuery("COUNT\\(\\*\\) AS row_count FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"row_count"}).AddRow(int64(0)))
	mock.ExpectQuery("MAX\\(sequence\\) AS max_sequence FROM `plugin_flowview_raw_2024001`").
		WillReturnRows(sqlmock.NewRows([]string{"min_date", "max_date", "max_sequence"}).AddRow(nil, nil, int64(1)))
	if sig := eng.signature(context.Background(), "plugin_flowview_raw_2024001"); sig.ok || sig.empty {
		t.Fatalf("a partition with a sequence is not empty, got %#v", sig)
	}
}

// expectEmptySignature is the signature of a partition without flows.
func expectEmptySignature(mock sqlmock.Sqlmock) {
	mock.ExpectQuery("COUNT\\(\\*\\) AS row_count").
		WillReturnRows(sqlmock.NewRows([]string{"row_count"}).AddRow(int64(0)))
	mock.ExpectQuery("MAX\\(sequence\\) AS max_sequence").
		WillReturnRows(sqlmock.NewRows([]string{"min_date", "max_date", "max_sequence"}).AddRow(nil, nil, nil))
}

func TestMapShardCachesAnEmptyPartitionWithItsTimeWindow(t *testing.T) {
	flow, mock, cleanup := newMock(t)
	defer cleanup()
	eng := NewEngine(flow, nil, nil, defaultSettings())

	q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
	s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_202400105", MapPartition: "", MapQuery: "SELECT col FROM raw"}

	expectEmptySignature(mock)
	expectSequenceKept(mock)
	mock.ExpectQuery("FROM parallel_database_query_shard_cache").
		WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}))
	mock.ExpectQuery("SELECT col FROM raw").
		WillReturnRows(sqlmock.NewRows([]string{"col"}))
	mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache").
		WithArgs("sig", "plugin_flowview_raw_202400105", "", "2024-01-02 05:00:00", "2024-01-02 06:00:00", int64(0), int64(0), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(0, 1))

	if rows, wasCached, err := eng.mapShard(context.Background(), q, s); err != nil || wasCached || len(rows) != 0 {
		t.Fatalf("expected an empty scan that is cached, got rows=%d cached=%v err=%v", len(rows), wasCached, err)
	}
}

func TestMapShardServesAnEmptyPartitionFromTheCacheWhileItStaysEmpty(t *testing.T) {
	for name, c := range map[string]struct {
		seq, count int64
		hit        bool
	}{
		"still empty":              {0, 0, true},
		"cached when it had flows": {9, 4, false},
	} {
		t.Run(name, func(t *testing.T) {
			flow, mock, cleanup := newMock(t)
			defer cleanup()
			eng := NewEngine(flow, nil, nil, defaultSettings())

			q := &queryRow{ID: 3, MD5SumTables: "sig", MapTable: "map_3", MapRangeParams: []byte(testRange)}
			s := shardRow{ShardID: 1, FullScan: true, MapTable: "plugin_flowview_raw_2024001", MapPartition: "", MapQuery: "SELECT col FROM raw"}

			expectEmptySignature(mock)
			expectSequenceKept(mock)
			mock.ExpectQuery("SELECT results, min_date, max_date, max_sequence, row_count").
				WillReturnRows(sqlmock.NewRows([]string{"results", "min_date", "max_date", "max_sequence", "row_count"}).
					AddRow([]byte(`[]`), "2024-01-02 00:00:00", "2024-01-03 00:00:00", c.seq, c.count))

			if c.hit {
				mock.ExpectExec("SET cached_shards = cached_shards \\+ 1").WillReturnResult(sqlmock.NewResult(0, 1))
			} else {
				mock.ExpectExec("DELETE FROM parallel_database_query_shard_cache WHERE md5sum").WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectQuery("SELECT col FROM raw").WillReturnRows(sqlmock.NewRows([]string{"col"}))
				mock.ExpectExec("INSERT INTO parallel_database_query_shard_cache").WillReturnResult(sqlmock.NewResult(0, 1))
			}

			if _, wasCached, err := eng.mapShard(context.Background(), q, s); err != nil || wasCached != c.hit {
				t.Fatalf("expected cached=%v, got cached=%v err=%v", c.hit, wasCached, err)
			}
		})
	}
}

func TestPartitionWindow(t *testing.T) {
	for table, want := range map[string][2]string{
		"plugin_flowview_raw_2024001":   {"2024-01-02 00:00:00", "2024-01-03 00:00:00"},
		"plugin_flowview_raw_202630521": {"2026-11-02 21:00:00", "2026-11-02 22:00:00"},
	} {
		if start, end, ok := partitionWindow(table); !ok || start != want[0] || end != want[1] {
			t.Fatalf("%s: got %s to %s ok=%v", table, start, end, ok)
		}
	}

	if _, _, ok := partitionWindow("plugin_flowview_raw_20240"); ok {
		t.Fatalf("expected no window for a name that is neither a day nor an hour")
	}
}

func TestPartitionWithinRange(t *testing.T) {
	cases := map[string]struct {
		sig  partitionSignature
		rng  string
		want bool
	}{
		"inside":         {partitionSignature{minDate: "2024-01-02 00:00:00.000000", maxDate: "2024-01-02 23:00:00", ok: true}, testRange, true},
		"a flow past it": {partitionSignature{minDate: "2024-01-02 00:00:00", maxDate: "2024-01-06 00:00:00", ok: true}, testRange, false},
		"no range":       {partitionSignature{minDate: "2024-01-02 00:00:00", maxDate: "2024-01-02 23:00:00", ok: true}, ``, false},
		"bad dates":      {partitionSignature{minDate: "x", maxDate: "y", ok: true}, testRange, false},
	}
	for name, c := range cases {
		if got := c.sig.within([]byte(c.rng)); got != c.want {
			t.Errorf("%s: got %v, want %v", name, got, c.want)
		}
	}
}

func TestReadPoolHonoursLiveSetting(t *testing.T) {
	flow, _, cleanupF := newMock(t)
	defer cleanupF()
	ms, _, cleanupM := newMock(t)
	defer cleanupM()

	settings := defaultSettings()
	eng := NewEngine(flow, ms, nil, settings)

	if eng.readPool() != flow {
		t.Fatalf("maxscale off -> should read from flow pool")
	}

	settings.mu.Lock()
	settings.useMaxScale = true
	settings.mu.Unlock()
	if eng.readPool() != ms {
		t.Fatalf("maxscale on -> should read from maxscale pool")
	}

	// No maxscale pool configured -> always flow, even if the setting is on.
	eng2 := NewEngine(flow, nil, nil, settings)
	if eng2.readPool() != flow {
		t.Fatalf("no maxscale pool -> must fall back to flow")
	}
}

// The API sends a complete, bounded query and no shards. No cache or
// intermediate table is involved and a failed scan must not publish rows.
func TestScopedRead(t *testing.T) {
	for _, tc := range []struct {
		name, table, statement string
		cancel, scanError      bool
	}{
		{"success", "", "SELECT HEX(addr) FROM flows WHERE device_id = ? LIMIT 2", false, false},
		{"wrong table", "map_5", "SELECT 1", false, false},
		{"missing statement", "", "", false, false},
		{"cancel before scan", "", "SELECT 1", true, false},
		{"unavailable", "", "SELECT HEX(addr) FROM flows WHERE device_id = ? LIMIT 2", false, true},
	} {
		t.Run(tc.name, func(t *testing.T) {
			db, mock, cleanup := newMock(t)
			defer cleanup()
			eng := NewEngine(db, nil, nil, defaultSettings())
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			if tc.cancel {
				cancel()
			}
			q := &queryRow{ID: 13, MapTable: tc.table, ReduceQuery: []byte(`{"scoped_read":true,"sql_query":"` + tc.statement + `","sql_params":[42]}`)}
			if tc.name == "success" || tc.scanError {
				query := mock.ExpectQuery("SELECT HEX").WithArgs(int64(42))
				if tc.scanError {
					query.WillReturnError(context.DeadlineExceeded)
				} else {
					query.WillReturnRows(sqlmock.NewRows([]string{"packed_item"}).AddRow("C0000201"))
					mock.ExpectExec("UPDATE parallel_database_query SET results").WithArgs([]byte(`[{"packed_item":"C0000201"}]`), int64(13)).WillReturnResult(sqlmock.NewResult(0, 1))
					mock.ExpectExec("DELETE FROM parallel_database_query_shard").WithArgs(int64(13)).WillReturnResult(sqlmock.NewResult(0, 0))
				}
			}
			err := eng.reduce(ctx, q)
			if (err == nil) != (tc.name == "success") || eng.settings.activeShards != 0 {
				t.Fatalf("reduce error %v, workers held %d", err, eng.settings.activeShards)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}
