package main

import (
	"context"
	"os"
	"strings"
	"syscall"
	"testing"
	"testing/synctest"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/go-sql-driver/mysql"
)

func TestDSNDisablesParseTime(t *testing.T) {
	db := DBConfig{Host: "127.0.0.1", Port: 3306, User: "u", Password: "p", Database: "d"}
	dsn := db.dsn()
	if strings.Contains(dsn, "parseTime=true") {
		t.Fatalf("parseTime must be disabled so DATETIME arrives as a SQL string: %s", dsn)
	}
	if !strings.Contains(dsn, "charset=utf8mb4") {
		t.Fatalf("charset missing from dsn: %s", dsn)
	}
}

func TestDSNSetsThePollerTimeZone(t *testing.T) {
	db := DBConfig{Host: "db", User: "u", TimeZone: "Europe/Paris"}
	if !strings.Contains(db.dsn(), "time_zone=%27Europe%2FParis%27") {
		t.Fatalf("expected the session time zone in the dsn: %s", db.dsn())
	}
	if strings.Contains(DBConfig{Host: "db", User: "u"}.dsn(), "time_zone") {
		t.Fatalf("no time zone is set without one")
	}
}

func TestPollerTimeZone(t *testing.T) {
	db, mock, cleanup := newMock(t)
	defer cleanup()

	mock.ExpectQuery("SELECT timezone FROM poller WHERE id = 1").
		WillReturnRows(sqlmock.NewRows([]string{"timezone"}).AddRow("America/New_York"))
	if tz := pollerTimeZone(db); tz != "America/New_York" {
		t.Fatalf("got %q", tz)
	}

	// an older Cacti has no timezone column, and a user without the grant can not read it; both keep the server's
	for _, err := range []error{&mysql.MySQLError{Number: 1054, Message: "Unknown column 'timezone'"}, &mysql.MySQLError{Number: 1142, Message: "SELECT command denied"}} {
		mock.ExpectQuery("SELECT timezone FROM poller WHERE id = 1").WillReturnError(err)
		if tz := pollerTimeZone(db); tz != "" {
			t.Fatalf("got %q", tz)
		}
	}
}

func TestZoneKnown(t *testing.T) {
	db, mock, cleanup := newMock(t)
	defer cleanup()

	mock.ExpectQuery("CONVERT_TZ").WithArgs("America/New_York").
		WillReturnRows(sqlmock.NewRows([]string{"t"}).AddRow("2000-01-01 05:00:00"))
	if !zoneKnown(db, "America/New_York") {
		t.Fatalf("expected a known zone")
	}

	// without the server's time zone tables a named zone is unknown, and setting it would refuse every connection
	mock.ExpectQuery("CONVERT_TZ").WithArgs("Europe/Paris").
		WillReturnRows(sqlmock.NewRows([]string{"t"}).AddRow(nil))
	if zoneKnown(db, "Europe/Paris") {
		t.Fatalf("expected an unknown zone")
	}
}

func TestDSNDefaultsPort(t *testing.T) {
	db := DBConfig{Host: "db", User: "u"}
	if !strings.Contains(db.dsn(), "db:3306") {
		t.Fatalf("expected default port 3306: %s", db.dsn())
	}
}

func TestLoadConfigDefaults(t *testing.T) {
	c, err := LoadConfig("")
	if err != nil {
		t.Fatalf("LoadConfig: %v", err)
	}
	if c.ListenHost != "127.0.0.1" {
		t.Fatalf("default listen host should be loopback, got %q", c.ListenHost)
	}
	if c.SchedulerInterval.D() != 60*time.Second || c.SettingsRefresh.D() != 60*time.Second {
		t.Fatalf("default intervals wrong: %v / %v", c.SchedulerInterval.D(), c.SettingsRefresh.D())
	}
}

func TestLoadConfigTokenEnvOverride(t *testing.T) {
	t.Setenv("FLOWVIEW_QUERY_TOKEN", "s3cret")
	c, err := LoadConfig("")
	if err != nil {
		t.Fatalf("LoadConfig: %v", err)
	}
	if c.AuthToken != "s3cret" {
		t.Fatalf("env token not applied: %q", c.AuthToken)
	}
}

