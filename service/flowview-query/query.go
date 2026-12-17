package main

import (
	"bytes"
	"context"
	"database/sql"
	"encoding/json"
	"fmt"
	"io"
	"math"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// Engine runs parallel map-reduce queries against the FlowView database,
// mirroring parallel_database_parent_runner / parallel_database_child_runner.
type Engine struct {
	flow     *sql.DB // primary flow connection (intermediary + cache writes, reduce)
	maxscale *sql.DB // optional MaxScale RW-split pool for map reads (nil = disabled)
	cacti    *sql.DB // Cacti control DB (settings)
	settings *Settings

	signatureKept atomic.Bool // the shard cache has max_sequence and row_count, once seen it stays

	// cold full-scan shards being scanned, by cache key, so one request of this
	// process scans each and the others wait for what it caches
	scansMu  sync.Mutex
	scans    map[scanKey]chan struct{}
	scansEnd atomic.Uint64 // scans finished, so a claim can tell one ended since the cache was read
}

// scanKey is the cache key of a full-scan shard.
type scanKey struct{ md5sum, table, partition string }

func NewEngine(flow, maxscale, cacti *sql.DB, settings *Settings) *Engine {
	return &Engine{
		flow:     flow,
		maxscale: maxscale,
		cacti:    cacti,
		settings: settings,
		scans:    map[scanKey]chan struct{}{},
	}
}

// claimScan makes the caller the one request that scans key, returning the
// release it must call, or returns the channel that closes when the request
// scanning it now is done.
func (e *Engine) claimScan(key scanKey) (func(), <-chan struct{}) {
	e.scansMu.Lock()
	defer e.scansMu.Unlock()

	if done, ok := e.scans[key]; ok {
		return nil, done
	}

	done := make(chan struct{})
	e.scans[key] = done

	return func() {
		// counted before the key is free, so the next claim of it sees this scan ended
		e.scansMu.Lock()
		e.scansEnd.Add(1)
		delete(e.scans, key)
		e.scansMu.Unlock()
		close(done)
	}, nil
}

// readPool returns the pool for map (read) queries, honouring the live
// flowview_use_maxscale setting when a MaxScale pool is configured.
func (e *Engine) readPool() *sql.DB {
	if e.maxscale != nil && e.settings.UseMaxScale() {
		return e.maxscale
	}
	return e.flow
}

// RunQueries executes each requested query to completion (writing results and
// marking it complete), returning per-query stats.
func (e *Engine) RunQueries(ctx context.Context, ids []int64) (*RunResponse, error) {
	resp := &RunResponse{Stats: map[string]Stats{}}

	for _, id := range ids {
		st, err := e.RunQuery(ctx, id)
		if err != nil {
			return resp, fmt.Errorf("query %d: %w", id, err)
		}
		resp.Completed = append(resp.Completed, id)
		resp.Stats[fmt.Sprintf("%d", id)] = st
	}

	return resp, nil
}

// RunQuery runs one query_id: the map phase fans out across a bounded worker
// pool (one shard per partition, cache-aware), then the reduce phase writes
// the final result set and marks the query complete.
func (e *Engine) RunQuery(ctx context.Context, id int64) (Stats, error) {
	threads := e.settings.Threads()

	q, err := e.fetchQuery(ctx, id)
	if err != nil {
		return Stats{}, err
	}

	shards, err := e.fetchShards(ctx, id)
	if err != nil {
		return Stats{}, err
	}

	var (
		wg       sync.WaitGroup
		mu       sync.Mutex
		cached   int
		firstErr error
	)

	for _, shard := range shards {
		// Acquire before starting a goroutine so waiting work stays in the slice.
		if err := e.settings.acquireShard(ctx); err != nil {
			wg.Wait()
			if firstErr != nil {
				return Stats{}, firstErr
			}
			return Stats{}, err
		}
		wg.Add(1)
		go func(s shardRow) {
			defer wg.Done()
			defer e.settings.releaseShard()

			wasCached, err := e.runShard(ctx, q, s)

			mu.Lock()
			defer mu.Unlock()
			if err != nil {
				if firstErr == nil {
					firstErr = err
				}
				return
			}
			if wasCached {
				cached++
			}
		}(shard)
	}

	wg.Wait()

	if firstErr != nil {
		return Stats{}, firstErr
	}

	if err := e.reduce(ctx, q); err != nil {
		return Stats{}, err
	}

	return Stats{Threads: threads, Shards: len(shards), Cached: cached}, nil
}

// runShard runs (or cache-serves) one partition's map query and stages the
// output in the query's intermediary map table.
func (e *Engine) runShard(ctx context.Context, q *queryRow, s shardRow) (bool, error) {
	if _, err := e.flow.ExecContext(ctx,
		`UPDATE parallel_database_query_shard SET status = 'running' WHERE query_id = ? AND shard_id = ?`,
		q.ID, s.ShardID); err != nil {
		return false, err
	}

	rows, cached, err := e.mapShard(ctx, q, s)
	if err != nil {
		return false, fmt.Errorf("map shard %s: %w", s.MapTable, err)
	}
	if cached {
		e.settings.metrics.cacheHits.Add(1)
	} else {
		e.settings.metrics.mapScans.Add(1)
	}

	if len(rows) > 0 {
		if err := insertRows(ctx, e.flow, q.MapTable, rows); err != nil {
			return false, fmt.Errorf("stage shard %s: %w", s.MapTable, err)
		}
	}

	if _, err := e.flow.ExecContext(ctx,
		`UPDATE parallel_database_query_shard SET status = 'finished', completed = CURRENT_TIMESTAMP WHERE query_id = ? AND shard_id = ?`,
		q.ID, s.ShardID); err != nil {
		return false, err
	}

	if _, err := e.flow.ExecContext(ctx,
		`UPDATE parallel_database_query SET finished_shards = finished_shards + 1 WHERE id = ?`, q.ID); err != nil {
		return false, err
	}

	return cached, nil
}

// mapShard returns the shard's map output, serving a full-scan shard from the
// shared cache when present (and populating it on a miss).  It follows the
// contract of the PHP shard worker: the partition's signature is read first,
// the cache is used or written only while every flow of the partition lies
// inside the query's range, a cached result whose signature no longer matches
// is rebuilt, and a scan whose result is cached runs on the primary pool its
// signature was read from rather than on a MaxScale replica that may lag.
//
// Of the requests that miss the cache of a partition together, one scans it
// and the others wait, then read the signature, range and cache again, as the
// PHP worker does after its lock.  A waiter holds no database connection and
// gives its worker slot back while it waits; the scanning request never waits
// on another, so neither can deadlock.
func (e *Engine) mapShard(ctx context.Context, q *queryRow, s shardRow) ([]*OrderedRow, bool, error) {
	var sig partitionSignature
	cacheable := false
	key := scanKey{q.MD5SumTables, s.MapTable, s.MapPartition}

	var release func()
	defer func() {
		if release != nil {
			release()
		}
	}()

	for {
		if s.FullScan {
			sig = e.signature(ctx, s.MapTable)
			// a partition without flows has none outside the range; its empty result is cached once the cache keeps the count that tells it is still empty
			cacheable = sig.ok && ((sig.empty && e.keepsSignature(ctx)) || (!sig.empty && sig.within(q.MapRangeParams)))
		}

		if !cacheable {
			break
		}

		ended := e.scansEnd.Load()

		if rows, ok, err := e.cacheGet(ctx, q.MD5SumTables, s, sig); err != nil {
			return nil, false, err
		} else if ok {
			if _, uerr := e.flow.ExecContext(ctx,
				`UPDATE parallel_database_query SET cached_shards = cached_shards + 1 WHERE id = ?`, q.ID); uerr != nil {
				return nil, false, uerr
			}
			return rows, true, nil
		}

		if release != nil {
			break
		}

		var wait <-chan struct{}
		if release, wait = e.claimScan(key); release != nil {
			// a scan that ended after the cache was read may have cached this one, so it is read again
			if e.scansEnd.Load() == ended {
				break
			}
			continue
		}

		if err := e.settings.yieldShard(ctx, wait); err != nil {
			return nil, false, err
		}
	}

	pool := e.readPool()
	if cacheable {
		pool = e.flow
	}

	rows, err := e.queryDB(ctx, pool, s.MapQuery, decodeParams(s.MapParams))
	if err != nil {
		return nil, false, err
	}

	if cacheable {
		if err := e.cachePut(ctx, q.MD5SumTables, s, rows, sig); err != nil {
			logf("cache write %s/%s failed: %v", s.MapTable, s.MapPartition, err)
		}
	}

	return rows, false, nil
}

// partitionSignature is what a cached full-scan shard is checked against: the
// partition's MIN(start_time), MAX(end_time), MAX(sequence) and COUNT(*), as
// flowview_partition_signature() reads it.  The raw partitions are only added
// to, and sequence is their auto increment key; the count shows a flow that
// InnoDB committed after one with a higher sequence.
type partitionSignature struct {
	minDate     string
	maxDate     string
	maxSequence int64
	rowCount    int64
	empty       bool // no flows, so no bounds, as flowview_partition_is_empty() tells it
	ok          bool
}

const sqlTimeLayout = "2006-01-02 15:04:05"

// rawPartition is the name of a raw flow partition, the only tables a
// full-scan shard reads.
var rawPartition = regexp.MustCompile(`^plugin_flowview_raw_[0-9]+$`)

// signature reads a partition's signature from the primary pool.
func (e *Engine) signature(ctx context.Context, table string) partitionSignature {
	if !rawPartition.MatchString(table) {
		return partitionSignature{}
	}

	// run as the map queries are, so the name, checked above, is the only part not fixed.
	// The count is its own statement, as with it the bounds are no longer answered from
	// the index ends on InnoDB, and it is read first: a flow committed between the two
	// reads then moves the bounds, which the range check sees, and not the count, so the
	// next read finds the count changed and scans the shard again.
	counts, err := e.queryDB(ctx, e.flow, "SELECT COUNT(*) AS row_count FROM "+quoteTable(table), nil)
	if err != nil || len(counts) != 1 {
		return partitionSignature{}
	}

	rows, err := e.queryDB(ctx, e.flow,
		"SELECT MIN(start_time) AS min_date, MAX(end_time) AS max_date, MAX(sequence) AS max_sequence FROM "+quoteTable(table), nil)
	if err != nil || len(rows) != 1 {
		return partitionSignature{}
	}

	rowCount := sqlInt(counts[0].Vals["row_count"])
	maxSequence := sqlInt(rows[0].Vals["max_sequence"])

	// a flow committed between the two reads shows in MAX(sequence) but not the count, so both have to say it is empty
	if rows[0].Vals["min_date"] == nil && rows[0].Vals["max_date"] == nil && rowCount == 0 && maxSequence == 0 {
		return partitionSignature{empty: true, ok: true}
	}

	minDate, ok1 := rows[0].Vals["min_date"].(string)
	maxDate, ok2 := rows[0].Vals["max_date"].(string)
	if !ok1 || !ok2 {
		return partitionSignature{}
	}

	return partitionSignature{
		minDate:     minDate,
		maxDate:     maxDate,
		maxSequence: maxSequence,
		rowCount:    rowCount,
		ok:          true,
	}
}

// partitionWindow is the time window a raw partition is named for, as
// flowview_table_name_to_time() reads it: plugin_flowview_raw_YYYYDDD for a day
// and plugin_flowview_raw_YYYYDDDHH for an hour, DDD counted from 0.  It is what
// is kept as the bounds of a partition without flows.
func partitionWindow(table string) (string, string, bool) {
	suffix := strings.TrimPrefix(table, "plugin_flowview_raw_")
	if !rawPartition.MatchString(table) || (len(suffix) != 7 && len(suffix) != 9) {
		return "", "", false
	}

	year, _ := strconv.Atoi(suffix[0:4])
	day, _ := strconv.Atoi(suffix[4:7])
	start := time.Date(year, time.January, 1, 0, 0, 0, 0, time.UTC).AddDate(0, 0, day)
	end := start.AddDate(0, 0, 1)

	if len(suffix) == 9 {
		hour, _ := strconv.Atoi(suffix[7:9])
		start = start.Add(time.Duration(hour) * time.Hour)
		end = start.Add(time.Hour)
	}

	return start.Format(sqlTimeLayout), end.Format(sqlTimeLayout), true
}

// sqlInt reads an integer column as the driver returns it, a string over the
// text protocol or an int64.
func sqlInt(v any) int64 {
	switch t := v.(type) {
	case int64:
		return t
	case uint64:
		// the driver returns an UNSIGNED column, as MAX(sequence) is, as uint64
		if t > math.MaxInt64 {
			return math.MaxInt64
		}
		return int64(t)
	case string:
		n, _ := strconv.ParseInt(t, 10, 64)
		return n
	}
	return 0
}

// within reports whether every flow of the partition lies inside the query's
// range, as flowview_partition_within_range() does.  The times have no zone,
// and the database compares them as they are written, so they are read as UTC,
// where no daylight saving change moves one.
func (p partitionSignature) within(rangeParams []byte) bool {
	var bounds []string
	if err := json.Unmarshal(rangeParams, &bounds); err != nil || len(bounds) < 2 {
		return false
	}

	first, err1 := time.ParseInLocation(sqlTimeLayout, p.minDate, time.UTC)
	last, err2 := time.ParseInLocation(sqlTimeLayout, p.maxDate, time.UTC)
	start, err3 := time.ParseInLocation(sqlTimeLayout, bounds[0], time.UTC)
	end, err4 := time.ParseInLocation(sqlTimeLayout, bounds[1], time.UTC)
	if err1 != nil || err2 != nil || err3 != nil || err4 != nil {
		return false
	}

	return start.Before(first) && end.After(last)
}

// sameTime compares two database times to the second, as the cache keeps whole
// seconds and the partitions microseconds.
func sameTime(a, b string) bool {
	ta, err1 := time.ParseInLocation(sqlTimeLayout, a, time.UTC)
	tb, err2 := time.ParseInLocation(sqlTimeLayout, b, time.UTC)
	if err1 != nil || err2 != nil {
		return false
	}
	return math.Abs(ta.Sub(tb).Seconds()) <= 1
}

// keepsSignature reports whether the shard cache has the max_sequence and
// row_count columns, which the plugin's upgrade adds.
func (e *Engine) keepsSignature(ctx context.Context) bool {
	if e.signatureKept.Load() {
		return true
	}

	var n int
	err := e.flow.QueryRowContext(ctx,
		`SELECT COUNT(*) FROM information_schema.COLUMNS
		 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parallel_database_query_shard_cache' AND COLUMN_NAME IN ('max_sequence', 'row_count')`).Scan(&n)
	if err == nil && n == 2 {
		e.signatureKept.Store(true)
		return true
	}
	return false
}

// reduce runs the reduce query over the intermediary map table, stores the
// results and marks the query complete (then clears its shards).
func (e *Engine) reduce(ctx context.Context, q *queryRow) error {
	var stru reduceStruct
	if err := json.Unmarshal(q.ReduceQuery, &stru); err != nil {
		return fmt.Errorf("decode reduce_query: %w", err)
	}

	var b strings.Builder
	b.WriteString(stru.SQLQuery)
	b.WriteString(" FROM ")
	b.WriteString(quoteTable(q.MapTable))
	appendClause(&b, stru.SQLWhere)
	appendClause(&b, stru.SQLGroupBy)
	appendClause(&b, stru.SQLHaving)
	appendClause(&b, stru.SQLOrder)
	appendClause(&b, stru.SQLLimit)

	data, err := e.queryDB(ctx, e.flow, b.String(), stru.SQLParams)
	if err != nil {
		return fmt.Errorf("reduce: %w", err)
	}

	blob, err := json.Marshal(data)
	if err != nil {
		return err
	}

	if _, err := e.flow.ExecContext(ctx,
		`UPDATE parallel_database_query SET results = ?, status = 'complete' WHERE id = ?`, blob, q.ID); err != nil {
		return err
	}

	if _, err := e.flow.ExecContext(ctx,
		`DELETE FROM parallel_database_query_shard WHERE query_id = ?`, q.ID); err != nil {
		return err
	}

	return nil
}

func (e *Engine) fetchQuery(ctx context.Context, id int64) (*queryRow, error) {
	q := &queryRow{}
	err := e.flow.QueryRowContext(ctx,
		`SELECT id, md5sum_tables, map_table, reduce_query, map_range_params FROM parallel_database_query WHERE id = ?`, id).
		Scan(&q.ID, &q.MD5SumTables, &q.MapTable, &q.ReduceQuery, &q.MapRangeParams)
	if err != nil {
		return nil, err
	}
	return q, nil
}

func (e *Engine) fetchShards(ctx context.Context, id int64) ([]shardRow, error) {
	rows, err := e.flow.QueryContext(ctx,
		`SELECT shard_id, full_scan, map_table, map_partition, map_query, map_params
		 FROM parallel_database_query_shard WHERE query_id = ? ORDER BY shard_id`, id)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var out []shardRow
	for rows.Next() {
		var s shardRow
		var full int
		if err := rows.Scan(&s.ShardID, &full, &s.MapTable, &s.MapPartition, &s.MapQuery, &s.MapParams); err != nil {
			return nil, err
		}
		s.FullScan = full != 0
		out = append(out, s)
	}
	return out, rows.Err()
}

// cacheGet looks up a cached full-scan shard result, and removes it when it no
// longer matches the partition's signature: flows were added since, or it was
// cached before max_sequence was kept and may already miss some.
func (e *Engine) cacheGet(ctx context.Context, md5sum string, s shardRow, sig partitionSignature) ([]*OrderedRow, bool, error) {
	var blob []byte
	var minDate, maxDate string
	var seq, count sql.NullInt64

	kept := e.keepsSignature(ctx)

	var err error
	if kept {
		err = e.flow.QueryRowContext(ctx,
			`SELECT results, min_date, max_date, max_sequence, row_count FROM parallel_database_query_shard_cache
			 WHERE md5sum = ? AND map_table = ? AND map_partition = ?`,
			md5sum, s.MapTable, s.MapPartition).Scan(&blob, &minDate, &maxDate, &seq, &count)
	} else {
		err = e.flow.QueryRowContext(ctx,
			`SELECT results, min_date, max_date FROM parallel_database_query_shard_cache
			 WHERE md5sum = ? AND map_table = ? AND map_partition = ?`,
			md5sum, s.MapTable, s.MapPartition).Scan(&blob, &minDate, &maxDate)
	}

	if err == sql.ErrNoRows {
		return nil, false, nil
	}
	if err != nil {
		return nil, false, err
	}

	// an empty partition's cached result is current while the partition and what the cache kept are both empty
	matches := seq.Valid && count.Valid && seq.Int64 == sig.maxSequence && count.Int64 == sig.rowCount
	stale := !sameTime(minDate, sig.minDate) || !sameTime(maxDate, sig.maxDate) || (kept && (!matches || seq.Int64 == 0))
	if sig.empty {
		stale = !kept || !matches
	}

	if stale {
		logf("cached shard of %s is out of date, scanning it again", s.MapTable)

		if _, derr := e.flow.ExecContext(ctx,
			`DELETE FROM parallel_database_query_shard_cache WHERE md5sum = ? AND map_table = ? AND map_partition = ?`,
			md5sum, s.MapTable, s.MapPartition); derr != nil {
			return nil, false, derr
		}
		return nil, false, nil
	}

	rows, derr := decodeRows(blob)
	if derr != nil {
		return nil, false, nil // corrupt cache row -> treat as miss
	}
	return rows, true, nil
}

// cachePut stores a full-scan shard result keyed exactly like the PHP cache,
// with the signature read before the scan, so a flow added while it ran leaves
// the cached result out of date rather than current.
func (e *Engine) cachePut(ctx context.Context, md5sum string, s shardRow, rows []*OrderedRow, sig partitionSignature) error {
	blob, err := json.Marshal(rows)
	if err != nil {
		return err
	}

	// the cache keeps no NULL bounds, so a partition without flows keeps its time window
	if sig.empty {
		start, end, ok := partitionWindow(s.MapTable)
		if !ok {
			return fmt.Errorf("no time window for %s", s.MapTable)
		}
		sig.minDate, sig.maxDate = start, end
	}

	if e.keepsSignature(ctx) {
		_, err = e.flow.ExecContext(ctx,
			`INSERT INTO parallel_database_query_shard_cache
				(md5sum, map_table, map_partition, min_date, max_date, max_sequence, row_count, results)
			 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
			 ON DUPLICATE KEY UPDATE min_date = VALUES(min_date), max_date = VALUES(max_date), max_sequence = VALUES(max_sequence), row_count = VALUES(row_count), results = VALUES(results), date_created = CURRENT_TIMESTAMP`,
			md5sum, s.MapTable, s.MapPartition, sig.minDate, sig.maxDate, sig.maxSequence, sig.rowCount, blob)
		return err
	}

	_, err = e.flow.ExecContext(ctx,
		`INSERT INTO parallel_database_query_shard_cache
			(md5sum, map_table, map_partition, min_date, max_date, results)
		 VALUES (?, ?, ?, ?, ?, ?)
		 ON DUPLICATE KEY UPDATE min_date = VALUES(min_date), max_date = VALUES(max_date), results = VALUES(results), date_created = CURRENT_TIMESTAMP`,
		md5sum, s.MapTable, s.MapPartition, sig.minDate, sig.maxDate, blob)

	return err
}

func (e *Engine) queryDB(ctx context.Context, db *sql.DB, query string, params []any) ([]*OrderedRow, error) {
	rows, err := db.QueryContext(ctx, query, normalizeParams(params)...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	return scanRows(rows)
}

// --- helpers ---

func appendClause(b *strings.Builder, clause string) {
	if clause != "" {
		b.WriteString(" ")
		b.WriteString(clause)
	}
}

func scanRows(rows *sql.Rows) ([]*OrderedRow, error) {
	cols, err := rows.Columns()
	if err != nil {
		return nil, err
	}

	out := make([]*OrderedRow, 0, 64)

	for rows.Next() {
		vals := make([]any, len(cols))
		ptrs := make([]any, len(cols))
		for i := range vals {
			ptrs[i] = &vals[i]
		}
		if err := rows.Scan(ptrs...); err != nil {
			return nil, err
		}

		row := &OrderedRow{Cols: append([]string(nil), cols...), Vals: make(map[string]any, len(cols))}
		for i, c := range cols {
			row.Vals[c] = normalizeVal(vals[i])
		}
		out = append(out, row)
	}

	return out, rows.Err()
}

func insertRows(ctx context.Context, db *sql.DB, table string, rows []*OrderedRow) error {
	if len(rows) == 0 {
		return nil
	}

	cols := rows[0].Cols
	const batch = 500

	for i := 0; i < len(rows); i += batch {
		end := i + batch
		if end > len(rows) {
			end = len(rows)
		}
		chunk := rows[i:end]

		var b strings.Builder
		b.WriteString("INSERT INTO ")
		b.WriteString(quoteTable(table))
		b.WriteString(" (")
		for j, c := range cols {
			if j > 0 {
				b.WriteString(", ")
			}
			b.WriteString("`")
			b.WriteString(c)
			b.WriteString("`")
		}
		b.WriteString(") VALUES ")

		params := make([]any, 0, len(chunk)*len(cols))
		for r, row := range chunk {
			if r > 0 {
				b.WriteString(", ")
			}
			b.WriteString("(")
			for j, c := range cols {
				if j > 0 {
					b.WriteString(", ")
				}
				b.WriteString("?")
				params = append(params, normalizeParam(row.Vals[c]))
			}
			b.WriteString(")")
		}

		if _, err := db.ExecContext(ctx, b.String(), params...); err != nil {
			return err
		}
	}

	return nil
}

func decodeParams(raw []byte) []any {
	if len(bytes.TrimSpace(raw)) == 0 {
		return nil
	}
	var out []any
	if err := json.Unmarshal(raw, &out); err != nil {
		return nil
	}
	return out
}

func decodeRows(blob []byte) ([]*OrderedRow, error) {
	dec := json.NewDecoder(bytes.NewReader(blob))
	dec.UseNumber()

	tok, err := dec.Token()
	if err != nil {
		return nil, err
	}
	if d, ok := tok.(json.Delim); !ok || d != '[' {
		return nil, fmt.Errorf("expected shard array")
	}

	var out []*OrderedRow
	for dec.More() {
		row, err := decodeObject(dec)
		if err != nil {
			return nil, err
		}
		out = append(out, row)
	}
	if _, err := dec.Token(); err != nil { // closing bracket
		return nil, err
	}
	if _, err := dec.Token(); err != io.EOF {
		return nil, fmt.Errorf("unexpected data after shard array")
	}
	return out, nil
}

func decodeObject(dec *json.Decoder) (*OrderedRow, error) {
	tok, err := dec.Token()
	if err != nil {
		return nil, err
	}
	if d, ok := tok.(json.Delim); !ok || d != '{' {
		return nil, fmt.Errorf("expected object")
	}

	row := &OrderedRow{Vals: map[string]any{}}
	for dec.More() {
		keyTok, err := dec.Token()
		if err != nil {
			return nil, err
		}
		key, _ := keyTok.(string)

		var val any
		if err := dec.Decode(&val); err != nil {
			return nil, err
		}
		row.Cols = append(row.Cols, key)
		row.Vals[key] = val
	}
	if _, err := dec.Token(); err != nil { // closing brace
		return nil, err
	}

	return row, nil
}

func normalizeVal(v any) any {
	switch t := v.(type) {
	case []byte:
		return string(t)
	case time.Time:
		// Match the PHP backend's SQL datetime strings (not RFC3339) so detailed
		// reports and warm-cache DATETIME reinsertion keep the same format.
		return t.Format("2006-01-02 15:04:05")
	default:
		return v
	}
}

func normalizeParam(v any) any {
	switch n := v.(type) {
	case float64:
		if n == math.Trunc(n) && !math.IsInf(n, 0) {
			return int64(n)
		}
		return n
	case json.Number:
		if i, err := n.Int64(); err == nil {
			return i
		}
		if f, err := n.Float64(); err == nil {
			return f
		}
		return n.String()
	default:
		return v
	}
}

func normalizeParams(in []any) []any {
	out := make([]any, len(in))
	for i, v := range in {
		out[i] = normalizeParam(v)
	}
	return out
}

// quoteTable backtick-quotes a (possibly schema-qualified) table identifier.
func quoteTable(name string) string {
	parts := strings.Split(name, ".")
	for i, p := range parts {
		parts[i] = "`" + strings.ReplaceAll(p, "`", "``") + "`"
	}
	return strings.Join(parts, ".")
}
