package main

import (
	"context"
	"database/sql"
	"fmt"
	"os"
	"testing"
	"time"
)

// TestSignatureAgainstARealDatabase reads a partition signature from MariaDB or
// MySQL, as sqlmock hands every value over as the test wrote it and cannot show
// the type the driver returns for BIGINT UNSIGNED.  go-sql-driver/mysql v1.8
// returned MAX(sequence) as uint64, which read as 0, so every cached shard looked
// stale and the next materialization removed it.
func TestSignatureAgainstARealDatabase(t *testing.T) {
	dsn := os.Getenv("FLOWVIEW_QUERY_TEST_DSN")
	if dsn == "" {
		t.Skip("set FLOWVIEW_QUERY_TEST_DSN to run against MariaDB or MySQL")
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		t.Fatalf("sql.Open: %v", err)
	}
	defer db.Close()

	ctx := context.Background()
	table := fmt.Sprintf("plugin_flowview_raw_9%d", time.Now().UnixNano()%1000000000)

	// past MaxUint32, so a driver that narrows the value is caught as well
	if _, err := db.ExecContext(ctx, "CREATE TABLE `"+table+"` ("+
		"`sequence` bigint(20) unsigned NOT NULL AUTO_INCREMENT, "+
		"`start_time` timestamp(6) NOT NULL DEFAULT '0000-00-00 00:00:00.000000', "+
		"`end_time` timestamp(6) NOT NULL DEFAULT '0000-00-00 00:00:00.000000', "+
		"PRIMARY KEY (`sequence`)) AUTO_INCREMENT=4294967296"); err != nil {
		t.Fatalf("create %s: %v", table, err)
	}
	t.Cleanup(func() { db.Exec("DROP TABLE IF EXISTS `" + table + "`") })

	if _, err := db.ExecContext(ctx, "INSERT INTO `"+table+"` (start_time, end_time) VALUES "+
		"('2024-01-02 00:00:00', '2024-01-02 00:05:00'), ('2024-01-02 00:10:00', '2024-01-02 00:15:00')"); err != nil {
		t.Fatalf("insert into %s: %v", table, err)
	}

	sig := NewEngine(db, nil, nil, defaultSettings()).signature(ctx, table)
	if !sig.ok || sig.empty || sig.maxSequence != 4294967297 || sig.rowCount != 2 || sig.minDate == "" || sig.maxDate == "" {
		t.Fatalf("unexpected signature %#v", sig)
	}
}