func TestLoadConfigFromFile(t *testing.T) {
	dir := t.TempDir()
	path := dir + "/cfg.json"
	body := `{"listen_host":"127.0.0.1","listen_port":9123,"scheduler_interval":"30s","auth_token":"file-tok"}`
	if err := os.WriteFile(path, []byte(body), 0o600); err != nil {
		t.Fatalf("write: %v", err)
	}
	c, err := LoadConfig(path)
	if err != nil {
		t.Fatalf("LoadConfig: %v", err)
	}
	if c.ListenPort != 9123 || c.AuthToken != "file-tok" || c.SchedulerInterval.D() != 30*time.Second {
		t.Fatalf("file config not applied: %#v", c)
	}
}

func TestLoadConfigListenPort(t *testing.T) {
	path := t.TempDir() + "/cfg.json"
	if err := os.WriteFile(path, []byte(`{"listen_port":0}`), 0o600); err != nil {
		t.Fatalf("write: %v", err)
	}

	// an unset or 0 port is the fixed default, never a free port that changes on each restart
	for _, p := range []string{"", path} {
		c, err := LoadConfig(p)
		if err != nil {
			t.Fatalf("LoadConfig(%q): %v", p, err)
		}
		if c.ListenPort != DefaultListenPort {
			t.Fatalf("LoadConfig(%q): port %d, want %d", p, c.ListenPort, DefaultListenPort)
		}
	}

	t.Setenv("FLOWVIEW_QUERY_PORT", "9200")
	if c, err := LoadConfig(path); err != nil || c.ListenPort != 9200 {
		t.Fatalf("env port not applied: %v %#v", err, c)
	}

	for _, bad := range []string{"http", "70000", "-1"} {
		t.Setenv("FLOWVIEW_QUERY_PORT", bad)
		if _, err := LoadConfig(path); err == nil {
			t.Fatalf("FLOWVIEW_QUERY_PORT=%q should be rejected", bad)
		}
	}
}

func TestLoadConfigIntervals(t *testing.T) {
	for _, field := range []string{"scheduler_interval", "settings_refresh"} {
		for _, tc := range []struct {
			name, body string
			want       time.Duration
			wantErr    bool
		}{
			{"omitted", `{}`, 60 * time.Second, false},
			{"zero", `{"` + field + `":"0s"}`, 60 * time.Second, false},
			{"positive", `{"` + field + `":"45s"}`, 45 * time.Second, false},
			{"negative", `{"` + field + `":"-1s"}`, 0, true},
		} {
			t.Run(field+"/"+tc.name, func(t *testing.T) {
				path := t.TempDir() + "/cfg.json"
				if err := os.WriteFile(path, []byte(tc.body), 0o600); err != nil {
					t.Fatalf("write: %v", err)
				}

				c, err := LoadConfig(path)
				if tc.wantErr {
					if err == nil || !strings.Contains(err.Error(), field) {
						t.Fatalf("want an error naming %s, got %v", field, err)
					}
					return
				}
				if err != nil {
					t.Fatalf("LoadConfig: %v", err)
				}

				got := c.SchedulerInterval.D()
				if field == "settings_refresh" {
					got = c.SettingsRefresh.D()
				}
				if got != tc.want {
					t.Fatalf("%s = %v, want %v", field, got, tc.want)
				}
			})
		}
	}
}

func TestDurationUnmarshal(t *testing.T) {
	var d Duration
	if err := d.UnmarshalJSON([]byte(`"2m"`)); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}
	if d.D() != 2*time.Minute {
		t.Fatalf("want 2m, got %v", d.D())
	}
	if err := d.UnmarshalJSON([]byte(`"not-a-duration"`)); err == nil {
		t.Fatalf("expected error for bad duration")
	}
}

