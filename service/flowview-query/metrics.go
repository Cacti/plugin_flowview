package main

import (
	"database/sql"
	"sync/atomic"
	"time"
)

// timingBounds are the upper bounds of the timing buckets /health reports.
// They are fixed, so a report stays the same size however long the service runs.
var timingBounds = [...]time.Duration{
	10 * time.Millisecond, 50 * time.Millisecond, 100 * time.Millisecond, 500 * time.Millisecond,
	time.Second, 5 * time.Second, 10 * time.Second, 30 * time.Second, time.Minute, 5 * time.Minute,
}

// timings counts durations in timingBounds buckets, the last for longer ones.
type timings struct {
	buckets [len(timingBounds) + 1]atomic.Uint64
	count   atomic.Uint64
	sum     atomic.Int64 // nanoseconds
}

func (t *timings) observe(d time.Duration) {
	i := 0
	for i < len(timingBounds) && d > timingBounds[i] {
		i++
	}
	t.buckets[i].Add(1)
	t.count.Add(1)
	t.sum.Add(int64(d))
}

func (t *timings) report() map[string]any {
	bounds := make([]float64, len(timingBounds))
	for i, b := range timingBounds {
		bounds[i] = b.Seconds()
	}
	counts := make([]uint64, len(t.buckets))
	for i := range t.buckets {
		counts[i] = t.buckets[i].Load()
	}
	return map[string]any{
		"bounds_seconds": bounds,
		"counts":         counts,
		"count":          t.count.Load(),
		"sum_seconds":    time.Duration(t.sum.Load()).Seconds(),
	}
}

// metrics are aggregate counters of where reports spend their time.  They
// carry no query id, SQL, address or partition name.
type metrics struct {
	slotWaiting atomic.Int64 // shards waiting for a worker slot now
	slotWaits   timings      // waits for a worker slot, of the shards that had to wait
	requests    timings      // /run requests
	cancelled   atomic.Uint64
	cacheHits   atomic.Uint64
	mapScans    atomic.Uint64
}

// poolReport is the connection pool use of one database pool.
func poolReport(db *sql.DB) map[string]any {
	st := db.Stats()
	return map[string]any{
		"max_open":     st.MaxOpenConnections,
		"open":         st.OpenConnections,
		"in_use":       st.InUse,
		"idle":         st.Idle,
		"wait_count":   st.WaitCount,
		"wait_seconds": st.WaitDuration.Seconds(),
	}
}

// metricsReport is the "metrics" member of /health.  Each distinct database
// pool is reported once: FlowView's is the Cacti one when it uses the Cacti
// database.
func (e *Engine) metricsReport() map[string]any {
	s := e.settings
	m := &s.metrics

	s.mu.RLock()
	active, limit := s.activeShards, max(1, s.threads)
	s.mu.RUnlock()

	pools := map[string]any{}
	if e.flow != nil {
		pools["flowview"] = poolReport(e.flow)
	}
	if e.cacti != nil && e.cacti != e.flow {
		pools["cacti"] = poolReport(e.cacti)
	}
	if e.maxscale != nil {
		pools["maxscale"] = poolReport(e.maxscale)
	}

	return map[string]any{
		"shards": map[string]any{
			"active":  active,
			"limit":   limit,
			"waiting": m.slotWaiting.Load(),
			"waits":   m.slotWaits.report(),
		},
		"requests":   m.requests.report(),
		"cancelled":  m.cancelled.Load(),
		"cache_hits": m.cacheHits.Load(),
		"map_scans":  m.mapScans.Load(),
		"pools":      pools,
	}
}
