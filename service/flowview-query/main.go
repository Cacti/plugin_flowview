package main

import (
	"context"
	"database/sql"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"strconv"
	"sync"
	"syscall"
	"time"

	_ "github.com/go-sql-driver/mysql"
)

var logger = log.New(os.Stderr, "flowview-query: ", log.LstdFlags|log.Lmsgprefix)

func logf(format string, args ...any) { logger.Printf(format, args...) }

func main() {
	var (
		configPath = flag.String("config", "", "path to the JSON config file")
		selftest   = flag.Bool("selftest", false, "run an in-memory self-test (no database) and exit")
		addr       = flag.String("addr", "", "override listen address host:port (port 0 selects a free port, for testing)")
	)
	flag.Parse()

	cfg, err := LoadConfig(*configPath)
	if err != nil {
		logger.Fatalf("config: %v", err)
	}

	if *addr != "" {
		host, port, perr := net.SplitHostPort(*addr)
		if perr != nil {
			logger.Fatalf("addr: %v", perr)
		}
		cfg.ListenHost = host
		if p, cerr := strconv.Atoi(port); cerr == nil {
			cfg.ListenPort = p
		}
	}

	if *selftest {
		if err := runSelftest(cfg); err != nil {
			logger.Fatalf("selftest: %v", err)
		}
		return
	}

	if err := runService(cfg); err != nil {
		logger.Fatalf("%v", err)
	}
}

// runService opens the databases, wires the engine/scheduler/server, binds a
// loopback port and serves until signalled.
func runService(cfg *Config) error {
	settings := defaultSettings()

	cacti, err := cfg.Cacti.open(8)
	if err != nil {
		return fmt.Errorf("connect cacti db: %w", err)
	}

	// the planner writes its times in the SQL time zone Cacti sets, so every pool that knows it uses it too
	tz := pollerTimeZone(cacti)
	if tz != "" {
		cacti.Close()
		if cacti, err = cfg.Cacti.openInZone(8, tz); err != nil {
			return fmt.Errorf("connect cacti db: %w", err)
		}
		logf("database sessions use the poller time zone %s where the server knows it", tz)
	}
	defer cacti.Close()

	settings.refresh(cacti)

	var flow *sql.DB
	if cfg.UseCactiDB {
		flow = cacti
	} else {
		flow, err = cfg.FlowView.openInZone(16, tz)
		if err != nil {
			return fmt.Errorf("connect flowview db: %w", err)
		}
		defer flow.Close()
	}

	var maxscale *sql.DB
	if cfg.MaxScale.Enabled {
		ms := cfg.FlowView
		if cfg.UseCactiDB {
			ms = cfg.Cacti
		}
		if cfg.MaxScale.Host != "" {
			ms.Host = cfg.MaxScale.Host
		}
		if cfg.MaxScale.Port != 0 {
			ms.Port = cfg.MaxScale.Port
		}
		maxscale, err = ms.openInZone(maxInt(settings.Threads(), 4), tz)
		if err != nil {
			return fmt.Errorf("connect maxscale: %w", err)
		}
		defer maxscale.Close()
		logf("MaxScale pool ready at %s:%d (map reads follow the live flowview_use_maxscale setting)", ms.Host, ms.Port)
	}

	eng := NewEngine(flow, maxscale, cacti, settings)
	sched := &Scheduler{eng: eng, interval: cfg.SchedulerInterval.D()}
	srv := &Server{eng: eng, sched: sched, authToken: cfg.AuthToken}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if !isLoopbackHost(cfg.ListenHost) {
		return fmt.Errorf("listen_host %q is not a loopback address: the query service is unauthenticated by default and must bind to loopback (use a reverse proxy or set auth_token for remote access)", cfg.ListenHost)
	}

	ln, err := net.Listen("tcp", net.JoinHostPort(cfg.ListenHost, strconv.Itoa(cfg.ListenPort)))
	if err != nil {
		return fmt.Errorf("listen: %w", err)
	}

	bound := ln.Addr().String()
	logf("listening on http://%s (threads=%d)", bound, settings.Threads())
	if err := writePortFile(cfg.PortFile, bound); err != nil {
		logf("warning: could not write port file: %v", err)
	}

	hup := make(chan os.Signal, 1)
	signal.Notify(hup, syscall.SIGHUP)
	defer signal.Stop(hup)

	var background sync.WaitGroup
	background.Go(func() { refreshSettings(ctx, settings, cacti, cfg.SettingsRefresh.D(), hup) })
	background.Go(func() { sched.Run(ctx) })

	err = serveHTTP(ctx, ln, srv.routes(), 5*time.Second)
	stop()
	background.Wait()
	if err == nil {
		logf("stopped")
	}
	return err
}

// serveHTTP drains active requests before runService closes the database pools.
func serveHTTP(ctx context.Context, ln net.Listener, handler http.Handler, grace time.Duration) error {
	// Let reports finish during the grace period. Cancel remaining queries on exit.
	requests, cancelRequests := context.WithCancel(context.WithoutCancel(ctx))
	defer cancelRequests()

	srv := &http.Server{
		Handler:           handler,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		IdleTimeout:       60 * time.Second,
		BaseContext:       func(net.Listener) context.Context { return requests },
	}
	done := make(chan error, 1)
	go func() { done <- srv.Serve(ln) }()
	select {
	case err := <-done:
		_ = srv.Close()
		return err
	case <-ctx.Done():
		shutdown, cancel := context.WithTimeout(context.Background(), grace)
		defer cancel()
		err := srv.Shutdown(shutdown)
		if err != nil {
			cancelRequests()
			_ = srv.Close()
		}
		if serveErr := <-done; serveErr != http.ErrServerClosed {
			return serveErr
		}
		return err
	}
}

// refreshSettings re-reads the live Cacti settings every interval, and at once
// when a SIGHUP, the usual reload signal, arrives on hup, until ctx is done.
// The config file, with the database credentials and listen address, is only
// read at start, so a change to it needs a restart.
func refreshSettings(ctx context.Context, settings *Settings, cacti *sql.DB, every time.Duration, hup <-chan os.Signal) {
	t := time.NewTicker(every)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			settings.refreshContext(ctx, cacti)
		case <-hup:
			settings.refreshContext(ctx, cacti)
			logf("reloaded the Cacti settings (threads=%d)", settings.Threads())
		}
	}
}

// runSelftest demonstrates the service without a database: it exercises the
// map-reduce/worker-pool/cache mechanics in memory and verifies the HTTP
// listener binds a free loopback port and answers /health.
func runSelftest(cfg *Config) error {
	demoMapReduce(4)

	eng := NewEngine(nil, nil, nil, defaultSettings())
	srv := &Server{eng: eng, sched: &Scheduler{eng: eng}}

	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return err
	}
	defer ln.Close()

	httpSrv := &http.Server{Handler: srv.routes()}
	go httpSrv.Serve(ln)
	defer httpSrv.Close()

	base := "http://" + ln.Addr().String()
	fmt.Printf("\nHTTP listener bound at %s\n", base)

	resp, err := http.Get(base + "/health")
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(resp.Body)
	fmt.Printf("GET /health -> %d %s", resp.StatusCode, string(body))

	fmt.Println("Self-test OK")
	return nil
}

func writePortFile(path, addr string) error {
	if path == "" {
		return nil
	}
	return os.WriteFile(path, []byte(addr+"\n"), 0o640)
}

func maxInt(a, b int) int {
	if a > b {
		return a
	}
	return b
}
