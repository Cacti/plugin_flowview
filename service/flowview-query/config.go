package main

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/go-sql-driver/mysql"
)

// DefaultListenPort is the loopback port the service binds when the config
// does not set listen_port.
const DefaultListenPort = 8699

// DBConfig holds the credentials for one database endpoint.
type DBConfig struct {
	Host     string `json:"host"`
	Port     int    `json:"port"`
	User     string `json:"user"`
	Password string `json:"password"`
	Database string `json:"database"`
	TLS      string `json:"tls"` // "", "true", "skip-verify", or a registered name

	// TimeZone is the SQL session time zone, Cacti's poller timezone, set at
	// startup so the planner's times mean the same here as in PHP.
	TimeZone string `json:"-"`
}

// Config is the service configuration, loaded from a JSON file and overridable
// by environment variables. It mirrors Cacti's config.php / flowview
// config.php.dist split: a Cacti control database (settings, processes) and a
// FlowView data database (flow partitions + the parallel_* tables), which may
// be the same server or separate.
type Config struct {
	// Listen address. Host is forced to loopback; an unset or 0 port means
	// DefaultListenPort, so the endpoint stays the same across restarts.
	ListenHost string `json:"listen_host"`
	ListenPort int    `json:"listen_port"`

	// PortFile, when set, receives the bound "host:port" so the PHP side can
	// discover the endpoint without a Query Service URL setting.
	PortFile string `json:"port_file"`

	// Cacti is the Cacti control DB (settings, processes tables).
	Cacti DBConfig `json:"cacti"`

	// FlowView is the flow data DB. When UseCactiDB is true it is ignored and
	// the Cacti connection is reused (matching $flowview_use_cacti_db).
	UseCactiDB bool     `json:"use_cacti_db"`
	FlowView   DBConfig `json:"flowview"`

	// MaxScale is the optional read/write-split endpoint used to round-robin
	// the map (read) queries across MariaDB backends. When Enabled is false
	// the FlowView connection is used for reads too.
	MaxScale struct {
		Enabled bool   `json:"enabled"`
		Host    string `json:"host"`
		Port    int    `json:"port"`
	} `json:"maxscale"`

	// SchedulerInterval controls how often the maintenance goroutine runs.
	SchedulerInterval Duration `json:"scheduler_interval"`

	// SettingsRefresh controls how often live Cacti settings are re-read.
	SettingsRefresh Duration `json:"settings_refresh"`

	// AuthToken, when set, is required on the state-changing endpoints via an
	// "Authorization: Bearer <token>" header. The PHP client sends the same
	// token (flowview_query_service_token). Loopback alone is not treated as an
	// authorization boundary.
	AuthToken string `json:"auth_token"`
}

// Duration is a JSON-friendly time.Duration ("30s", "5m").
type Duration time.Duration

func (d *Duration) UnmarshalJSON(b []byte) error {
	var s string
	if err := json.Unmarshal(b, &s); err != nil {
		return err
	}
	v, err := time.ParseDuration(s)
	if err != nil {
		return err
	}
	*d = Duration(v)
	return nil
}

func (d Duration) D() time.Duration { return time.Duration(d) }

// isLoopbackHost reports whether host resolves only to loopback, so the
// unauthenticated-by-default service cannot be bound to a routable interface.
func isLoopbackHost(host string) bool {
	switch host {
	case "", "localhost":
		return true
	}
	if ip := net.ParseIP(host); ip != nil {
		return ip.IsLoopback()
	}
	return false
}

// LoadConfig reads the JSON config file and applies environment overrides.
func LoadConfig(path string) (*Config, error) {
	c := &Config{
		ListenHost:        "127.0.0.1",
		SchedulerInterval: Duration(60 * time.Second),
		SettingsRefresh:   Duration(60 * time.Second),
	}

	if path != "" {
		raw, err := os.ReadFile(path)
		if err != nil {
			return nil, fmt.Errorf("read config: %w", err)
		}
		if err := json.Unmarshal(raw, c); err != nil {
			return nil, fmt.Errorf("parse config: %w", err)
		}
	}

	applyEnvDB("CACTI", &c.Cacti)
	applyEnvDB("FLOWVIEW", &c.FlowView)

	if v := os.Getenv("FLOWVIEW_QUERY_TOKEN"); v != "" {
		c.AuthToken = v
	}

	if v := os.Getenv("FLOWVIEW_QUERY_PORT"); v != "" {
		p, err := strconv.Atoi(v)
		if err != nil {
			return nil, fmt.Errorf("FLOWVIEW_QUERY_PORT %q is not a port number", v)
		}
		c.ListenPort = p
	}

	if c.ListenHost == "" {
		c.ListenHost = "127.0.0.1"
	}
	if c.ListenPort == 0 {
		c.ListenPort = DefaultListenPort
	}
	if c.ListenPort < 1 || c.ListenPort > 65535 {
		return nil, fmt.Errorf("listen_port %d is out of range (1-65535)", c.ListenPort)
	}
	// time.NewTicker panics on a negative interval, so it is refused here; 0 keeps the default
	if c.SchedulerInterval.D() < 0 {
		return nil, fmt.Errorf("scheduler_interval %s must not be negative", c.SchedulerInterval.D())
	}
	if c.SettingsRefresh.D() < 0 {
		return nil, fmt.Errorf("settings_refresh %s must not be negative", c.SettingsRefresh.D())
	}
	if c.SchedulerInterval.D() == 0 {
		c.SchedulerInterval = Duration(60 * time.Second)
	}
	if c.SettingsRefresh.D() == 0 {
		c.SettingsRefresh = Duration(60 * time.Second)
	}

	return c, nil
}

