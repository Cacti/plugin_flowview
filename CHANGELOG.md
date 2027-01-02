# Changelog

--- develop ---

* issue#468: A running collector learns an application again after the retention removed it, so that its flows are no longer stored with an application that has no name
* issue#467: A collector that reloads no longer exits as if its Listener were disabled or deleted when the Listener can not be read, as after its database connection dropped while it received nothing. It checks the connection before the read, and reads again every 5 seconds until it succeeds
* issue#461: Change Filters, Scheduled Reports, Listeners and DNS cache entries only from a posted form, so that the actions of those pages are no longer taken from a link
* issue#459: The materialization runner opens the database connection again when the database server drops it, as it can while a long batch runs. Every query after a "MySQL server has gone away" failed and was taken as nothing to do, so the runner went on for hours: its heartbeat, the queue, the partition locks and the ALTER checks all failed, the Filters were reported as run without a failure, and their partitions were marked as ones that can not be cached. The runner now checks the FlowView and Cacti connections before it uses them while a worker runs, as soon as a worker ends, when a Filter ends, and before it claims the next Filter. When the database can not be reached, the worker is stopped, the Filter is queued again with the partitions it cached kept, and the runner stops until the poller starts it again. The connection is opened again on Cacti releases that do not hand back a new connection, or that return the dropped one for a dedicated FlowView database
* issue#457: Prune no longer deletes the shard cache, and the legacy import is no longer marked as completed, when the database read before them fails.
* issue#455: Saving, enabling, disabling or deleting a Listener no longer stops with "Call to undefined function posix_kill()" and disables the plugin where the web server's PHP has no posix extension. Collectors that may still run are then left registered, and the page says to restart the service flow-capture, as it can not be told to reload from there
* issue#463: When PHP lacks the POSIX extension and /proc hides other users' processes, FlowView keeps collectors registered so the service can stop them when a Listener is disabled or deleted.
* test: Cover failure to remove a retired IRR registry's serial.
* security#465: Log the packets and records that the collector skips as one line for each exporter and then a summary every 5 minutes, for at most 20 exporters by name.
* security#465: Take the Query Service Token in a password field.
* feature: Add the IRR Collection, IRR Data Quality and IRR Size by Registry cards to the FlowView Dashboard, which also publishes them as Intropage panels: the status of each Internet Routing Registry (current, imported, stale after 7 days without its data confirmed current, unreachable or failed, with why), its serial, when it was checked and imported, how long the import took and its records added, updated and removed; the records of each registry without a date of their last change, with values cut short to fit their column or with attributes the tables have no column for; and the records and space of each registry and of each kind of object. The IRR cards are shown only while Download IRR Databases is on: turning it off takes them off the Dashboard and unregisters their Intropage panels at the next poller run, which removes them from users' Intropage dashboards. Each import keeps these in the new plugin_flowview_irr_imports table, and the upgrade counts the records already loaded, once
* feature: Add cli/load_irrdb.php, which downloads the Internet Routing Registry databases and loads them into the registry tables on demand; `--force` reloads every registry even when its serial did not change, `--source` reloads only the named registries, `--mirror` reads the files from another location, `--list` shows the serial each registry was last loaded at and `--debug` shows each serial check, download and record count
* feature: Log, and print on the command line, how many records of each registry table an IRR import stored, how many of them were new or updated, and how many it removed, for each registry and file; this comes from the row counts MySQL already returns, without extra queries. The "Writing Database Records" line the import printed for each batch is gone, and its line counter is shown with `--debug` as `DEBUG: Processed NM lines`
* feature: Import the PANIX registry from rrdb.access.net, and download ARIN, CANARIE and RADB over HTTPS from their own sites as the irr.net registry list gives them (ARIN's is ahead of the RADb mirror used before), and ALTDB, BBOI, BELL, JPIRR, NETEGG, NTTCOM, REACH and TC from RADb's HTTPS mirror in place of its FTP one, which has the same files and serials; only PANIX, whose server offers no secure transport, and IDNIC are still read over FTP. NETEGG is read from nestegg.db.gz alone, as no mirror has the netegg.db.gz it also looked for, so that every NETEGG import counted as incomplete and kept its old records. LEVEL3 moves from rr.level3.net, whose FTP no longer answers, to https://rrftp.level3.net/; as that server leaves out its intermediate certificate, it is checked against the DigiCert chain in includes/certs/level3-ca.pem in place of the system CA bundle. WCGDB is retired: its file there holds no records and the irr.net list no longer has it, so its records are removed from the registry tables by the upgrade or the next IRR import. A registry's location may now end with a slash without the file names getting a double slash, which rrftp.level3.net refuses
* issue: Size the Internet Routing Registry columns for what the registries publish, measured over all of their files: a value longer than its column was cut without an error in a non-strict SQL mode, as for 1.4 million inetnum status values, 414,000 netnames and the import and export policies of 9,000 AS numbers, and keys such as route, inetnum, as-set, mntner and route-set were cut so that different objects could share a row. Free text and attributes that repeat (contacts, maintainers, notify, changed and the routing policies) are now text, or mediumtext where a registry has values over 64 KB, and the other columns are widened with room to spare; the keys stay within the key length of MyISAM, Aria and InnoDB, so a role address is still cut at 255 characters. RIPE's reg-nr, contact and prefixlen attributes and CANARIE's as-block notify get columns. The upgrade, and the start of each IRR import, add the missing columns and widen the narrow ones, which can take some minutes on the largest tables, and never narrow one
* issue: Log an attribute without a column, or a column too small for a value, once for each table and column of a registry file, with the number of values and the longest, in place of a "Table Schema Issues" line for every value
* issue: Date a registry record that has no last-modified attribute, as in BELL, AFRINIC, ALTDB, BBOI, JPIRR, REACH, PANIX and NETEGG, by the latest date of its changed lines, (the date that follows the address of each line, as an address can hold eight digits too), and show a record with neither as Not Specified on the CIDR/Routes tab, where it showed 0000-00-00 00:00:00
* feature: Answer each page of the CIDR/Routes tab from an index of the route table, which holds millions of routes: it sorted every route on each page with NATURAL_SORT_KEY() and counted every match of a filter, so a page took seconds. The routes sort by address (from stored generated columns of the address family, start and prefix length, so IPv4 and IPv6 are in numeric order), AS number or source; a search finds the routes holding an IP address or network (and those inside a network), those of an AS number, those starting with the start of an address, or those whose description or maintainer has the words (a full text index), where it looked for the text in nine columns; a page is not counted and offers Previous and Next, and is read on in the index from where the page before it ended, so a deep page takes as long as the first, where it counted off every route before it; the indexes hold every column of the sort and the key of the route, so the keys of a page are read from the index alone, and the upgrade makes again a key of an older release that holds other columns; a registry or IP version chosen is left out of the order, so the routes are read from the index that starts with it; and an Also In column lists the other sources of each route. A route's details are looked up by its key, where the page sent every column of the row
* feature: Show the details of a row of a registry tab in a panel on the right, after Syslog's message details, when the row is clicked, in place of a tooltip; its Copy button puts the record on the clipboard as JSON. The AS Sets tab no longer lists the members of each set, which made the table too wide to resize; they are still searched and are shown in the details, and long text without spaces in the Description and Remarks columns now wraps

--- 5.2 ---

* security#426: Download the IRR database files into a private directory, over HTTPS where the registry offers it, and take only a complete database file of the registry as one; the old records and the serial are kept until every record of the new files is stored. The Cacti server now needs outbound TCP port 443 and a trusted CA bundle for PHP's curl to verify the certificates of the AFRINIC, APNIC, JPNIC, KRNIC, TWNIC and RIPE downloads; without them the import fails and the old records of those registries stay in use
* issue#422: Keep the FlowView Query Service on the same port across restarts: it now listens on `listen_port` from its config file (default 8699 when unset or 0, where it used to pick a free port on each start), or on the port the `FLOWVIEW_QUERY_PORT` environment variable sets, which can go in the systemd unit
* issue#423: Check the PHP version before launching an automatic upgrade and again in the upgrade CLI
* issue#425: Match listener names in both list queries, count only attached streams and check activity on the current poller
* issue#426: Repeat an IRR request that fails once, run one IRR import at a time, and remove the download directories that stopped imports left behind
* issue#426: Send a proxy login that holds a percent sign unchanged. A proxy user or password that was stored already encoded as a workaround (for example `%25` for `%`) must be saved again with the real character
* issue#427: Treat a database query that fails as one that returned no rows where a list of rows is read, so that a failed read no longer stops the poller's materialization of rotated partitions with a fatal error or logs "foreach() argument must be of type array|object" warnings from the Scheduled Report cleanup and the NBAR hourly, daily and date backfill workers. A failed read never stops the collector of an enabled Listener, cancels the materialization of an enabled Filter, or marks a date backfill job done
* issue#428: Apply changes to the FlowView Query Service thread limit to queued shards and rescan partitions when the cached result is malformed
* issue#430: Scan a cold partition once in the FlowView Query Service when reports miss its cache together; the other requests wait without a worker slot or database connection and then use the cached result, or scan it themselves when that scan failed or the partition changed. PHP workers and other service processes are not coordinated with
* issue#431: Let active query requests finish before closing the database connections and refresh incomplete cache entries
* issue#432: Refuse a negative `scheduler_interval` or `settings_refresh` in the FlowView Query Service config with an error that names the setting, where the service used to stop with a panic; an omitted or `0s` value still means 60 seconds
* issue#434: Create the registry role table in InnoDB when the full utf8mb4 key would exceed the MyISAM limit
* issue#437: Include overlapping hourly and daily partitions, enforce report worker limits and mark timed out queries as failed
* issue#437: Preserve pending work when a filter lookup fails and record the new plugin version only after migrations succeed
* issue#437: Keep listener ports and exporter templates stable across packets and supervise only the local poller's collectors
* issue#440: Store the sampling interval of a NetFlow v5 exporter without the sampling mode that shares its header field, so that 1 in 100 is no longer stored as 16484. Flows stored before the upgrade keep the old value until they expire
* feature#433: Report in the FlowView Query Service's `/health` where reports wait: the active shards and worker limit, shards waiting for a worker slot and how long they waited, request times, cancellations, cache hits, map scans, and the connection waits of each database pool
* feature#438: Add cli/top_talkers.php and the FlowviewQuery class, which list the busiest addresses of an interface for scripts and other plugins under a Cacti user's permissions, and order equally busy addresses of a Source IP or Destination IP report by address

--- 5.1.2 ---

* issue#417: Require PHP 8.2 and show unsupported-version errors in the web UI and CLI output as well as the log
* issue#416: Declare the PHP version the plugin needs in `INFO` (it was a comment), first as an interim `php = 8.1` that issue#417 raised to the `php = 8.2` this release requires, and `setup.php` refuses to install, upgrade or enable the plugin on an older PHP, with a translated message in the Cacti log instead of a parse error, as Thold does; the includes declare the `never` return type, which PHP 8.1 added, and nothing newer (the code still parses and loads on 8.0, so an existing 8.0 site keeps running)
* feature#415: Open the matching list from the Dashboard's stat tiles: Listeners Enabled opens the Listeners, Filters and Enabled open the Filters (all or the enabled ones, through a new Status filter on the Filters page), and Scheduled Reports opens the Scheduled Reports, each with its other filters cleared so that the list shows the rows the tile counts
* issue#414: Stop the background upgrade with one clear error, rather than an error for every table, when neither config.php nor config_local.php exists (for example after replacing the plugin directory with a fresh download), and show that error on the Plugins and Flowview pages instead of launching the upgrade; create any missing base Flowview table (without reseeding the ports table) before the upgrade reads or alters it

--- 5.1.1 ---

* issue#409: Update the MySQL driver of the FlowView Query Service (github.com/go-sql-driver/mysql) from 1.8.1 to 1.11.0; building the Query Service now needs Go 1.25 or later, and the driver supports MySQL 8.0 or MariaDB 10.11 and later
* feature#407: Share the FlowView dashboard cards with Intropage: register them as Intropage panels (per user, checked against the plugin's view realm), so a user who holds the NetFlow User realm, directly or through a group, sees the Dashboard cards on Intropage dashboards and anyone else sees a notice without data; the panels are registered on install, checked again each poller run, and removed on uninstall
* feature#411: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 5.1 ---

* security: Add a version-safe CSP nonce (`plugin_flowview_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Call the FlowView Query Service only at an http or https URL without credentials, and do not follow redirects, so its token is not sent elsewhere
* security: Escape Filter, Schedule, Listener and exporter names where they are shown, so a name, or the reverse DNS name of an exporter, can not run script in another user's browser
* security: Escape request variables in HTML attributes, convert string-built SQL to prepared statements and escape the remaining shell arguments, as a defense in depth pass over the plugin (#250)
* security: Escape the flow-export command and file of the legacy flow-tools import, and the scripts the parallel query runner, the Scheduled Report runner and the collector supervisor launch (#249)
* security: Escape the Listener names, Bind Addresses, Allowed From ranges, exporter addresses and template field names on the Listeners pages
* security: Escape the whois and wget arguments, check the CIDR from the ARIN response before it reaches the shell, and pass the proxy credentials to wget in a private wgetrc rather than on the command line
* security: Keep at most 1,024 templates for each exporter domain, and 16,384 templates and 262,144 template fields in all, in the collector, dropping those of the exporter seen longest ago first, and limit the collector to 1 GB of memory
* security: Match nothing for a peer, network or prefix length in a Listener's Allowed From that is not valid, and match networks as well as addresses in a list
* security: Move the plugin's remaining inline event handlers to CSP-safe bindings so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive: confirmation Cancel buttons use the `cactiReturnTo` class, the database/filter selects are bound via change() in their ready blocks, and the main filter's sort/report selects and time-shift icons are bound in flowview_display_filter's ready block
* security: Purge the DNS Cache only from a POST with a CSRF token
* security: Read only the NetFlow v5 records a packet holds, at most 30, however many its header counts
* security: Require the Filters permission, and a POST with a CSRF token, to save, rename or delete a Filter from the report page, and show its editing buttons only to those who may use them
* security: Return from the Filter editor only to a FlowView page, written into the page script as a JSON string
* security: Run whois without a shell, with the network after "--", in the ARIN lookup and cli/bulkarin.php
* security: Show and download only FlowView's own Scheduled Report logs, write the exports as CSV with formula cells neutralized, and return a saved Filter only to a FlowView page
* security: Store flows in the partition of the collector's time when the time of their packet is outside the Data Retention Policy or more than a day ahead, so a packet can not create partitions at will
* security: Validate the Listener page's rows, the sort field of a printed report, and the Minimum Bytes and Maximum Rows of a saved Filter before they reach the SQL
* issue#110: Add NAT (postNAT source/destination IP and port) support to the core raw flow schema, filters, and DNS resolution; see flowview_upgrade_nat_columns.php to backfill existing partitions
* issue#231: Report the Summary of an empty partition without an SQL error, as its per partition sums are no longer NULL
* issue#236: Call php_sapi_name() by its correct name
* issue#239: Match a CIDR in an IP Filter with a range comparison instead of a bitwise match that was not portable across databases
* issue#240: Call to db_table_exists is incorrect in some cases
* issue#247: Look up the FlowView processes and version with prepared statements
* issue#254: Pass ftp_proxy to wget as well as http_proxy so the Internet Route Registry downloads work through a proxy
* issue#256: Name the e_mail column of the Internet Route Registry person table correctly
* issue#261: Cacti 1.2.x flowview 5.0 update of 16.09 error on call db_check_reconnect inside flow_capture
* issue#296: A Scheduled Report that returns no rows logs that it had no data without a PHP warning
* issue#296: Give the Filters the enabled column their Enable and Disable actions set, also on an install already at this version, show whether each Filter is enabled on the Filters page, offer only enabled Filters for reports, new Scheduled Reports and the default Filter, skip the Scheduled Reports of a disabled Filter, and stop materializing a disabled Filter until it is enabled again, when a materialization starts to catch it up
* issue#296: Remove a FlowView Scheduled Report that a scheduler which ended left running in the queue, as its Schedule was never queued again
* issue#296: Run the queued FlowView Scheduled Report that Cacti 1.3's reports_run() passes as --queue-id, so Scheduled Reports are sent again on Cacti 1.3, while Cacti 1.2 keeps passing it as --report-id
* issue#306: Match flows that start before and end after the report time window; flows are still read only from the partitions inside that window
* issue#308: Launch the background database upgrade only once and raise the "upgrading in the background" notice a single time, instead of relaunching the CLI and repeating the notice on every Plugins page visit while the recorded version still lags the code. A crashed upgrade past its process timeout is relaunched, and the CLI clears the notice and records the new version when it finishes. Whitelist the customer-created config.php in manifest.json so upgrade pruning never touches it, and run flowview_upgrade.php via __DIR__ so it works when invoked from outside the Cacti root
* issue#313: Name the "Save Flow Filter" translations of he-IL and vi-VN correctly, and drop the obsolete "Destingation Prefix" and "value CIDR" template strings
* issue#321: Use the Cacti core SQL, shell and escaping functions in the Databases and Filters pages and the CLI scripts
* issue#328: Date NetFlow v5 flows from their uptimes in milliseconds, across an uptime wrap, with a six digit fraction
* issue#329: The collector stops on SIGTERM while idle, logs and exits when its port can not be bound, and stores an IPv6 exporter address without brackets, port or a lost last group
* issue#330: Disable, Enable and Delete on the Listeners page act on the ticked Listeners again
* issue#331: Log the Schedule id, not the queued report id, when a Scheduled Report returns no data
* issue#332: Judge each raw partition by its own daily or hourly date when dropping old ones, so a change of scheme keeps recent tables, and list each partition of a range once, including the one it ends in, across repeated, skipped and half hour clock changes
* issue#333: Give an address no registered domain, honour "Don't Resolve DNS", match a local range by whole octets and an empty range never, treat 169.254.0.0/16 as link local, and classify lower case and compressed IPv6 addresses without warnings
* issue#334: Chart the Destination IP report by destination only, export a report without flows without a warning, and label report 26's column Destination Prefix
* issue#335: Pad a one digit type of service in binary on the left, name protocol 0 the same in decimal and hex, show sizes above 1024 TB without a warning, and cache the detail of a known port
* issue#336: Accept IPv6 source and destination addresses in a Filter, refuse a leading dash the query never honoured as an exclusion, and read "is not a valid CIDR format"
* issue#337: Give the Databases page a breadcrumb entry
* issue#347: Carry the Cacti core scheduler fixes into the FlowView Scheduled Reports
* issue#350: Searching the Schedule Logs no longer fails with an SQL error, and the natural sort of IP and route columns on the Databases page works
* issue#351: A saved Filter's Minimum Bytes keeps totals at or above it in Scheduled Reports, as on the page, and downloading a Schedule Log fetches only that log
* issue#352: An empty or missing Schedule Log, Schedule or Listener no longer raises a TypeError or warnings, the TCP listener reads from the accepted connection and splits IPFIX messages on their length, and unchecked ARIN keys no longer warn
* issue#353: Keep each partition's highest sequence and number of flows with its cached shards, read before the scan, and check a cached shard against it whenever a report reads it, so flows that arrive after a partition was cached are no longer left out of the cached totals.  Shards cached before the upgrade are built again
* issue#353: The Query Service checks cached shards the same way as the PHP shard worker: it caches, or reuses, a whole partition only while its flows all lie inside the query's range and its signature still matches, and scans what it caches on the primary
* issue#353: Treat a flow partition as cold, and cache or convert it, only once it is not the newest and its hour or day ended 15 minutes ago by the Cacti server's clock, as an exporter whose clock is ahead creates the next partition early
* issue#354: List the flow partitions, and the tables the retention drop, the uninstall and the cache sizes look at, only from FlowView's own database, so a restored copy on the same server is not mixed in
* issue#355: Read the time range of a partition that is not cold on every report, and keep a cold one in memory for an hour at most, reading it again before a report scans the whole partition, which also keeps the report's time range, so a partition first seen while it was still receiving flows no longer keeps a stale range, and a late flow never brings in flows from outside the range
* issue#356: Show a Filter as Running from the moment its materialization is launched instead of holding the web request for two seconds
* issue#356: Work out the cache keys of each Filter once per page, and read the cached partitions of every Filter on the Filters page in a single query
* issue#357: Also find FlowView's own ALTER TABLE on a partition from the process registry, so it is seen without the PROCESS privilege and from another Cacti host (a registration with this process's pid is its own only when this process holds that lock), and warn once a day when the database user does not have PROCESS
* issue#365: Stop the undefined array key warning for every record of a template that has an exporter uptime but no end uptime, and no longer date such a record from the wrong uptime
* issue#368: Read the shard cache's partition count in its own statement, so InnoDB answers the bounds from the index ends instead of scanning the partition
* issue#369: A Scheduled Report whose Filter is disabled is not queued, its skip is logged as a warning, and Send Now says it was not sent
* issue#370: Fix the open ended packet size bucket of the Summary report, the cancel of a parallel query matching other queries' shards, a parent runner that waited forever on a dead shard, negative LIMITs, the Save As of a Filter, and the Databases, Listeners and Filters page bugs
* issue#371: A new exporter no longer clears every exporter's templates, the retention drop works out its cutoff from the calendar, shard 0 releases its own lock, the service only stops its own collectors and checks the web user, and the FreeBSD service only launches enabled Listeners
* issue#372: Fix the PHP 8 TypeErrors and deprecations in Net_DNS2, the upgrade, setup and CLI scripts, and stop --forcever releasing the lock of the upgrade it overrode
* issue#376: Stop materializations of the same Filter stacking up: the poller deleted the registration of a materialization that was still running, as Cacti's cacti_process_still_running() compares a process with the script that asks, so the next launch started the same Filter again; a running parallel query of another script is no longer taken for gone either
* issue#380: Stop the collector of a Listener that is disabled or deleted, which kept running, bound to its port and storing flows until the service was restarted: the Listeners page stops it, the service stops it on reload and on its periodic check, a collector stops itself on reload when its Listener is gone or disabled, and the service now installs its signal handlers before it starts waiting, so a reload no longer kills it under systemd; the Listeners page says what was done
* issue#381: Skip a NetFlow v9 or IPFIX record whose template gives an address field a length other than that of an address, logging it once for the template, where the record was stored with an empty address, or, in a strict SQL session, failed the insert of the whole packet; the decoder no longer warns on such a field
* issue#385: Look up only an IP address at ARIN, encoded in the request path, and follow at most 3 redirects, to HTTPS only, for the ARIN lookup and the IRR database downloads
* issue#386: Match NBAR chart filters to Conversations, label the top-100 row limit, and link chart applications to matching conversations
* issue#390: Identify invalid saved IP Filters on the Dashboard, skip them quietly in shared planning, reject invalid queue requests and workers, and validate IP fields consistently in reports and before saving
* issue#390: Preserve Filter IDs when translating materializer rejection messages
* issue#394: Check the cached partitions before a materialization without reading their cached results, which every run read in full to find a scan that failed and was once cached as false; the upgrade removes those failed scans instead, and a shard worker decodes a cached result once
* issue#395: Refuse an IP Filter entry with an IPv6 zone, such as fe80::1%eth0, which Cacti 1.2.31 accepts as an address but a report can not query, as a flow record has no zone
* issue#396: Keep the cache of a Filter saved before its IP fields were validated out of what Prune removes, as its report still runs and uses it, and show what was typed again after a save refused for an invalid address, where every unsaved change was lost
* issue: A DNS server setting the resolver rejects no longer fails the NBAR report pages, and the report ignores timespan answers that arrive after a newer choice
* issue: A Filter for every Listener with one Stream selected produced invalid SQL, as the Stream condition did not start the WHERE clause
* issue: A report run without the Parallel Query always keeps its time range in the query of each partition, so a flow arriving past the range while it runs is left out
* issue: Accept an IPv6 flow template that omits optional metadata such as the sampling interval, prefixes, interfaces or next hop, as an IPv4 one already is
* issue: Bring all first-party PHP files to PHPStan level 8 with zero errors and add native parameter/return type declarations throughout (behavior-preserving)
* issue: cli/drop_raw_tables.php listed the raw partitions in the FlowView database but dropped them through Cacti's connection, so it did nothing when the flow tables are in a separate database; cli/cleanup.php now only drops the map tables of its own database
* issue: Clip a collapsed Dashboard card after its last whole row, under a "Show more" bar, where a fade washed out the last rows shown
* issue: Convert the processes table to InnoDB before removing its duplicate tasks, so the cleanup replicates to every Galera node before the unique key is added
* issue: Correct a duplicate 'src_rdomain' array key in the Source/Destination Root Domain report column map that overwrote the Destination Domain column
* issue: Correct a stray "$" in the Source AS filter that read get_request_var() through an undefined variable-variable
* issue: Correct the Send Interval of a Schedule saved when a week was 5 days with every poller run, where only an upgrade to a new version corrected it, so one upgraded before shows Every Week, not 432,000 Seconds; any interval not offered is named in its largest whole unit, such as Every 5 Days
* issue: Correct the translation domain of strings that used fowview, monitor or analytics, encode the JavaScript strings with json_encode() and refresh the translation template
* issue: Create the plugin's config.php from config.php.dist for the flowview install step in the integration-test workflow (removed immediately afterwards so the unit tests still run with no config file), so the install no longer fails with "needs configuration"
* issue: Date template flows from their absolute times, or the exporter boot time, before the uptimes, in milliseconds, across an uptime wrap, and never with a start after the end (#367, #328)
* issue: Decode numbers sent in fewer bytes than their type for any width, IPFIX variable length fields and template withdrawals, and keep templates per source id / observation domain
* issue: Do not cache the scan of a partition that failed, such as on an SQL error, as the partition's empty result; its parallel query is marked failed, so a materialization retries it and then fails naming it, and the request is run again rather than reused
* issue: Do not launch or relaunch the collector of a disabled Listener when the capture service starts or checks its collectors
* issue: Draw the Dashboard in the Cacti theme: a stylesheet for every theme Cacti publishes sets the card surfaces, text and title bars, and status pills, tiles and bars in the hues of the theme's own device status, where the cards were light with dark text on the dark themes
* issue: Drop the curl_close() calls, which have had no effect since PHP 8.0 and are deprecated in PHP 8.5
* issue: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* issue: Explain that FlowView's locks need Cacti's processes table in InnoDB in an HA setup, which Cacti converts from 1.2.32, and give the conversion for Cacti 1.2.29 to 1.2.31
* issue: Flow Collector "unable to open port" FATAL log always showed an empty error because $errno/$errstr were never populated; now sourced from socket_last_error()/socket_strerror()
* issue: Group the left aligned columns of the Templates card, and of a template's fields, before the right aligned ones, where a number ran into the text beside it
* issue: Harmonize CI workflow, issue/PR templates, and PHP-compatibility test structure with the shared Cacti plugin baseline
* issue: Have the Edit and New buttons on the FlowView tab build their link without a doubled slash, and have Edit fall back to the Filter the page was drawn for, so it opens that Filter rather than a new one
* issue: Have the FlowView Query service re-read the Cacti settings at once on SIGHUP, which ended it, and add `ExecReload` to its unit
* issue: Head the merged address column of the Source or Destination IP report as Source/Destination IP, as it was always headed Source IP
* issue: Hold a FlowView lock only once the process registry shows this process alone on the task, as register_process_start() does not check its INSERT and on Cacti 1.2.x two processes could both register and run a summary build or partition ALTER at once
* issue: IRR database refresh no longer runs the present=0 cleanup DELETE when a database file download fails (the $files_broken guard was initialized but never engaged)
* issue: IRR database refresh persisted the per-source serial after each individual file downloaded, so a later file failing left the refresh skipped on the next run (matching serial) with failed sections stuck at present=0; the serial is now advanced only after every file imports cleanly and every cleanup DELETE succeeds, batch insert failures are propagated through flowview_insert_irr_sections()/flowview_update_database(), and empty files are treated as broken
* issue: Keep a Filter a Scheduled Report sends: deleting it from the Filters page, or with flowview_delete_filter(), deleted the Schedules with it, where deleting it from the Flow Reports page was refused; it is now refused everywhere, naming the Schedules, and a Schedule can no longer be saved without a Filter; editing a Schedule whose Filter is gone shows Filter Missing in its Filter choices, where the first Filter was shown and could be saved unseen
* issue: Keep the Listener Templates tab on the tab when its Go button is pressed, where the filter form was also submitted and returned to the Listeners list; right align the Bind Address header on the Listeners list to match its data; and refresh the Databases, DNS Cache and Routes tabs once, not twice, when their Go button is pressed
* issue: Killing processes does not occur when they are in D-State
* issue: Lay out the Database Storage card in two name and value pairs a row, adding the free, used and total space of the volume the database is stored on, where a single pair a row left most of the card empty
* issue: Lay the Dashboard cards out on the 8 columns their widths are given in, where the grid had 4 and half width cards such as Database Storage, Raw Partitions and Table Sizes came out at odd widths; order the default layout so the half width cards pair up, and give the table columns room
* issue: Leaving the Dashboard with Refresh set no longer lets Cacti's page timer load the Dashboard over another page; once the Dashboard leaves the screen the timer is put back to Cacti's default
* issue: Load the Dashboard cards in a fraction of the time: the poller keeps what is slow to work out, the sizes of the FlowView tables (which information_schema opens every table to tell, seconds with a partition an hour), the FlowView events of the Cacti log and how far each Filter is materialized, and a card reads that, working it out again when its refresh is pressed or the poller has not kept it for 15 minutes; a card checks which tables exist by their names alone, and the Cacti log is searched for FlowView lines before any of their times are read
* issue: Load the pre-1.3 report compatibility shims (reports_run/reports_queue/reports_log_and_notify) only when the running Cacti is older than 1.3, decided with cacti_version_compare(CACTI_VERSION, '1.3', ...) rather than a function_exists() probe; because the plugin's functions.php is included during plugin init before core loads lib/reports.php, the function_exists() check ran while the now-native helpers were still absent, declared the shims, and core then fatally redeclared reports_log_and_notify() on 1.3.0 develop builds (falls back to function_exists() only when the Cacti version helpers are unavailable, e.g. the unit tests)
* issue: load_data_for_filter()'s $start/$end were typed bool during the PHPStan pass, coercing the Unix timestamps passed by plugin_flowview_run_schedule() to true so scheduled reports queried around epoch second 1; restored the int|false contract
* issue: Make bundled Net_DNS2 constructor nullability explicit for PHP 8.4 without changing accepted arguments
* issue: Materialize the newest partition that has rotated.  A partition is only cached as a full scan when the materialization range covers all of its flows, but the range ended only a second past the last partition's nominal window, while a flow is written to the partition of the time it was captured and can end after that window (a flow still open as the partition rotates, or an exporter whose clock is ahead).  The newest rotated partition, the one most likely to hold such a flow and still on the InnoDB engine, was therefore never a full scan and never cached, so its Filter stayed Required even right after a materialization.  The range now pads the end by a day, as it already did the start
* issue: Materialize the partitions of the hours the collector could not store flows, such as while its database's disk was full: an empty partition was never cached, which left its Filters Required forever, and a batch of only empty partitions was taken for a failure, which ended a Materialize as Failed; their empty result is now cached and kept while they stay empty, by the PHP workers and the Query Service alike
* issue: Measure CI coverage with xdebug instead of pcov so the plugin's own sources are instrumented (pcov auto-scopes to the Composer root and skipped cacti/plugins/, leaving the patch-coverage gate with nothing to measure)
* issue: Move between the Dashboard, Flow Reports and Application Usage, and follow the links of a Dashboard card, through Cacti's ajax page loader, where each was a whole page load, and use loadUrl() on Cacti 1.3, where loadPageNoHeader() is deprecated
* issue: Move fixprivate.php, import_flows.php and repair_tables.php into the plugin's cli/ directory (listed as tombstones in manifest.json so upgrades remove the old copies); they now locate the Cacti root relative to their own location
* issue: Move the library files into includes/, rename themes/ to css/, and remove obsolete plugin files on upgrade with manifest.json
* issue: Move the operator command line scripts into cli/ without the flowview_ prefix: flowview_upgrade_nat_columns.php, flowview_bulkarin.php, flowview_cleanup.php and flowview_drop_raw_tables.php are now cli/upgrade_nat_columns.php, cli/bulkarin.php, cli/cleanup.php and cli/drop_raw_tables.php, and cli/flowview_upgrade.php and cli/flowview_applications.php are cli/upgrade.php and cli/applications.php.  They now run from any directory.  The upgrade removes the old files, so update any cron entries that called them.  irr_tables.php became includes/irr_tables.php with flowview_create_irr_tables()
* issue: Opening the MaxScale connection no longer replaces the default FlowView connection, so the shard worker's other statements, and the scans it caches, no longer go through MaxScale
* issue: Pass the timeout details and severity in their Cacti message argument positions.
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* issue: Point the NetFlow graph drilldown at a saved Filter scoped to the graph's exporter.  The report page now reads the Listener and Stream from the Filter, so the icon's old ex_addr and listener overrides were ignored and it showed every exporter under the default Filter; it now links to a saved Filter matching both the graph's Listener and Stream, picks the most specific one deterministically when a Listener has more than one, and is omitted when none matches rather than pointing at a Filter for the wrong Stream.
* issue: Prevent flow-capture from fatally erroring (TypeError in spl_object_hash) when flowview_db_check_reconnect() held a null shared-database handle; normalize a non-object connection to false so db_check_reconnect() checks and reconnects the default connection instead
* issue: Queue a fresh materialization when a Filter is saved while one is already running for it.  The active run is working from the settings as they were, so leaving the save to it left the new settings uncached; the save now says the rebuild is queued rather than started, and the poller launches it once no materialization is running.  Each queued Filter is kept in its own settings row with a token the poller compare-and-deletes, so concurrent saves never overwrite one another and a Filter re-queued while the poller is draining is not dropped.
* issue: Read a column's presence from the server after altering a table, as Cacti caches it for the process, which made a backfill skip the partitions it had just given app_id and the second pass of an upgrade add a column twice
* issue: Read the enterprise number of IPFIX enterprise elements from after the field, key enterprise elements by enterprise and id, and stop treating NetFlow v9 field types above 32767 (Palo Alto, nProbe, Cisco ASA) as enterprise elements, which misaligned every later field of the template
* issue: Record the NBAR schema version only once every application column was added, so a failed upgrade step runs again
* issue: Refresh README release/source compatibility, installation guidance and source-checked behavior
* issue: Remove the exporters of a Listener when it is deleted, with their templates, sampling and interface names, and have the poller remove any left from Listeners deleted before, which no Listener pruned, so they showed as stale on the Dashboard for ever; a stale Stream can also be removed from the Inbound Streams of its Listener
* issue: Remove the Listener and Stream from the report page.  They are part of what a Filter materializes, so changing them there ran the report against data that was never materialized.  They are now set only in the Filter editor, and the report page reads them straight from the saved Filter.  The New button now follows Edit.
* issue: Remove the stray `'>` after the Save, Cancel and Continue button labels of the Filter save and delete dialogs
* issue: Replace constructs deprecated in PHP 8.5 (the no-op `curl_close()` call in `setup.php`); the replacements also run on PHP 8.2
* issue: Replace GET_LOCK() with tasks in Cacti's process registry (register_process_start) for partition alters, the NBAR workers, the NBAR page count, the live partition scan and the legacy NBAR tables, so the locks hold across Galera nodes, connection proxies and failovers
* issue: Replace the translation-template CI check that regenerated locales/po/cacti.pot and compared it with a diff-based gate (tests/bin/check-i18n-pot.php) requiring cacti.pot to be updated only when a pull request adds, removes, or modifies an i18n function call
* issue: Report every template that lacks a required field as unsupported, not only the first one
* issue: Run flow-capture like a regular service: a SIGHUP reloads the Listeners, starting new or re-enabled ones, stopping disabled or deleted ones and rebinding a changed port, without a restart; `systemctl reload` sends it (`ExecReload=/bin/kill -HUP $MAINPID`) and `systemctl stop` stops the service and its collectors cleanly; the init.d script starts the service in the background as the web user, where it exited once the collectors were launched, so nothing reloaded or relaunched them, and adds `status`; FreeBSD runs the same service, which now registers itself and reloads; `--foreground` replaces `--systemd`, which still works
* issue: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* issue: run_flow_query() used isset($sql_inner) as the statistical-vs-printed discriminator, but $sql_inner is always initialized so the check was always true and printed reports skipped the issue#110 NAT-safe SQL cleanup; corrected to a value check so printed reports now apply the NAT toggle
* issue: Save the Stream and the dates of a custom timespan when a Filter is saved from the FlowView tab, keep the Stream with Save As, and save the timespan picked in the Filter editor, which was always stored as Custom
* issue: Say why a materialization Failed: its tip names the partitions it failed on and the error of the materialization worker, instead of only that it did not finish
* issue: Selecting a Filter on the FlowView tab now shows its own Listener, Stream and NAT setting, rather than keeping the ones of the Filter shown before, so a report is not run for the wrong Listener
* issue: Shorten the graph drilldown button title from 'View NetFlow Traffic In Range' to 'NetFlow' so it reads cleanly as a label in Cacti's graph action menu
* issue: Show a Filter on the FlowView tab as it is saved.  The page only took the saved settings when the session held none for the Filter, but it looked for a session entry that Cacti never writes, so it fell back to the session or its defaults instead, and a saved Sort Field, Listener, Stream, cutoffs, timespan or chart panel did not appear.  Saving a Filter, from its editor or from the FlowView tab, now forgets the page settings and cached results the session holds for it, and the page takes the saved settings whenever the session has none for the Filter.  The dates of a preset timespan are left to be worked out on each visit, so the window moves with the preset instead of staying where it was first shown
* issue: Show a Schedule whose Filter is gone with a Filter Missing pill and an Error status, and one whose Filter is disabled as Filter Disabled, as neither is sent; the poller no longer queues a Schedule whose Filter is gone, which the runner only skipped
* issue: Show a Schedule's Status beside its Filter Name
* issue: Show each exporter of the Dashboard's Exporters card on one line, its address in brackets after its name; mark one whose Listener was deleted Orphaned, and link a stale one to its Listener, where it can be removed
* issue: Show the Summary report as a table, instead of warnings and N/A cells, when the Parallel Query is off
* issue: Start a materialization automatically when a Filter is saved with a change that affects its cached results, from either the Filter editor or the FlowView tab, and say so, instead of asking the user to start one by hand from the Filters page.
* issue: Stop a scheduled report whose saved Filter has been deleted from filling the PHP log with warnings on every run.  The schedule poller read the timespan and name of a query that was no longer there, and ran the empty result through the report, so each run logged a burst of "Undefined array key" and "array offset on bool" warnings.  The runner now logs one warning naming the schedule and the missing query and stops, and run_flow_query() returns nothing for a Filter that is gone before reading any of its columns
* issue: Stop the "show more" fade of a Dashboard card washing out the last row of a table that is not clipped, and leave more room under it
* issue: Stop the Filters page warning of an undefined array key "bytes" for a Summary Filter, which has no sort column but was saved with the default bytes sort field from Save As or the report page; a Filter now saves a sort field its report has, falling back to Bytes or the first column of the report, and the Filters page shows one saved before in the same way
* issue: TCP flag validation regex used an unescaped delimiter making it always invalid, rejecting every TCP flag filter value
* issue: The application chart reads only the five largest applications and the overall total from the database, and the report refreshes its timespan menu whether it is a Select2 or a jQuery UI menu
* issue: The DNS Cache list (flowview_databases.php) and Schedules list (flowview_schedules.php) passed include_form=true to html_header_sort_checkbox() while their own chk form was already open, emitting nested forms that could misdirect checkbox submissions and bulk deletes; reverted to false
* issue: The Query Service sets the main poller's timezone on its database sessions, as Cacti does, so the time range the PHP planner writes means the same in both
* issue: The upgrade dropped the scheduled report log (reports_log) every time it ran, as it checked for its sent_by column with the table and column names swapped
* issue: Translate the chart label of an application without a name and the byte count in the NBAR data tooltips
* issue: Update the copyrights to 2026
* issue: With Max Concurrent Threads set to 1, apply the Filter and the date range to every partition.  Reports with one map query read every flow of each partition the time span touched, ignoring the Filter, and reports with two map queries failed with an SQL error whenever the Filter set a field
* issue: Write the graph type into the Filter page script as an escaped JavaScript string
* feature#130: Suggest AS numbers and names as you type in the Source AS and Dest AS fields of a Filter
* feature#213: Exclude an address, range, port, interface, AS, TOS or TCP flag from a Filter with a leading dash, and exclude the selected Protocols with Exclude Protocols
* feature#338: Key NetFlow v9 and IPFIX templates by exporter, source id or observation domain, and template id, in the collector and in the stored templates, and record options templates too
* feature#339: Learn the sampling rate and interface names exporters send in their options records
* feature#341: Show interface names, and utilisation for a Filter of one Stream, from the interface data Cacti already polls, or else from the exporter's options records
* feature#342: Optionally fill in missing AS numbers when flows are collected, and show AS names and countries in reports, from IP2Location LITE or CIDR CSV files loaded with cli/geo_import.php, where overlapping networks are flattened so the most specific wins
* feature#344: A Dashboard tab, first and the default, of cards built on the shared Card API: Listeners and their collectors, exporters with their record, packet and byte rates, decode errors and unknown templates, flows stored per hour, raw partitions, table sizes, the free space of the database's disk, Filters and their materialization, templates with their fields, and the sampling and interface names exporters report
* feature#377: Queue materializations in plugin_flowview_materialize_queue, one entry per Filter that asking again never duplicates, worked through one Filter at a time by a single runner with a heartbeat lease; a changed Filter stops its run and is queued again under its new settings, partitions that rotate while it runs follow it, a disabled Filter is cancelled, a deleted one is dropped, and the Filter of a runner that died is queued again, up to three tries; the Filters page shows Queued, Running, Restarting, Cancelling and Failed
* feature#378: Add a Cancel Materialization action to the Filters page that takes a Filter off the queue or stops its run, keeping what it already cached
* feature#379: Share one scan of a cold partition between parallel query requests that cache it for the same map query, instead of each scanning it
* feature: Add --status to cli/materialize_queries.php to list the parallel queries that are running and the Filter each one is for, with its progress
* feature: Add a 'Materialize' action to the Filters page that, after confirmation, starts cli/materialize_queries.php in the background for the selected Filters (--query-id now accepts a comma separated list), and tells you when a materialization is already running
* feature: Add a Materialization column, to the right of the Filter Name and its ID on the Filters page, with a tip explaining what materialization is, showing the automatic materialization status as a pill in the form of the device status: Required (down) when rotated partitions are not materialized yet, Running (recovering) while a materialization is in progress, and Up to date (up) once every cold partition is materialized with NAT on and off.  The ID column now follows the Filter Name
* feature: Add a stylesheet for the Deepness theme and leave the chart styling to the Cacti theme
* feature: Add an Application statistical report and an Applications filter to FlowView Filters, and mark application-bearing templates as Supported (Application) in the template viewer
* feature: Add an optional FlowView Query Service (a long-running Go service under service/flowview-query) as a selectable Parallel Query Backend under FlowView Settings (default Legacy PHP Runner); when enabled, the parallel query parent runner (flowview_runner.php) delegates the whole query to the service over localhost instead of forking a PHP worker per shard, running the same cache-aware map-reduce (sharing parallel_database_query_shard_cache) and writing results back, with automatic fallback to the legacy runner when the service is unreachable
* feature: Add Cisco Apps (NBAR) reports with IPv4/IPv6 application totals, conversations, paged connections, per-account capture/network options, recent-record status, first/last observation dates and a router setup guide
* feature: Add cli/flowview_applications.php to import application catalogs produced from your own devices, set stream profiles, add app_id to older partitions, backfill the applications of the first NBAR reports onto the raw flows and rebuild the NBAR summaries
* feature: Add cli/materialize_queries.php, which runs every saved FlowView query through the parallel query for the entire range of flow partitions, once with NAT on and once with NAT off (--query-id, --nat, --dry-run and --force are optional), so the partition results are already cached when a report is opened; it registers with register_process_start() for 8 hours so only one run is active at a time, reuses cached partitions that still match their partition's data bounds, rebuilds the ones that have since gained flows or been dropped, and runs each query and NAT mode in its own process so one that reaches the Maximum Run Time does not end the rest
* feature: Add the Afrikaans and 14 other African, Bosnian, Croatian, Latvian, Serbian and Ukrainian translations, matching the languages of Cacti
* feature: An Events card on the Dashboard, which can be removed and added back like any card, replaces the notice of the gaps in the flows above the cards: it lists each gap in the flows with when the poller found it, now kept as each gap is logged, and, for those who may read the Cacti log, the FlowView errors and warnings it logged in the last day, read in the timezone Cacti logs in, each message once with how often and when it was first and last seen; when only part of the day could be read from the end of a large log, the card says so
* feature: Decode the application of Cisco NBAR2 (RFC 6759), Fortinet, Juniper SRX AppID, Palo Alto App-ID, SonicWall, ntop nProbe and Citrix NetScaler/SD-WAN exports, with a per-stream Application Profile that is detected automatically or set on the Listener's Inbound Streams
* feature: Drop the legacy NBAR tables that flowview_applications.php --backfill-from-nbar copied completely (unless --keep-legacy), and add --drop-legacy to remove every legacy NBAR table at once whatever its migration status, keeping the NBAR summaries
* feature: Have cli/materialize_queries.php get the partitions ready before it starts the Parallel Query.  It waits for an ALTER TABLE that is already running on a partition it needs, such as from the schema upgrade, since a query waits for it and then ends at the Maximum Run Time, and then does the alters that are still due itself, one partition at a time with progress shown.  The partition still receiving flows is left alone.  It also notes the partitions that have no NAT columns, as they have no NAT data.  What a partition needs altered is now decided in one place, flowview_get_partition_alter(), which the schema upgrade also uses, so the ALTER it issues is unchanged
* feature: Keep the application dictionary bounded: learned applications record the day they were last seen, the NBAR maintenance removes the learned ones neither retention can still use, and at most 100,000 are learned
* feature: Log each gap in the flows, a time without flows between flows, once in the Cacti log, and show the gaps on the Dashboard, above the cards and on the Raw Partitions card, so it is known that the reports of that time are incomplete
* feature: Maintain reusable per-capture NBAR hourly/daily summaries through the existing Cacti poller, with raw partial-boundary fallback and a separate retention setting capped at 30 days
* feature: Materialize the partitions that have gone cold automatically.  Each poller cycle flowview_process.php records the newest partition, which is the one still receiving flows, and starts cli/materialize_queries.php in the background for the partitions that have rotated since the previous cycle, for every Filter with NAT on and off.  Partitions that are already materialized and accurate are skipped.  When a materialization is already running, or the Parallel Query is not enabled, the record is left alone so a later cycle catches up.  The first cycle only records the newest partition, so older partitions are still materialized with cli/materialize_queries.php.  The script gained a --partitions option for this
* feature: Put app_id right after protocol in the raw partitions, with the flow metadata ahead of the counters, in fresh and upgraded partitions alike
* feature: Recommend a forced re-materialization when a Filter is saved, from either the Filter form or the report page, with a change that alters what it materializes (report type, device, exporter, template, or any address, port, interface, AS, protocol, TCP flag or TOS restriction, plus the sort field of printed reports); display settings, the time range, cutoffs and NAT mode do not count
* feature: Rename the Cisco Apps (NBAR) tab to Application Usage, and offer it only once an application is tracked
* feature: Say which partitions a Filter is not materialized for, with NAT and without, in the tip of its Required and Running pill
* feature: Show the number of partitions each Filter has stored in the Parallel Query cache, with NAT and without, as the NAT Shards and Non-NAT Shards columns next to the ID on the Filters page, along with a Partitions column holding the total number of flow partitions so the progress of a materialization can be followed; the cache keys are worked out from the Filter without running it (run_flow_query() gained a plan-only mode, and the map query hashing is shared with the parallel query request)
* feature: Show the number of queries of each Filter that are running now in a second pill, in the style of a disabled device and reading Running: N, beside the status pill on the Filters page, with how many are with NAT and without in its tip.  The process table only has the id of a running request, so a running query is matched to a Filter by the cache key its map query is stored under, which is worked out from the Filter, and there is no pill when none are running
* feature: Show the status of each Schedule as a pill, Active, Disabled, or Stale when it is enabled but was not sent within 15 minutes of when it was due, in place of the Enabled column
* feature: Store the application of every NetFlow v9 and IPFIX flow in the new app_id column of the raw partitions, decoded by the collector's one template engine (including Options Templates), and name it in the new plugin_flowview_applications dictionary; the NBAR summaries are materialized from the raw partitions instead of a second copy of the flows
* feature: Tell where the time of a Dashboard card went in a Server-Timing header, shown under Timing in the browser's network tools
* feature: Upgrade installations of the first NBAR reports (#295/#297) by moving their names into the application dictionary, converting their summaries, backfilling the hours not yet summarised and expiring their legacy plugin_flowview_nbar_data tables

--- 5.0 ---

* issue#233: Colum Size Issues and Update Copyrights
* issue: Fix FreeBSD netstat detection
* issue: Running irr_tables.php from the UI cause plguin to disable
* feature: Add bind address option
* feature: Make downloading from the Internet Route Registry optional

--- 4.9 ---

* issue#216: Reports dont trigger when flowview is in a separate database
* issue#217: Update flow-capture script for Debian/Ubuntu
* issue#218: Changes in one or more IRR Database Causing Errors in FlowView
* issue#219: Record the stream of an exporter that sends a flow version other than 5, 9 or 10 without warnings
* issue#220: Cant dowload the external DB
* issue#221: Stop the undefined array key "device_id" and "includeif" warnings when viewing the graphs of a device with FlowView
* issue#223: Version requested for ORDER BY NATURAL_SORT_KEY(key)
* issue#229: Access to the wrong database for report_log and reports_queued
* issue: Remove Send Now from the Filters page, where it ran a Scheduled Report with too few options
* issue: Unable to install when there is no config.php or config_local.php
* issue: When vendor does not follow the IPFIX specification, use the vendors length value
* feature: Support for Cacti 1.3

--- 4.8 ---

* issue#66: Cacti flowview collector errors
* issue#71: Flowview no data were displayed
* issue#73: Timespan never saved when editing a filter
* issue#75: Cacti PHP Errors when select report filter Source AS
* issue#80: Error messages when generating a report with the flowview plugin
* issue#83: Cacti 1.2.23 and Flowview dev 3.3
* issue#84: Support more than one router per FlowView listener
* issue#85: Report Filter Listener Print All Rows Not Working
* issue#88: Create new Custom Flow Viewer Report
* issue#95: Multiple Deprecation errors associated with PHP8.x
* issue#100: Change the name of config.php to something like config.php.template
* issue#106: Properly detect the Cacti base on Ubuntu and Debian
* issue#118: Protocol filter not working
* issue#121: When you return to the FlowView tab, your navigation will be broken till the first click
* issue#132: The CIDR syntax filtering does not return correct results
* issue#139: Remove the source port from the ex_addr as it breaks multiple things
* issue#141: Using specific DNS servers results in unpack errors.
* issue: Flowview DNS Setting removed by accident
* issue: When changing the partition type, it does not take from the GUI right away
* issue: Sort field was being lost between selections
* issue: Dont fail to find flowview_connect() if the plugin is disabled
* issue: Make Domains only Domains/Hostnames only to remove confusion
* issue: Rework the SystemD startup process to use Cacti registration and unregistration functions
* issue: Allowed incoming address range was not working
* feature: Make it optional to query Arin to track Big Tech
* feature: Allow FlowView to remember your last filter when re-entering the FlowView page
* feature: Allow selection of the listener on the FlowView filter
* feature: Redesign flow_collectors.php for formalize support for IPFIX in FlowView
* feature: Store peers that connect to listeners for review and tagging
* feature: Inform the user of how many listener streams are present and their status
* feature: Track detected template definitions in the database and provide a way to view them
* feature: Add color to Bar Charts
* feature: Disable Charts when viewing printed reports
* feature: Show visual indicator that the filter has been saved
* feature: Add SIGHUP signal handling to flow-capture and flow_collector.php
* feature: Add support for Net/DNS2 to improve alternate DNS resolution support
* feature: Allow DNS Cache to be purged with a single button press.
* feature: Append local domain to locally resolved addresses from the system DNS
* feature: Show supported or not supported status when viewing Flow Templates
* feature: Import all Internet Route Registry databases when they change
* feature: Support Notification Lists for Email
* feature: Support a Report Generation Timeout
* feature: Support running Email Reports in Parallel
* feature#9: Support Pie Charts Instead of Bar
* feature#97: Add FreeBSD service control
* feature#111: Add a Template Export Button to make sharing Template information with the Cacti Group Easy
* feature#112: Provide a means to view the DNS Cache and Prune/Edit Entries
* feature#113: Provide buttons 'New', 'Rename', 'Delete' from the FlowView Tab
* feature#114: Provide an External Address dropdown in the Filter Definition
* feature#116: Have flow-capture automatically restart collectors that have crashed
* feature#117: Allow guest account access
* feature#120: Save Charting Options when you Save a Filter
* feature#122: Charts should have a Graph Title that Matches the Report Type
* feature#123: Support Setting the Default Chart Height
* feature#124: Support Treemap Charts instead of Bar
* feature#125: Perform Schema Upgrades in the Background
* feature#126: Cache ARIN Responses for reference
* feature#127: Show stream FlowView versions being ingested
* feature#128: Flowview attempts to import all streams even those that are reporting other information that is not supported by flowview
* feature#143: Support tcp listener
* feature#144: Allow mapping of a local subnet to a named private domain for home users
* feature#145: Add the V9/IPFIX Template IDs to the flowview raw tables
* feature#146: Use prepared statements for Flowview Filters to protect against SQL injections
* feature#149: Expose the ex_addr as a filter option and resolve it through DNS
* feature#150: Introduce Parallel Query - Map Reduce to FlowView
* feature#154: Support Parallel Queries through a MariaDB or MySQL proxy such as MaxScale
* feature#155: Allow Choosing your Raw Storage Engine Format
* feature#156: Create Persistent Shard Result Cache
* feature#160: Use whois providers such as radb.net to find origin AS when Arin does not provide it
* feature#163: Restructure the DNS Cache page to include: ASNs, People, Routes, etc. per the Internet Routing Registry format RSP
* feature#164: Only update the Routes databases if they have changed as recommened at radb.net
* feature#179: Provide Link in Cactis Graph View to Flowview
* feature#180: Allow Report Raw Data to be Downloaded
* feature#181: Allow Raw Report Data to be Exported from FlowView Page
* feature#191: Make it possible to disable a Listener Service
* feature#192: Allow an Administrator to observe the backlog on their Flowview Ports to know of overload

--- 3.3 ---

* issue#61: IPFIX Errors in Cacti Log
* issue#62: Problem with ` symbol in SQL queries
* issue: Upgrade was running repeatedly due upgrade using legacy variable
* feature: Update FlowView to use Bulletin Board Charts
* feature: Minimum Cacti requirement 1.2.17 for Bulletin Board

--- 3.2 ---

* issue: Flowview raw table has invalid unique key that blocks the insert of
  data

--- 3.1 ---

* issue#58: Flowview cannot enable in Cacti
* issue#59: Flowview Data wont display in CACTI
* issue: Results Cache not working
* feature: Support Cacti Format Files in FlowView

--- 3.0 ---

* issue#31: In systemctl status : CMDPHP: ERROR: A DB Exec Failed!, Error: Unknown column 'INF' in 'field list'
* issue#32: Netflow v9 - Netflow source not providing either prefix or nexthop information
* issue#33: cannot view flows
* issue#34: recurring updates for plugin_flowview_ports
* issue#35: Error when flowview raw tables do not exist
* issue#36: function flowview_get_owner_from_arin should be split for ipv4/ipv6
* issue#39: Using v9 Netflow source, flowview reports errors
* issue#40: Creating Flowview filters fails
* issue#41: Enhancement - Unnecessary Dialog Box: "Opeartion Successful - Select a filter to display data."
* issue#42: Firewall opened, Listener reports Down, tcpdump showing data, Systemd service running
* issue#43: NaN and Division by Zero errors
* issue#44: Error after install 'flowview': sizeof()
* issue#45: FlowView tab missing
* issue#46: Schedules dont work
* issue#47: flowData not showing data
* issue#48: Missing Code in ip_filter function
* issue#49: Flowview IPFIX throwing errors
* issue#50: Flowview errors cause it to become automatically disabled
* issue#51: FlowView Throws Errors When No Filters Exist
* issue#52: init.d script kills poller
* issue#53: Division by zero errors viewing tables
* issue#55: Netflow V9 Errors on CACTI
* issue#56: Sort Fields for Filters Not Saved Correctly
* issue: Partition tables were not being pruned.
* issue: Make the flow_collector.php resilient to loss of the database server.
* feature: New database design.  Support for v5, v9, IPFIX flows transparently
* feature: Remove Open Flash Charts and use C3 Charts instead
* feature: Reworked user interface
* feature: Units files for systemd systems for flow-capture service
* feature: Remove use of Flow Tools
* feature: Support IPv4 and IPv6
* feature: Support daily and hourly partitioning
* feature: Run Schedules in Background
* feature: Allow Saving of some Filter Information from Flowview

--- 2.1 ---

* issue: Prepare for sunrise theme in 1.1.17
* issue: Clean up the filter logic to preserve values
* issue: Make the graph size auto-detect screen size
* issue: Make reports sort properly

--- 2.0 ---

* feature: Support for Cacti 1.0
* feature: Support for Ugroup Plugin
* feature: Use either the OS' DNS or Alternate
* feature: Add strip domain capabilities
* issue#5: division by zero in flowview_devices.php
* issue#7: init script not functional
* issue#11: Increase memory limit for flowview_process.php
* issue: Not supporting Protocols correctly and Prefix/Suffix
* issue: Some W3C Validation Changes
* issue: Table plugin_flowview_devices wrong engine
* issue: Correcting issues with the flow-capture script
* issue: Update text domains for i18n

--- 1.1 ---

* issue: FlowView Settings were hidden for some reason
* issue: flow-capture script incomplete

--- 1.0 ---

* compat: Making compatible with 0.8.7g
* feature: Allow sending emails on demand
* feature: Add SaveAs, Delete, Update to UI
* feature: Add a Veiwer Only Permission Level
* feature: Add a Title for Scheduled Reports
* feature; Re-tool many reports into pure HTML
* feature: Add Graphs for Flows, Bytes, and Packets
* feature: Support sortable tables
* feature: Support excluding outliers from report
* issue: Rename 'View' tab to 'Filter'
* issue: Rename 'Devices' to 'Listeners'

--- 0.6 ---

* compat: Now only PA 2.0 compatible
* issue: Fix for IE and saving Queries
* issue: Fix for Error when no devices

--- 0.5 ---

* feature: Add flow-tools replacement startup script to allow launching of multiple processes based upon devices added
* feature: Add Saved Queries
* feature: Change Sort field to be drop downs with column names
* feature: Add ability to schedule and email out Netflow Scans
* issue: Fix issue with start and stop times close to midnight not loading the proper days data

--- 0.4 ---

* issue: Minor fix for when using flow path "/"
* issue: Fix Cacti 0.8.7 Compatibility

--- 0.3 ---

* feature: Add time support for relative times (NOW, -1 HOUR, -2 DAYS, -10 MINTUES) Must leave Date blank for these to work properly
* feature: Add device name to path if present

--- 0.2 ---

* feature: Add DNS Support

--- 0.1 ---

* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