func TestSettingsRefresh(t *testing.T) {
	cacti, mock, cleanup := newMock(t)
	defer cleanup()

	mock.ExpectQuery("SELECT value FROM settings").
		WithArgs("flowview_parallel_threads").
		WillReturnRows(mockSetting("8"))
	mock.ExpectQuery("SELECT value FROM settings").
		WithArgs("flowview_parallel_runlimit").
		WillReturnRows(mockSetting("120"))
	mock.ExpectQuery("SELECT value FROM settings").
		WithArgs("flowview_parallel_time_to_live").
		WillReturnRows(mockSetting("600"))
	mock.ExpectQuery("SELECT value FROM settings").
		WithArgs("flowview_use_maxscale").
		WillReturnRows(mockSetting("on"))

	s := defaultSettings()
	s.refresh(cacti)

	if s.Threads() != 8 {
		t.Fatalf("threads = %d, want 8", s.Threads())
	}
	if s.RunLimit() != 120*time.Second {
		t.Fatalf("runlimit = %v, want 120s", s.RunLimit())
	}
	if s.TimeToLive() != 600*time.Second {
		t.Fatalf("ttl = %v, want 600s", s.TimeToLive())
	}
	if !s.UseMaxScale() {
		t.Fatalf("maxscale should be on")
	}
}

func TestSettingsThreadsFloor(t *testing.T) {
	s := &Settings{threads: 0}
	if s.Threads() != 1 {
		t.Fatalf("Threads() should floor at 1, got %d", s.Threads())
	}
}

func TestRefreshSettingsOnHUP(t *testing.T) {
	cacti, mock, cleanup := newMock(t)
	defer cleanup()

	mock.ExpectQuery("SELECT value FROM settings").
		WithArgs("flowview_parallel_threads").
		WillReturnRows(mockSetting("8"))
	for _, name := range []string{"flowview_parallel_runlimit", "flowview_parallel_time_to_live", "flowview_use_maxscale"} {
		mock.ExpectQuery("SELECT value FROM settings").WithArgs(name).WillReturnRows(mockSetting(""))
	}

	s := defaultSettings()
	hup := make(chan os.Signal, 1)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})

	// the interval is far off, so only the SIGHUP can read the settings
	go func() {
		refreshSettings(ctx, s, cacti, time.Hour, hup)
		close(done)
	}()

	hup <- syscall.SIGHUP

	deadline := time.Now().Add(5 * time.Second)
	for s.Threads() != 8 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}

	cancel()
	<-done

	if s.Threads() != 8 {
		t.Fatalf("threads = %d after SIGHUP, want 8", s.Threads())
	}
}

func TestLiveShardLimit(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		db, mock, cleanup := newMock(t)
		defer cleanup()
		s := defaultSettings()
		refresh := func(threads string) {
			for name, value := range map[string]string{
				"flowview_parallel_threads": threads, "flowview_parallel_runlimit": "300",
				"flowview_parallel_time_to_live": "600", "flowview_use_maxscale": "off",
			} {
				mock.ExpectQuery("SELECT value FROM settings").WithArgs(name).WillReturnRows(mockSetting(value))
			}
			s.refresh(db)
		}
		refresh("1")
		if err := s.acquireShard(t.Context()); err != nil {
			t.Fatal(err)
		}
		waiter := func(ctx context.Context) <-chan error {
			result := make(chan error, 1)
			go func() { result <- s.acquireShard(ctx) }()
			synctest.Wait()
			if len(result) != 0 {
				t.Fatal("shard did not wait for capacity")
			}
			return result
		}
		second := waiter(t.Context())
		refresh("2")
		if err := <-second; err != nil {
			t.Fatal(err)
		}
		refresh("1")
		third := waiter(t.Context())
		s.releaseShard()
		synctest.Wait()
		if len(third) != 0 {
			t.Fatal("started another shard after lowering the limit")
		}
		ctx, cancel := context.WithCancel(t.Context())
		canceled := waiter(ctx)
		cancel()
		if err := <-canceled; err != context.Canceled {
			t.Fatalf("waiting shard returned %v", err)
		}
		s.releaseShard()
		if err := <-third; err != nil {
			t.Fatal(err)
		}
		s.releaseShard()
	})
}