func applyEnvDB(prefix string, db *DBConfig) {
	if v := os.Getenv(prefix + "_DB_HOST"); v != "" {
		db.Host = v
	}
	if v := os.Getenv(prefix + "_DB_PORT"); v != "" {
		if p, err := strconv.Atoi(v); err == nil {
			db.Port = p
		}
	}
	if v := os.Getenv(prefix + "_DB_USER"); v != "" {
		db.User = v
	}
	if v := os.Getenv(prefix + "_DB_PASS"); v != "" {
		db.Password = v
	}
	if v := os.Getenv(prefix + "_DB_NAME"); v != "" {
		db.Database = v
	}
}

func (db DBConfig) dsn() string {
	port := db.Port
	if port == 0 {
		port = 3306
	}
	cfg := mysql.NewConfig()
	cfg.User = db.User
	cfg.Passwd = db.Password
	cfg.Net = "tcp"
	cfg.Addr = fmt.Sprintf("%s:%d", db.Host, port)
	cfg.DBName = db.Database
	cfg.ParseTime = false
	cfg.Params = map[string]string{"charset": "utf8mb4"}
	if db.TimeZone != "" {
		// the driver sets it on every pooled connection
		cfg.Params["time_zone"] = "'" + strings.ReplaceAll(db.TimeZone, "'", "''") + "'"
	}
	if db.TLS != "" {
		cfg.TLSConfig = db.TLS
	}
	return cfg.FormatDSN()
}

// pollerTimeZone is the time zone Cacti gives its database sessions, the
// timezone of the main poller, where this service runs, or empty when it has
// none and the server's is used, as lib/database.php does.  A Cacti without
// the column has none; any other failure, such as a missing grant on the
// poller table, is logged, as the service's times may then differ from PHP's.
func pollerTimeZone(cacti *sql.DB) string {
	var tz sql.NullString

	err := cacti.QueryRow("SELECT timezone FROM poller WHERE id = 1").Scan(&tz)

	var merr *mysql.MySQLError
	switch {
	case err == nil:
		return tz.String
	case errors.Is(err, sql.ErrNoRows), errors.As(err, &merr) && merr.Number == 1054:
		return ""
	default:
		logf("WARNING: unable to read the poller time zone, so the database sessions keep the server's, which may differ from the reports' (grant SELECT on the Cacti poller table): %v", err)
		return ""
	}
}

// zoneKnown reports whether a server knows a named time zone, which needs its
// time zone tables.  The driver refuses every connection whose session setting
// fails, where Cacti carries on.
func zoneKnown(h *sql.DB, tz string) bool {
	var t sql.NullString
	err := h.QueryRow("SELECT CONVERT_TZ('2000-01-01 00:00:00', ?, '+00:00')", tz).Scan(&t)
	return err == nil && t.Valid
}

// openInZone opens a pool whose sessions use the SQL time zone tz when its
// server knows it, and the server's own otherwise, with a warning.
func (db DBConfig) openInZone(maxOpen int, tz string) (*sql.DB, error) {
	h, err := db.open(maxOpen)
	if err != nil || tz == "" {
		return h, err
	}

	if !zoneKnown(h, tz) {
		logf("WARNING: the poller time zone %s is not known to %s, so its sessions keep the server's (load its time zone tables)", tz, db.Host)
		return h, nil
	}

	h.Close()
	db.TimeZone = tz
	return db.open(maxOpen)
}

// open opens and verifies a pooled connection.
func (db DBConfig) open(maxOpen int) (*sql.DB, error) {
	h, err := sql.Open("mysql", db.dsn())
	if err != nil {
		return nil, err
	}
	h.SetMaxOpenConns(maxOpen)
	h.SetMaxIdleConns(maxOpen)
	h.SetConnMaxLifetime(5 * time.Minute)
	return h, h.Ping()
}

// Settings holds the live Cacti settings the engine honours, read from the
// Cacti `settings` table (read_config_option equivalents).
type Settings struct {
	mu           sync.RWMutex
	threads      int
	activeShards int
	shardWait    chan struct{}
	runLimit     time.Duration
	timeToLive   time.Duration
	useMaxScale  bool
	metrics      metrics
}

func defaultSettings() *Settings {
	return &Settings{
		threads:    4,
		runLimit:   300 * time.Second,
		timeToLive: 21600 * time.Second,
	}
}

func (s *Settings) Threads() int {
	s.mu.RLock()
	defer s.mu.RUnlock()
	return max(1, s.threads)
}

// Share the live limit across requests. Lowering it lets existing shards finish.
func (s *Settings) acquireShard(ctx context.Context) error {
	var waitStart time.Time
	defer func() {
		if !waitStart.IsZero() {
			s.metrics.slotWaiting.Add(-1)
			s.metrics.slotWaits.observe(time.Since(waitStart))
		}
	}()

	for {
		s.mu.Lock()
		if err := ctx.Err(); err != nil {
			s.mu.Unlock()
			return err
		}
		if s.activeShards < max(1, s.threads) {
			s.activeShards++
			s.mu.Unlock()
			return nil
		}
		if s.shardWait == nil {
			s.shardWait = make(chan struct{})
		}
		wait := s.shardWait
		s.mu.Unlock()

		if waitStart.IsZero() {
			waitStart = time.Now()
			s.metrics.slotWaiting.Add(1)
		}

		select {
		case <-wait:
		case <-ctx.Done():
			return ctx.Err()
		}
	}
}

func (s *Settings) releaseShard() {
	s.mu.Lock()
	s.activeShards--
	s.wakeShardsLocked()
	s.mu.Unlock()
}

func (s *Settings) wakeShardsLocked() {
	if s.shardWait != nil && s.activeShards < max(1, s.threads) {
		close(s.shardWait)
		s.shardWait = nil
	}
}

// yieldShard gives the caller's worker slot to other shards until done closes,
// then takes a slot again.  When ctx ends first it returns at once, still
// counted as holding a slot, so the caller's releaseShard stays balanced.
func (s *Settings) yieldShard(ctx context.Context, done <-chan struct{}) error {
	s.releaseShard()

	select {
	case <-done:
		if err := s.acquireShard(ctx); err == nil {
			return nil
		}
	case <-ctx.Done():
	}

	s.mu.Lock()
	s.activeShards++
	s.mu.Unlock()
	return ctx.Err()
}

func (s *Settings) TimeToLive() time.Duration {
	s.mu.RLock()
	defer s.mu.RUnlock()
	return s.timeToLive
}

func (s *Settings) RunLimit() time.Duration {
	s.mu.RLock()
	defer s.mu.RUnlock()
	return s.runLimit
}

func (s *Settings) UseMaxScale() bool {
	s.mu.RLock()
	defer s.mu.RUnlock()
	return s.useMaxScale
}

// refresh re-reads the relevant options from the Cacti settings table.
func (s *Settings) refresh(cacti *sql.DB) {
	s.refreshContext(context.Background(), cacti)
}

func (s *Settings) refreshContext(ctx context.Context, cacti *sql.DB) {
	get := func(name string, def int) int {
		var v sql.NullString
		err := cacti.QueryRowContext(ctx, "SELECT value FROM settings WHERE name = ?", name).Scan(&v)
		if err != nil || !v.Valid || v.String == "" {
			return def
		}
		n, err := strconv.Atoi(v.String)
		if err != nil {
			return def
		}
		return n
	}

	threads := get("flowview_parallel_threads", 4)
	runLimit := get("flowview_parallel_runlimit", 300)
	ttl := get("flowview_parallel_time_to_live", 21600)

	var ms sql.NullString
	_ = cacti.QueryRowContext(ctx, "SELECT value FROM settings WHERE name = ?", "flowview_use_maxscale").Scan(&ms)

	if ctx.Err() != nil {
		return
	}
	s.mu.Lock()
	s.threads = threads
	s.wakeShardsLocked()
	s.runLimit = time.Duration(runLimit) * time.Second
	s.timeToLive = time.Duration(ttl) * time.Second
	s.useMaxScale = ms.Valid && ms.String == "on"
	s.mu.Unlock()
}
