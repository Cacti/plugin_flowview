# flowview

This plugin allows you to view NetFlow data from inside of Cacti and 
to generate Email based reports of the data.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_flowview/blob/develop/INFO) | 5.2 | 1.2.29 |
| [Published v5.2](https://github.com/Cacti/plugin_flowview/releases/tag/v5.2) | 5.2 | 1.2.29 |
| [Published v5.1.2](https://github.com/Cacti/plugin_flowview/releases/tag/v5.1.2) | 5.1.2 | 1.2.29 |
| [Published v5.1.1](https://github.com/Cacti/plugin_flowview/releases/tag/v5.1.1) | 5.1.1 | 1.2.29 |
| [Published v5.1](https://github.com/Cacti/plugin_flowview/releases/tag/v5.1) | 5.1 | 1.2.29 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/flowview`**, using the directory
name `flowview` rather than `plugin_flowview`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_flowview/blob/develop/CHANGELOG.md) for the version history.

# Features

* Ability to view Flow Data in Table Form or three Chart Forms.
* Parallel Query Execution to increase the speed of report generation.
* Support for Shard Query and Horizontal Scaling through use of technologies 
  such as MariaDB MaxScale.
* Tracking of IP addresses that do not resolve through DNS by using ARIN's
  whois service.
* Customizable Scheduled Reports.
* Starting with the 4.x version, the ARIA database format will be the default
  for historical raw tables. The live raw table uses InnoDB to support
  multiple concurrent inserts, but once that table ages out, it will be
  converted to the ARIA engine by default.
* Starting with the 4.x version, the DNS cache will be manageable.  Therefore,
  if you have intermittent DNS resolution issues, you will be able to view 
  and manage those entries in the cache.
* Starting with the 4.x version, you will be able to define a custom unregistered
  domain for local network IP addresses.  This is intended for home users who
  are just trying to see what type of activity is going on on their home
  network.
* Two partitioning methods for raw tables including Hourly and Daily partitioning.
  For larger commercial type deployments, using Hourly partitioning is going
  to be recommended.
* Starting with the 4.x version, sharding results will be cache to increase
  subsequent queries by various users under various conditions.


# Watch our video on YouTube!

[![Video ](http://img.youtube.com/vi/Kic-nY-RThA/0.jpg)](https://youtu.be/Kic-nY-RThA "Flowview Video")



# Installation

To install the plugin, simply copy the plugin_flowview directory to Cacti's plugins
directory and rename it to simply 'flowview'.

Copy config.php.dist to config.php and set the correct db connection.  The
Flowview plugin supports using the Cacti database or a third party database
as the Flowview database can becomee very large over time and may have
differing scalability requirements.

Once this is complete, go to Cacti's Plugin Management section, and Install 
and Enable the plugin.

There are a number of settings that are important that you can find under
Console > Configuration > Settings > Flowview.

The minimum version of Cacti required for this plugin is Cacti 1.2.29.

If you are wanting to take advantage of the Shard Query implementation of 
Flowview, you must setup your Database so that it replicates itself to
from one to many slave servers.  Then,  you must setup MaxScale.  Note that
MaxScale is under a BSL license.  Therefore, if you wish to scale beyond
two servers, in a commercial setting, you will need to reach out to MariaDB.com
to obtain a license.

You can find real good tutorials at the following links.  Some of the information
may be out-dated in these links.  For example, the backup is super fast when
using the --parallel=X option, but the location of the file with the GTID of
the master has changed, and the format has changed slightly in the 11.x version
of MariaDB.  Additionally, you have to add additional grants for both MaxScale
and MaxScale Monitoring that the tutorials do not fully call out.

If found that the best way to setup a replica was to use mariabackup using the
options that they called out in the documentation.  It really simplifies the
setup.

* MariaDB Replication Setup:
https://mariadb.com/kb/en/setting-up-a-replica-with-mariabackup/
* MariaDB Backup and Restore for Replication Setup:
https://mariadb.com/kb/en/full-backup-and-restore-with-mariabackup/
* MaxScale Setup:
https://mariadb.com/kb/en/maxscale-24-02tutorials/
* MariaDB SSL Setup: (No longer required as of MariaDB 11.3)
https://mariadb.com/resources/blog/mariadb-maxscale-2-1-and-ssl-certificates/

## Required:

Before you start, with this version of Flowview, you have to ensure that you are
running PHP 8.2 or above (CI tests PHP 8.2 through 8.6) and MariaDB 10.5 or above.  Cacti has been shown to support MariaDB upto 11.4.x.
MySQL 8.0+ is required. Unfortunately, MySQL does not support Aria Tables and will
therefore have lower performance than MariaDB for scanning data.

Give the FlowView database user the `PROCESS` privilege
(`GRANT PROCESS ON *.* TO 'cacti'@'localhost';`, with your user and host).
Without it the database shows the user only its own sessions, so an
`ALTER TABLE` on a flow partition started outside of FlowView, for instance
by hand or by a migration tool, can not be seen, and the materializer and the
engine conversion do not wait for it.  FlowView's own alters are still seen,
from the Cacti process registry.  FlowView logs a warning once a day while the
privilege is missing.

## Galera Cluster Replication (Aria Tables)

Flowview's raw flow tables use the Aria storage engine. If you replicate your
database with MariaDB Galera Cluster (rather than standard replication/MaxScale
above), be aware that Galera does **not** replicate non-InnoDB storage engines
by default, so Aria tables will silently fail to replicate to other cluster nodes.

MariaDB Galera Cluster (10.6.0+) offers `wsrep_mode=REPLICATE_ARIA`, which enables
replication of DML updates to Aria tables. However, **MariaDB's own documentation
still marks this option as experimental and states it should not be relied upon in
production systems.** There is currently no MariaDB version that officially/fully
supports production Aria table replication under Galera. The
[MariaDB `wsrep_mode` reference](https://mariadb.com/docs/galera-cluster/reference/galera-cluster-system-variables#wsrep_mode)
still labels `REPLICATE_ARIA` experimental. See
[Cacti/plugin_flowview#253](https://github.com/Cacti/plugin_flowview/issues/253)
for background and current tracking status.

Then, Install flowview just like any other plugin, just copy it into the plugin
directory, and Use Console > Plugin Management to Install and Enable.

This version of the flowview plugin no longer requires flowtools or
OpenFlashCharts.  In fact the entire import and reporting process is handled
through php and uses JavaScript based charting already available in Cacti.

Note that additionally, you must install the Linux utility `ss` if it is
not already installed.  `ss` will help Cacti determine if the `flow-capture`
service in question is actually running.

After installing, you should set your partitioning and retention settings from
Console > Configuration > Settings > Flowview.  There is a flowview section there
that you can customize.

Next you have to setup your Cacti server as a Flowview sink from your various
sources.  Then, from Flowview > Listeners, you must add the various listeners
for all your flow-capture sources.  It's critical that you specify the correct
port, and if there is to be any filtering, having a value other than 0 for the
allowed devices.

You must then setup the init.d or systemd service to receive captured data and
transfer into the Cacti database.  Check the README.md in the service folder to
describe this process.  Any time you add a new listener, you must restart this
service.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Upgrading

After upgrading the plugin (when new plugin files have been copied into place),
restart the flow-capture service so it runs the updated capture/transfer code:

```
sudo systemctl restart flow-capture
```

(or the equivalent `service`/`init.d` command on non-systemd systems).  The
plugin's own database tables are upgraded automatically in the background on the
next Console page load.

## System Tuning

You may be required to increase some system defaults such a max connections
and UDP buffering to achieve high performance.  See your operating systems
documentation on the use of the sysctl to increase somaxconn and your 
max udp buffer space.  You can store your changes in /etc/sysctl.d/cacti.conf. 

## Automatic Flow Version Detection:

The new Cacti based flow-capture script will auto-detect either V5, V9 or IPFIX
flows automatically.  So, can dynamically switch these streams versions without
issue and you can have multiple streams coming into the same port at the same
time.  However, we recommend you have you watch the CPU utilization of the 
flow collector processes, and if they start consuming near 100% utilization,
you should add more listeners to spread the load.

## Templates, Observation Domains and Options Data

NetFlow v9 and IPFIX template ids are only unique within an exporter's source
id (v9) or observation domain (IPFIX), so several line cards or VRFs behind one
address may each use template 256 for a different layout.  FlowView keeps every
template by exporter, domain and template id, and the Templates tab of a
Listener and the Dashboard's Templates card show the domain of each.

Options templates are recorded as well.  From their records FlowView learns:

* the names of applications, for application reports,
* the sampling rate, as one in N packets (IEs 34 and 35, the v9 sampler IEs 48
  to 50, or the IPFIX IEs 302 and 304 to 306), kept in
  `plugin_flowview_exporter_sampling`, and
* the names and descriptions of interfaces (IEs 82 and 83, for an ingress or
  egress interface or a v9 interface scope), kept in
  `plugin_flowview_exporter_interfaces` and used when Cacti does not poll the
  exporter.

Exporters resend this data every few minutes; a row is only written when it
changes, or once an hour to show it is still sent, and a row not resent for a
week is removed.  The tables of templates
recorded before this change are replaced on upgrade, and exporters send their
templates again within minutes.

## Excluding Entries from a Filter

Every comma delimited field of a Filter (addresses and ranges, ports,
interfaces, AS numbers, TOS and TCP flags) takes a leading dash to exclude an
entry.  `192.168.1.0/24,-192.168.1.10` matches the network but not one host,
`-53` matches every port but 53, and `-203.0.113.0/24` leaves out a CDN.  The
entries to match are combined with OR, and the excluded ones are removed from
what is left.  Protocols are chosen from a list, so check Exclude Protocols to
match every protocol except the selected ones.

## Automatic Domain Resolution:

The flow-capture script will receive the flow data, and attempt to resolve the
domain names of the flows.  In the case that an IP Address does not properly
resolve to a domain, Cacti automatically queries ARIN's whois service to find
the owner and assigned as 'assumed' domain for those flows.  If your Cacti
server can not reach ARIN, then those IP's will simply not be resolved.

## Upgrading from Prior Versions

Since the current release does not leverage flow-capture, you will need to
migrate your existing flow data into the Cacti database.  Before you perform
this migration, ensure that your Cacti system, has enough space to handle all
the flow data.  You should check the size of your existing flows, and then
verify that you have enough space to handle the data inside of a MySQL database.

Once you have done this, simply run the 'cli/import_flows.php' script and all your
legacy flow data will be imported.  Remember, it's important that you define
your partitioning scheme ahead of time, especially if you have large quantities
of flow data streaming into the Cacti server.

## Pre-Building Query Results

The Parallel Query caches the result of each fully covered partition, so
reports over older data open quickly once a partition has been scanned.  To
build that cache ahead of time, run the following from the plugin's
directory with the Parallel Query enabled (Max Concurrent Threads of 2 or
more under the FlowView Settings):

```
php cli/materialize_queries.php
```

The script runs every saved query over every cold flow partition, once with
NAT on and once with NAT off.  A partition still receiving flows is never
cached, as a result cached for it would be wrong as soon as more flows arrive.

The collector files each flow in the partition of the exporter's clock, not
the Cacti server's, so a newer partition does not on its own mean an older one
is finished.  An exporter whose clock is ahead creates the next partition
early, while others still write the current one, and one whose clock is
behind keeps writing the previous partition for a while.  A partition is
therefore cold only once it is not the newest and its hour, or day, ended at
least 15 minutes ago by the Cacti server's clock.  Until then it is treated
like the newest one.

Each cached partition also keeps the partition's highest `sequence` and its
number of flows, both read before the partition is scanned.  The partitions
are only ever added to, so a flow that still arrives later, even one inside
the cached time range, raises them.  The count also catches a flow that
InnoDB committed after one with a higher `sequence`, which two collectors
writing at once can do.  Whenever a report reads a cached partition, it
compares them and the time range with the partition's own, and scans the
partition again when they differ.  The time range and highest `sequence` are
read on their own, so they come from the ends of the indexes on any engine.
The flows are counted by a second statement: on Aria and MyISAM the count is
kept with the table, so it is quick; on InnoDB it reads the partition's
smallest index, which costs more on a large partition.  What was cached before the upgrade that added this check may
already be missing such a flow, so it is built again: by the next report that
reads it, or by `cli/materialize_queries.php`, so run that once after
upgrading.

The time range of a cold partition is kept by the process, a web request or
a script, for up to an hour.  Before a report relies on it to scan the whole
partition, it reads the partition's range again, and the query of a whole
partition keeps the report's time range anyway.  A flow that arrives in a
cold partition later therefore never brings flows from outside the report's
time range into it, and a partition with such a flow is not cached for that
report.  With MaxScale, a scan whose result is cached runs on the same server
its highest `sequence` was read from, not on a replica that may lag.  The
query of a report run without the Parallel Query (Max Concurrent Threads of 1)
always keeps the report's time range, as it caches nothing.  The Query Service
(`service/flowview-query`) makes the same checks when it runs the shards.  Instead, the table and charts of one report share a single scan of it,
whose result is reused for 60 seconds and then discarded.  Use `--query-id=ID[,ID...]` or
`--nat=on|off` to narrow the run, and `--dry-run` to see what would be run.
Partitions that are already cached and still match their data are skipped,
while partitions that have received more flows since, or have been dropped,
are rebuilt.  Only the partitions of FlowView's own database are listed, so a
restored copy of it on the same database server is never mixed in.

### The materialization queue

Every request to materialize a Filter, from the script, the Filters page, a
saved Filter, the poller or the NBAR upgrade, goes through the
`plugin_flowview_materialize_queue` table, which has one row per Filter.  A
Filter that is already queued or being materialized is never queued a second
time: asking again, however often, is merged into the row that is there.  One
runner at a time, holding the lease in `plugin_flowview_materialize_runner`,
works through the queue one Filter after another, so materializations can not
stack up and overload the database.  The script queues the Filters it is given
and then works through the queue itself, unless another runner already is,
which then runs them.  `--run-queue` only works through the queue.

* A Filter that is saved with a change to what it caches is restarted: the run
  working from its old settings is stopped and the Filter is queued again
  under its new settings.  `--force` does the same from the script.
* Partitions that go cold while a Filter runs are run for it once that run
  ends.
* A Filter that is disabled is cancelled, and a Filter that is deleted is taken
  off the queue, its run stopping at its next check.
* The runner keeps a heartbeat.  When it stops beating and its process is gone,
  the poller takes the lease back and queues its Filter again, and fails the
  Filter after three tries.  A runner on another host, or one whose process can
  not be seen, is given a day, as a copying ALTER TABLE can keep it from
  beating.

`--status` lists the runner, the queue, and the parallel queries that are
running now with the Filter each one is for, with its progress.  When it is
not run from a terminal, for instance when it is started by the Filters page or
the poller, its progress is written to the Cacti log.  Sending the runner
SIGTERM or SIGINT stops its workers and puts the Filter it was working on back
in the queue.  To stop a Filter for good use Cancel Materialization.

Only the partitions a Filter does not have cached are run, a batch of them at a
time, each as its own Parallel Query, as one query for every partition can not
finish within the Maximum Run Time.  A batch that does not finish is followed by
a smaller one, and what a batch cached is kept, so a run that is stopped, or
timed out, carries on from there when it is run again.

Before it scans anything the script gets the partitions ready.  A query waits
for an ALTER TABLE that is running on the partition it scans, and a long one
ends the query at the Maximum Run Time.  So the script waits for an alter that
is already running on a partition it needs, for instance from the schema
upgrade, and then does the alters that are still due itself, one partition at a
time.  The partition still receiving flows is left alone.  The post-NAT columns
are not added, as that is a deliberate choice for large installs.  The script
notes the partitions that do not have them, and they have no NAT data until
`cli/upgrade_nat_columns.php` is run.

You can also queue Filters from the Filters page by selecting one or more of
them and choosing the 'Materialize' action.  They run in the background after
you confirm, and the result is written to the Cacti log.  A Filter that is
already queued or being materialized is not queued again, and the page says so.
The 'Cancel Materialization' action takes a queued Filter off the queue and
stops a running one at its next check, usually within seconds.  An ALTER TABLE
it has already started on a partition is left to finish first, as stopping it
would only roll it back, and no further one is started.  What it already
cached is kept.  The 'NAT Shards' and
'Non-NAT Shards' columns on that page show how many partitions of each Filter
are already cached, with NAT on and with NAT off, out of the total shown in the
'Partitions' column.

New partitions are materialized automatically.  Each poller cycle records the
oldest partition that is not cold yet, and materializes the partitions that
have gone cold since the previous cycle for every Filter, with NAT on and off,
in the background, through the queue.  The first cycle only records it, so run
the script once to materialize the existing ones.  The 'Materialization' column
on the Filters page shows each Filter as Queued, Running, Restarting (after a
change), Cancelling, Up to date, Failed or Required, with when it was queued or
started, and why it failed or who cancelled it, in its tip.  A partition that is
not cold yet is not materialized automatically, so it does not count.

A partition without flows, such as one of the hours the collector could not
store flows while its database's disk was full, is materialized too: its empty
result is cached, and kept while the partition stays empty, so it does not
leave its Filters Required.  When a materialization fails, its tip names the
partitions it failed on and the error the materialization worker gave, such as
the Maximum Run Time, which the Cacti log has in full.  The scan of a partition
that fails, such as on an SQL error, is not cached: the materialization tries
it again in a smaller batch, and then fails, naming it.

### Gaps in the flows

A time without flows between times with flows, an empty or a missing raw
partition, means the reports covering it are incomplete, as when the collector
was stopped or its database could not store the flows.  The poller logs each
gap once in the Cacti log, with its time and its empty partitions, when the
flows after it arrive; the first cycle logs the gaps in the flows kept, the
newest ten one by one.  The Dashboard shows them above its cards, and the Raw
Partitions card lists them all.

When you save a
Filter in a way that changes the data it materializes, such as its report,
device, exporter, or any address, port, interface, AS, protocol, flag or TOS
restriction, a dialog warns you first, and you can Cancel to keep editing or
Continue to save.  Once it is saved, the Filter is queued for materialization,
and a run of it that is working from the old settings is stopped and started
again.

The report of a Filter is part of what is cached for it, so it can not be
changed on the report page: the Report selector is disabled once the Filter has
one.  To change it, Edit the Filter and then materialize it again.  Saving a
Filter does not remove anything from the cache.  The results of the old settings
simply stop matching the Filter.  The line under the Filters table says how many
cached shards match a Filter, which is told by their md5 value, and how many
match none, such as those of a Filter before it was changed, of a deleted
Filter, or of a report with its settings changed on the report page.  The
'Prune' button on the Filters page, after Clear, removes the ones that match no
Filter, after you confirm in its dialog.  It keeps everything that matches a Filter, and does nothing when
the cache keys of a Filter that has a report can not be worked out.

## Interface Names and Utilisation

Flows carry the input and output interfaces as SNMP ifIndex numbers.  FlowView
shows them by name using the interface data query Cacti already polls.  Each
Stream (exporter address) is matched to a Cacti Device: the Device chosen for the
Stream in the 'Cacti Device' column of the Listener's Inbound Streams table, else
a Device whose hostname is the address, else one whose hostname resolves to it
(at most 20 DNS lookups a request).  The ifIndex is then looked up in the
Device's ifName, ifAlias, ifDescr, ifHighSpeed and ifSpeed.  An interface Cacti
does not know is named from the exporter's own NetFlow/IPFIX options records,
when FlowView has collected them.

A Stream that sends nothing for a day is removed from the Inbound Streams
table, unless a Cacti Device was chosen for it, so the choice survives a quiet
exporter.  Interface names and aliases are shown to every user with the
NetFlow User realm, as FlowView has no per Device permissions.

Reports show an interface as `ifName (ifAlias) [ifIndex]`, and the number alone
when its name is not known.  The rows of a report do not say which exporter they
came from, so a report of more than one Stream only names an ifIndex that every
one of its Streams names the same way.  Restrict the Filter to one Stream for
names on every row.  The CSV export has the names as `src_if_name` and
`dst_if_name`.

The Input and Output Interface reports of a Filter restricted to one Stream also
have a Utilisation column: the bytes, in bits, over the timespan of the report,
as a percentage of the interface speed.  It is N/A for an interface whose speed
is not known.  The Source and Dest Interface inputs of the Filter page suggest
the known interfaces of the Filter's Streams.

## Dashboard

The FlowView tab opens on the **Dashboard**, the first of its section tabs
(Dashboard, Flow Reports, Cisco Apps (NBAR)).  Flow Reports and Cisco Apps
still reopen with the settings they were last used with when their tab is
clicked.  The Dashboard is a grid of cards that can be dragged into any order,
removed, added back from the 'Add card' list, expanded, refreshed or opened in
a dialog.  The card order, which cards are expanded and the auto-refresh
interval are kept for each user.  It needs the NetFlow User realm; links to the
management pages are shown only to users who also have NetFlow Admin.

* **Collection / Listeners** - each Listener, whether it is enabled, its
  protocol and port, whether its collector process is running, its exporters,
  when it last received data, and its records and packets per second, decode
  errors and data sets of templates not known yet.  A Listener that is enabled
  but has had no data for 15 minutes is shown as down; one whose collector is
  not running, or with decode errors above 1% of its records, as degraded.
* **Exporters** - every exporter (stream) with its version, rates and when it
  was last seen.  An exporter silent for 15 minutes is stale.
* **Data Rates** - the flows, packets and bytes per second of all exporters
  together, and the flows stored per hour over the last 24 hours (per day over
  the last 7 days with daily partitions), estimated from the row counts the
  database keeps for the raw partitions.
* **Raw Partitions** - the number, size, rows and the oldest and newest raw
  partition, the retention and partitioning settings, and the largest
  partitions.  It warns when partitions are older than the retention allows,
  which means the cleanup is not running, and when there are gaps in the flows,
  which it lists.
* **Table Sizes** - the largest FlowView tables, and the space taken by the
  raw partitions, the materialized and cache tables, the IRR and registry
  tables and the rest.
* **Database Storage** - how full the disk holding the database is, from
  `information_schema.DISKS` (the MariaDB Disks plugin) when it is installed,
  or from the file system when the database runs on the Cacti host.  It warns
  above 80% used and is down above 90%.  It also shows the space FlowView takes
  and the free space inside its InnoDB tables.
* **Filters** - the Filters and how many are enabled, the Scheduled Reports
  and the last one sent, and how many Filters are materialized up to date,
  being materialized or need it.
* **Templates** - the templates each exporter sent: their observation domain,
  whether they are options or data templates, whether FlowView supports them
  and whether they carry an application, with each field's id, enterprise
  number, length and support.
* **Exporter Options** - the sampling rate and the interface names each
  exporter told about in its options records.
* **IRR Collection** - each Internet Routing Registry FlowView imports, with
  its status, serial, when it was last checked and imported, how long the
  import took, its records and how many the import added, updated and removed.
  A registry whose serial could not be read or whose import failed is down,
  and keeps the records of its last good import; one not confirmed current for
  7 days is stale.
* **IRR Data Quality** - for each registry, its records without a date of
  their last change, the values longer than their column, which the database
  cut short, and the values of attributes the tables have no column for (the
  Cacti log names the columns and attributes).  It warns when a value was cut
  short.
* **IRR Size by Registry** - the records of each registry and the space they
  take, each registry table's size shared out by the registry's part of its
  records, and the records and size of each kind of object.

The IRR cards are shown only while Download IRR Databases is on.  Turning it
off takes them off the Dashboard, and the next poller run unregisters their
Intropage panels, which removes them from every user's Intropage dashboard;
turning it on again registers them again, to be added back.

Each IRR import keeps what it found for these cards in
`plugin_flowview_irr_imports`, one row a registry.  The upgrade counts the
records of the registries loaded before, once, so the cards show them before
each registry next changes; their quality is measured by that import.  A
registry only checked before the upgrade gets its counts there too, keeping the
status of its check, and a count that can not be written fails the upgrade, so
it runs again.

The Dashboard follows the Cacti theme.  `css/dashboard.css` draws the status
pills, tiles, bars and title bar washes of the cards from variables that the
theme's own stylesheet, `css/<theme>.css`, sets from the theme's title bar,
surfaces, text and device status pills, for every theme Cacti publishes
(cacti, dark, deepness, emerald, midwinter, modern, paper-plane, paw, raspberry and
sunrise).  A theme without one of its own keeps the light card defaults.

The collector counts the packets, bytes, records, decode errors and data sets
of unknown templates of each exporter in memory, and writes them, with the
packets and records per second since the last write, to
`plugin_flowview_device_streams` when it refreshes the stream, every 5 minutes.
The upgrade adds the columns for them; until it has run, the cards show what
they can without them.

The collector keeps at most 1,024 templates for each exporter and source id or
observation domain, and 16,384 templates and 262,144 template fields in all;
when it is full, it drops the templates of the exporter it heard from longest
ago, which that exporter sends again with its next template refresh.  A packet dated outside the Data Retention
Policy, or more than a day ahead of the Cacti server, is stored in the
partition of the current time and logged once an hour, so check the clock of
an exporter that causes that warning.  A Listener's Allowed From is a comma
separated list of IPv4 addresses and networks in CIDR form, or 0.0.0.0 for
every exporter; an entry that is not a valid address or network matches
nothing.

## Intropage integration

When the Intropage plugin is installed, FlowView registers each Dashboard card
as an Intropage panel through Intropage's panel registration API, so the cards
can be added to an Intropage dashboard.  The panels register when FlowView is
installed, are checked again on every poller run (which does nothing while they
are unchanged, and registers them again when they changed or Intropage lost
one), and are removed when FlowView is uninstalled.  Without Intropage nothing
is registered and FlowView works as before.

| Panel id | Title | Level | Width |
| --- | --- | --- | --- |
| `flowview_fleet_events` | Events | User | quarter-panel |
| `flowview_fleet_listeners` | Collection / Listeners | User | half-panel |
| `flowview_fleet_streams` | Exporters | User | quarter-panel |
| `flowview_fleet_rates` | Data Rates | User | quarter-panel |
| `flowview_fleet_storage` | Database Storage | User | quarter-panel |
| `flowview_fleet_partitions` | Raw Partitions | User | quarter-panel |
| `flowview_fleet_tables` | Table Sizes | User | quarter-panel |
| `flowview_fleet_filters` | Filters | User | quarter-panel |
| `flowview_fleet_options` | Exporter Options | User | quarter-panel |
| `flowview_fleet_templates` | Templates | User | half-panel |
| `flowview_fleet_irr_collection` | IRR Collection | User | half-panel |
| `flowview_fleet_irr_quality` | IRR Data Quality | User | quarter-panel |
| `flowview_fleet_irr_size` | IRR Size by Registry | User | quarter-panel |

Intropage lays its panels out on three columns: a quarter-panel takes one, as
every core panel does, and a half-panel two.  Only the wide tables of the
Listeners, Templates and IRR Collection panels take two columns.  The three
IRR panels are registered only while Download IRR Databases is on.

Every panel registers at the normal height, which a user can grow.  Like
Intropage's own panels, each fits its content to the lines of its height: the
user's Number of Lines setting (5 by default), twice that when double and three
times when triple.  Every table, list, bar or label row takes a line, a row of
tiles takes one (two tiles a line in a one column panel, four in a two column
one) and the Data Rates chart three.  The tables show as many rows as fit, at
least one, after the parts that matter less are left out (the notes, then the
tiles, and the tables the Raw Partitions and Table Sizes cards can do without);
whatever is left out is counted in a last "+N more" line linking to the FlowView
Dashboard.  The Dashboard itself shows its cards whole, as before.  The panels
fit whatever height Intropage gives them, so a panel resized on an
Intropage dashboard (per-dashboard panel layouts, Cacti/plugin_intropage#513)
shows more or fewer rows to match.

A panel an administrator disabled in Intropage stays disabled when FlowView
registers it again.  When a remote FlowView database can not be reached, the
panels say so in grey rather than stopping Intropage's poller.

The panels are user panels: Intropage renders each, every 5 minutes, for each
user who has it, from the same card functions as the Dashboard, showing the card
body collapsed and without its tools.  A user without the NetFlow User realm
(`flowview.php`), directly or through a group, gets a grey notice that they may
not view FlowView instead of any FlowView data, whatever Intropage grants them.
FlowView's own pages show every NetFlow User the same flows, so the panels do
too.  As the poller renders them without the user's session, the panels leave
out the links to the management pages and the Cacti log events of the Events
card, which lists the gaps in the flows.  Earlier builds of this integration
registered the panels as system panels, one result for everyone.  When the sync
registers such a panel again as a user panel, it gives each user who placed it
on a dashboard a row of their own (or keeps the one they have), moves their
placements to it keeping their place and height, and removes the shared result
and what Intropage cached of it; the next poller run fills each user's row
through the realm check.  The Templates panel reads
the first 25 templates, and counts the rest in its "+N more" line, and a card
too large for Intropage to keep (60,000 bytes) shows a notice pointing to the
Dashboard instead.  The panel alarm
follows the card: down is red, degraded is yellow, up is green and the rest grey.

Intropage loads only the shared card stylesheet, so each panel starts with a
link to `css/intropage.css` (with the FlowView version as a cache-buster) and
wraps its body in `.flowviewPanel`.  That file holds only the FlowView table and
note rules the panels need, all scoped to `.flowviewPanel`, in colours taken
from the text colour so they suit any Intropage theme.

FlowView has no site filter, so its panels declare no request variables.

## Realms and Menus

The plugin registers two realms, which you grant under Plugin Permissions on the
Permissions tab of a user or group:

* **NetFlow User** - allows viewing flow reports (`flowview.php`).
* **NetFlow Admin** - allows managing Listeners, Filters, Schedules and
  Databases.  Saving, renaming or deleting a Filter from the report page also
  needs it; the report page shows those buttons only to users who have it.

Administrators manage the plugin from the **FlowView** menu in the Console,
which has the entries Listeners, Filters, Schedules and Databases.

### Internet Routes

The **CIDR/Routes** tab of Databases lists the routes of the Internet Routing
Registries, which run to millions.  Each page is read from an index, so it
shows at once however far it goes:

* The routes sort by their address (IPv4 before IPv6, in numeric order), by AS
  number or by source; the other columns can not be sorted.
* The search finds the routes that hold an IP address or network, and a
  network also those inside it; the routes an AS number (`AS3356` or `3356`)
  originates; the routes that start with the start of an address
  (`192.0.2`); or the routes whose description or maintainer has all the
  given words of 4 letters or more.  Shorter text is looked for anywhere in
  the description and the maintainer, which takes longer.
* The routes are never counted, as that reads every one of them: the page
  offers Previous and Next, and Next only when another route follows.
* **Also In** lists the other sources that publish the same route.

The address, AS number and full text indexes are added by the upgrade, or by
the next IRR import, which rebuilds the route table once.

## Command Line Utilities

* `cli/import_flows.php` - imports legacy flow data; see Upgrading from Prior
  Versions above.
* `cli/repair_tables.php` - alters the `plugin_flowview_raw` tables so the
  domain, remote domain, remote port and next hop columns have the current
  column sizes.
* `cli/fixprivate.php` - repairs the domain and remote domain of flows in the
  `plugin_flowview_raw` tables whose source or destination address starts with
  `192.` but is not in `192.168.`, by looking the address up again in DNS.
* `cli/bulkarin.php [--proceed] [--ips] [--origins]` - bulk resolves
  unverified ARIN details and locates the Origin AS via whois when ARIN does
  not provide it.  `--proceed` is required to run it.
* `cli/applications.php` - imports application names, sets the
  application decoder profile of a stream, adds `app_id` to older partitions,
  backfills the applications of the first NBAR reports and rebuilds the NBAR
  summaries; see Application Visibility below.
* `cli/cleanup.php [--proceed]` - kills lingering parallel query
  processes, drops leftover map tables and purges the parallel query cache and
  orphaned shards.  It is meant for developers who want to reset their
  database, must be run as a super user, and requires `--proceed`.
* `cli/drop_raw_tables.php [--proceed]` - drops the raw flow partition tables.
  Like `cli/cleanup.php`, it is meant for developers resetting their database,
  must be run as a super user, and requires `--proceed`.
* `cli/upgrade_nat_columns.php [--dry-run]` - adds the post-NAT columns to raw
  partitions created before NAT support.  It is safe to run again, and
  `--dry-run` lists the partitions it would alter.
* `cli/upgrade.php [--forcever=VERSION]` - the background schema upgrade, which
  FlowView starts by itself when the plugin is upgraded.  Run it by hand only to
  repeat an upgrade from `VERSION`.
* `cli/geo_import.php --type=asn|country --file=FILE` - loads the AS number or
  country database used to enrich addresses; see AS Number and Country
  Enrichment below.
* `cli/load_irrdb.php [--force] [--source=NAME[,NAME...]] [--mirror=URL] [--list] [--debug]` -
  downloads the Internet Routing Registry databases and loads them into the
  registry tables now, as the poller does once a day when **Download the
  Internet Registry Daily** is enabled.  A registry is loaded only when its
  serial changed since it was last loaded; `--force` reloads every registry
  regardless, and a registry named with `--source` is always reloaded.
  `--mirror` downloads the files from another location, such as a
  `file:///` directory holding copies of them, `--list` shows the serial
  each registry was last loaded at, and `--debug` shows each serial check,
  download and record count.  For each registry it loads, it shows how many
  records of each table were stored, how many of them were new or updated,
  and how many were removed.
* `cli/top_talkers.php --user-id=ID --device-id=ID --if-index=INDEX --direction=ingress|egress` -
  prints the busiest addresses of an interface as JSON; see Top Talkers from
  Scripts and Plugins below.

All of these change to the Cacti directory themselves, so they can be run from
anywhere, for example `php /var/www/html/cacti/plugins/flowview/cli/cleanup.php --proceed`.

## Top Talkers from Scripts and Plugins

`cli/top_talkers.php` and the `FlowviewQuery` class list the addresses that
moved the most bytes through one interface. Both only read, and both return the
same rows in the same order as a Source IP or Destination IP report with the End
Time range type.

```
php plugins/flowview/cli/top_talkers.php --user-id=25 --device-id=42 --if-index=3 --direction=ingress
```

This covers the last 15 minutes and 10 addresses. Run it with `--help` for the
other options. On an error it prints the code and the reason to standard error
and exits with status 1. `--user-id` is the Cacti user whose permissions apply,
and `--device-id` is the Cacti device whose exporter address FlowView matched to
a stream.

From another plugin:

```php
$file = $config['base_path'] . '/plugins/flowview/includes/FlowviewQuery.php';

if (!api_plugin_is_enabled('flowview') || !is_file($file)) {
	return;
}

require_once $config['base_path'] . '/plugins/flowview/setup.php';

// null is a working connection: FlowView then shares Cacti's
if (flowview_connect(false, false) === false) {
	return;
}

require_once $file;

$until  = time();
$result = FlowviewQuery::topTalkers($user_id, 42, 3, 'ingress', $until - 900, $until, ['limit' => 5]);

if ($result->error !== null) {
	// One of the codes below.
	return;
}

foreach ($result->talkers as $talker) {
	print $talker['ip'] . ' ' . $talker['bytes'] . PHP_EOL;
}
```

The class checks that `$user_id` is enabled, holds the NetFlow User realm and
may view the device. The caller must make sure it is the person asking. `$since`
and `$until` are Unix times, both included and at most an hour apart.

| Option | Value |
| --- | --- |
| `group_by` | `source_ip` (the default) or `destination_ip` |
| `limit` | 1 to 100, 10 by default |
| `listener_id`, `exporter`, `engine_type`, `engine_id` | Choose one Listener, exporter address or engine when the device has more than one. Engines of different types can have the same ID |

Each talker has `ip`, `bytes`, `packets`, `flows`, `sampling` and
`sampling_interval`. The counters are the ones the exporter sent and are never
scaled up. `sampling` is `known`, `unknown` or `mixed`, and only a `known` one has
an interval. `$result->missing` names the raw partitions in the window that no
longer exist, so an incomplete answer can be told from a quiet interface.

| Error | Meaning |
| --- | --- |
| `invalid_request` | An ID, the window or an option is not valid |
| `access_denied` | The user is missing, disabled or has no NetFlow User realm, or Cacti authentication is off |
| `not_found` | The device does not exist, the user may not view it, or FlowView has no stream from it that matches `listener_id` and `exporter` |
| `ambiguous_interface` | The device has more than one stream, or more than one engine uses this interface number; choose one with an option |
| `query_too_large` | The window is longer than an hour or covers more than three partitions |
| `timeout` | The queries took longer than five seconds |
| `read_failed` | A query failed; the Cacti log has the reason |

## AS Number and Country Enrichment

Many exporters send no source or destination AS number, which leaves the AS
reports with nothing but AS 0.  FlowView can fill these in, and show the AS
name and the country of the addresses in its reports, from local databases
that you provide.  Nothing is looked up on the Internet.

Two tables in the FlowView database hold the data: `plugin_flowview_geo_asn`
(address range, AS number and AS name) and `plugin_flowview_geo_country`
(address range, country code and country name).  The ranges are stored in
`INET6_ATON()` form, as the raw flow tables store addresses, so IPv4 and IPv6
are both supported.  The address family leads their key, so looking up an
IPv6 address only reads IPv6 ranges.  `plugin_flowview_geo_as_names` holds
the name of each AS number once, for the reports and the auto-complete, and is
rebuilt with each AS import.

### Getting the databases

The free IP2Location LITE databases work as they are downloaded, after
registering at <https://lite.ip2location.com>:

* **IP2Location LITE ASN** (`IP2LOCATION-LITE-ASN.CSV` or the IPv6 file
  `IP2LOCATION-LITE-ASN.IPV6.CSV`) for the AS numbers and names.
* **IP2Location LITE DB1** (`IP2LOCATION-LITE-DB1.CSV` or
  `IP2LOCATION-LITE-DB1.IPV6.CSV`) for the countries.

The IPv6 files hold the IPv4 ranges as well, as IPv4-mapped addresses
(`::ffff:0:0/96`), which are stored as IPv4, so use those when your flows have
IPv6 addresses.  IP2Location LITE data is licensed under CC BY-SA 4.0 and
requires attribution; see their site.

Any other source, such as a routing table dump, can be converted to a CSV file
of networks in CIDR notation, one per line:

```
# AS numbers: network/length,asn,as_name
192.0.2.0/24,64500,EXAMPLE-NET
2001:db8::/32,AS64501,EXAMPLE6-NET

# countries: network/length,country_code[,country_name]
198.51.100.0/24,NL,Netherlands
```

Lines that can not be read, such as a header line or a comment, and the ranges
IP2Location has no data for (`-`), are skipped.

Networks may overlap, as they do in a routing table dump, and may come in any
order.  Overlapping networks are flattened when they are loaded, so each
address gets the data of the most specific network that holds it: with
10.0.0.0/8 and 10.1.0.0/16 loaded, 10.1.2.3 gets the /16 and 10.2.3.4 the /8.
The Cacti log says how many networks overlapped.  A file in order without
overlaps, as the IP2Location files are, is loaded as it is read; any other is
read into memory first.

### Loading them

```
php plugins/flowview/cli/geo_import.php --type=asn --file=/path/IP2LOCATION-LITE-ASN.IPV6.CSV
php plugins/flowview/cli/geo_import.php --type=country --file=/path/IP2LOCATION-LITE-DB1.IPV6.CSV
```

The file is loaded into a staging table, which then replaces the loaded data
with one `RENAME TABLE`, so the collector and the reports never see a half
loaded table.  A file without any usable line leaves the loaded data as it
is.  Only one import runs at a time; another waits for it to finish.

To keep the data current without a cron job, enter the paths of the files
under Settings > Flowview > AS Number and Country Enrichment (AS Database File
and Country Database File).  The poller loads a file again whenever it
changes, so replacing the file with a newer download is enough.  It starts
`cli/geo_import.php --reload`, which loads the changed files one after the
other, and only marks a file loaded once it loaded, so a file that failed is
tried again by the next poller run.

### What gets enriched

* **Fill in Missing AS Numbers** (off by default): when the exporter sends 0
  as the source or destination AS number, the collector looks the address up
  and stores the AS number it finds.  AS numbers the exporter sends are always
  kept.  The collector keeps the answers for the 50,000 most recently seen
  addresses, so it does not query the database for every flow.  Flows already
  stored are not changed.
* **AS names**: the reports show the name of each AS number they list, from
  the AS database, or else the `aut-num` objects of the Internet Registry when
  it is downloaded.
* **Show the Country of Addresses** (off by default): reports that list IP
  addresses show the country code of each address, with the country name as
  its tooltip.
* **AS auto-complete**: the Source AS and Dest AS fields of the Filter editor
  suggest AS numbers by number prefix or by name, from the AS names and the
  Internet Registry, once at least 2 characters are typed.  A chosen AS number
  is added to the comma separated list.

There are no Source Country or Destination Country reports.  Grouping flows by
country would need the country of every flow in the raw flow tables, which
store no such column, or a range lookup per flow inside the query of every
partition, which the parallel query and its cache of partition results are
not built for.

## Application Visibility (Cisco NBAR2 and vendor equivalents)

Many exporters classify the application of each flow with deep packet
inspection: Cisco calls this NBAR2, Palo Alto App-ID, Juniper AppID/AppSecure,
Fortinet Application Control, SonicWall App Control, ntop nDPI and Citrix
AppFlow.  FlowView stores that classification with every flow, so it can be
reported, filtered and charted like any other flow attribute.

### How it works

* There is one template engine.  `flow_collector.php` follows the NetFlow v9
  and IPFIX template stream of every exporter, including Options Templates,
  and decodes the application of a flow from the same record as its
  addresses, ports and counters.  Templates are kept per exporter and source
  id (v9) or observation domain (IPFIX).
* The application is stored in the `app_id` column of the raw flow
  partitions (`plugin_flowview_raw_*`).  `app_id` is the id of the
  application in `plugin_flowview_applications`, which holds one row per
  application: the vendor namespace, the vendor's own key, and the name,
  description and category the exporter or an import provided.  Names that
  arrive after the flows never require the flows to be rewritten.
* A template that carries an application is recognised as such and shown as
  **Supported (Application)** in the Listener's template viewer.
* FlowView Filters have an **Application** statistical report and an
  **Applications** filter (application names, where `*` matches anything, or
  application ids).  Like any other Filter change, changing them
  re-materializes the Filter.
* The Cisco Apps (NBAR) report reads the same raw partitions.  Its hourly and
  daily summaries are materialized from them by the poller, and are built
  again whenever late flows arrive for an hour.  Because the raw partitions
  are the source, the summaries can be materialized again at any time while
  the partitions are retained (see `--rebuild-summaries` below).

### How each vendor is handled

| Vendor | What the exporter sends | Key stored | Names come from |
|---|---|---|---|
| Cisco NBAR2 (IOS-XE Flexible NetFlow, ASR, ISR, Catalyst, SD-WAN) | `applicationId` (IE 95): an RFC 6759 classification engine byte and a selector | `cisco` `engine:selector` | The application Options Template (IE 95/96/94, categories IE 12232-12234 or 9.12232-12234), learned automatically; or an import of `show ip nbar protocol-id` |
| Fortinet FortiGate | IE 95 in the flow templates, 9 bytes: engine 20 (PANA-L7-PEN), PEN 12356, FortiGuard application id | `fortinet` `id` | Options Template 257 (IE 95/96/94/372), learned automatically |
| Juniper SRX (`export-extension app-id`) | IE 95, 4 bytes, holding the plain Juniper AppID rather than an RFC 6759 engine and selector | `juniper` `id`; custom applications (16777216 and up) are scoped to the exporter | Not exported.  Import `show services application-identification application summary` |
| Palo Alto Networks PAN-OS | NetFlow v9 field 56701, the App-ID name (no numeric id), in its enterprise templates | `paloalto` `name:<app-id>` | The flow record itself |
| SonicWall (IPFIX with Extensions) | Enterprise 8741 elements: the application id (8741.22), and the Applications static table, described by the Table Map and Column Map templates | `sonicwall` `id` | The Applications static table, learned automatically |
| ntop nProbe (nDPI) | `L7_PROTO`/`L7_PROTO_NAME`: v9 fields 57590/57591, IPFIX 35632.118/119 | `ntop` `id` (or `name:` when only a name is sent) | The flow record, or an import of nDPI's `ndpi_protocol_ids.h` |
| Citrix NetScaler AppFlow | 5951.151 (`appNameAppId`) and 5951.150 (incarnation); the AppName map 5951.152 | `citrix` `incarnation:id`, scoped to the appliance | The AppName records, learned automatically |
| Citrix SD-WAN | IE 95 and IE 96 in the flow templates | `citrix` (set the stream profile) | The flow record |
| Any RFC 6759 IANA engine (IANA-L3 protocols, IANA-L4 ports, EtherType, LLC) | IE 95 with engine 1, 3, 18 or 19 | `iana` `engine:selector`, shared by every vendor | Named from the operating system's protocol and service databases |

Application ids are only meaningful within their vendor's registry, so the
namespace is part of every identity: the same number from Cisco and from
Fortinet is two different applications.

### Vendor by vendor

Every vendor follows the same path through FlowView:

1. The exporter sends its templates.  FlowView parses them, notes which carry
   an application, and works out the stream's vendor (or uses the profile
   you set).
2. Each flow record is decoded with its template.  The vendor's application
   value becomes an identity: a namespace (the vendor), an optional scope
   (the exporter, for device local ids) and the vendor's own key.
3. The identity is looked up in, or added to, `plugin_flowview_applications`,
   and its id is stored in the flow's `app_id`.
4. Names arrive from the exporter's options or table records, from an import,
   or from the IANA registries, and are written to the dictionary only.
5. Filters, the Application report and the Cisco Apps (NBAR) summaries read
   `app_id` from the raw partitions.

What differs by vendor is where the application value and its name come from,
and how much you have to do:

| Vendor | Effort | What you do |
|---|---|---|
| Cisco NBAR2 | Easy | Export the application in the flow record and the application options |
| ntop nProbe | Easy | Add the L7 fields to the nProbe template |
| Palo Alto PAN-OS | Easy, with caveats | Enable PAN-OS field types; names only |
| Citrix NetScaler | Moderate | Enable AppFlow with the AppName map; ids are per appliance |
| Fortinet FortiGate | Moderate | Export application control data; set the Fortinet profile if needed |
| Citrix SD-WAN | Moderate | Set the stream's profile to Citrix |
| Juniper SRX | Challenging | Export the app-id extension, import the names, mind custom ids |
| SonicWall | Challenging | IPFIX with extensions and the static tables; only some templates classify |

**Cisco NBAR2** (IOS-XE Flexible NetFlow, ISR, ASR, Catalyst, SD-WAN).  Add
`match application name` to the flow record, and `option application-table`
(plus `option application-attributes` for categories) to the flow exporter.
The flows carry IE 95, an RFC 6759 classification engine and selector, and
the options records name every application each time the exporter sends
them (the option timeout, ten minutes by default).  Auto Detect handles Cisco without a profile.  If the options are
not exported, applications appear as `cisco engine:selector` until named;
`show ip nbar protocol-id` can be imported instead.

**ntop nProbe** (nDPI).  Add `%L7_PROTO` and `%L7_PROTO_NAME` to the nProbe
template (`-T`).  Every flow carries both the nDPI id and its name, so the
dictionary fills itself.  nDPI renumbers protocols between releases, so when
importing `ndpi_protocol_ids.h` use the one matching the probe's version.

**Palo Alto Networks PAN-OS**.  In the NetFlow server profile, enable
**PAN-OS Field Types**.  PAN-OS exports NetFlow v9 only, and sends the App-ID
name (field 56701) without a number, so each application is keyed by its
name.  Names arrive with every flow, but there are no categories, and an
application that App-ID renames after a content update is a new application.

**Citrix NetScaler AppFlow**.  Enable AppFlow and an AppFlow collector, and
keep the AppName map refresh (`appnameRefresh`) enabled.  Flows carry the
application id (5951.151) and an incarnation (5951.150) that changes when the
appliance rebuilds its id table, and the AppName records name them.  The ids
only mean something on the appliance that issued them, so each application
is scoped to its exporter: the same application on two appliances is two
dictionary rows with the same name.

**Fortinet FortiGate**.  Enable NetFlow or IPFIX export with application
control on the policies whose traffic you want classified.  FortiOS sends IE 95
as the PANA-L7-PEN engine (20), Fortinet's enterprise number (12356) and the
FortiGuard application id, and names it in options template 257, so Auto
Detect recognises it.  A FortiGate that sends IE 95 without that engine needs
the **Fortinet FortiGate** profile on its stream.  This layout follows
Fortinet's documentation and RFC 6759; it has not yet been checked against a
packet capture from a FortiGate.

**Citrix SD-WAN**.  The appliance sends IE 95 and IE 96 using RFC 6759
proprietary engines, which are byte for byte the same as Cisco's.  Auto Detect
therefore files them as Cisco: set the stream's profile to **Citrix NetScaler
/ SD-WAN**.  Names arrive in IE 96 with the flows.

**Juniper SRX** (AppSecure / AppID).  Enable `export-extension app-id` in the
inline flow monitoring template (IPFIX or v9).  This is the hardest vendor:

* IE 95 holds Juniper's 4 byte AppID, not an RFC 6759 engine and selector,
  so its bytes have to be recognised as Juniper.  Auto Detect does this when
  the first byte is zero, which covers every predefined application, or when
  the first byte is one and the rest exceeds 255, which no IANA protocol
  number does (custom applications start at 16777216).  It then remembers
  that the stream is Juniper.  The first custom ids up to 16777471 look like
  IANA protocols until then, so set the **Juniper SRX** profile to remove the
  guesswork.
* The SRX exports no names.  Import the output of `show services
  application-identification application summary` (`--format=juniper`),
  and again after signature package updates.
* Custom applications (16777216 and up) are numbered by each device, so
  import their names per exporter with `--scope=<exporter address>`.

**SonicWall** (IPFIX with Extensions).  Select IPFIX with extensions as the
external collector format, and enable sending the static AppFlow tables.  The
application id is the enterprise element 8741.22, and the names are in the
Applications static table, described by the Table Map and Column Map
templates; FlowView reads both and learns the names.  The difficulty is that
SonicWall's own flow template (257) uses SonicWall-only fields, both
directions in one record and integer addresses, and FlowView does not turn it
into flows.  Applications are recorded only for the templates that carry the
IANA addresses together with 8741.22, see Known limitations.

**Any RFC 6759 IANA engine** (IANA-L3 protocol numbers, IANA-L4 ports,
EtherType, LLC).  These need nothing: they share the `iana` namespace across
vendors and are named from the host's protocol and service databases.

### Comparing applications across vendors

Application ids are kept per vendor registry, because the same number means
different applications to different vendors, and there is no common catalog
to map them onto.  To see one application across a mixed estate, filter by
name: the **Applications** filter matches names in every namespace, so
`*webex*` selects Cisco's, Fortinet's and Palo Alto's Webex applications
together.  The Application report lists each vendor's application on its own
row, under its own name.

### Which vendors are more challenging

* **Juniper SRX**: no names on the wire, an applicationId that is not RFC 6759
  encoded, device local custom ids, and catalogs that change with every
  signature update.  Plan on the Juniper profile and on importing names.
* **SonicWall**: only part of its traffic is classified, because its main flow
  template is not translated, and names depend on the static tables being sent.
* **Citrix SD-WAN** and some **Fortinet** setups: the bytes are valid RFC 6759,
  so they are taken for Cisco unless the stream's profile is set.
* **Palo Alto**: easy to set up, but name only keys break history when App-ID
  renames an application, and there are no categories.
* **Citrix NetScaler**: ids are per appliance, so the same application appears
  once per appliance.

Cisco NBAR2, ntop nProbe and the IANA engines work without any setup beyond
the exporter.

### Decoder profiles

IE 95 can not always be decoded from its bytes alone: a Juniper AppID looks
like an RFC 6759 value with an invalid (zero) or impossible engine, and
Citrix SD-WAN and Cisco both use RFC 6759 proprietary engines.  Each inbound
stream therefore has an **Application Profile**, shown in the Listener's
**Inbound Streams** table:

* **Auto Detect** (the default) works the vendor out from the templates
  (Palo Alto, ntop, SonicWall and Citrix enterprise fields) and the values
  (a zero engine byte only ever comes from Juniper), and shows what it
  detected.  RFC 6759 proprietary engines are taken to be Cisco.
* A vendor profile forces that vendor's decoding for the stream, for
  instance **Citrix NetScaler / SD-WAN** for an SD-WAN appliance, or
  **Juniper SRX** for an SRX whose first AppIDs happen to look like RFC 6759.
* **Ignore Application Data** stores the stream's flows without an
  application.

The listener reads a changed profile within five minutes.  It can also be set
from the command line, see below.

### Application names and catalogs

FlowView ships no vendor application catalogs: they are licensed by their
vendors and change with every signature update.  Names are learned from the
exporters wherever they send them, which covers Cisco, Fortinet, SonicWall,
Citrix, Palo Alto and ntop, and the IANA engines are named from public
registries.  Applications without a name yet are shown by vendor and key,
for example `cisco 13:453`, until a name arrives.

For Juniper, which exports no names, or to name applications before the
exporter sends them, import a catalog you produce from your own devices:

```shell
php cli/applications.php --import --format=juniper --file=srx-apps.txt
php cli/applications.php --import --format=juniper --file=custom.txt --scope=192.0.2.1
php cli/applications.php --import --format=cisco --file=nbar-protocol-id.txt
php cli/applications.php --import --format=ndpi --file=nDPI/src/include/ndpi_protocol_ids.h
php cli/applications.php --import --format=csv --file=names.csv
php cli/applications.php --list [--namespace=juniper]
```

The CSV format is `namespace,key,name[,description,category,sub_category,app_group[,scope]]`.
`--scope` applies device local ids, such as Juniper custom applications, to one
exporter.

### Command line

`cli/applications.php` manages application data:

* `--profile=EXPORTER=PROFILE --listener-id=N` sets the decoder profile of a
  stream.
* `--add-column [--start=DATE] [--end=DATE]` adds `app_id` to raw partitions
  created before application support.  New partitions always have it, and the
  upgrade adds it to the live partition.  It goes after `protocol`, with the
  other flow metadata ahead of the counters, where new partitions have it.  On
  InnoDB with MariaDB 10.4+ or MySQL 8.0.29+ the column is added instantly; on
  other engines, such as Aria
  partitions that have rotated, the table is copied, so run it at a quiet
  time.  Until a partition has the column, reports read its flows as having
  no application.
* `--backfill-from-nbar [--start] [--end] [--add-column] [--no-rematerialize] [--keep-legacy]`
  copies the applications of the first NBAR reports onto the raw flows, then
  drops the legacy tables it copied completely, see Upgrading below.
* `--drop-legacy` drops every table of the first NBAR reports at once, whether
  or not it was copied, see Upgrading below.
* `--rebuild-summaries [--start] [--end]` summarises the retained hours again,
  for instance after a backfill or a profile change.  Only hours whose raw
  partitions are still retained are rebuilt, so history is never replaced by
  nothing.

### Upgrading from the first Cisco Apps (NBAR) reports

Installations that ran the first NBAR reports (pull requests #295 and #297)
kept a second copy of the application flows, in `plugin_flowview_nbar_data`
(#295) or the time slices `plugin_flowview_nbar_data_<year><day>[<hour>]`
(#297), with the names in `plugin_flowview_nbar_names`.  The upgrade, which
runs in the background as usual:

1. moves the names into `plugin_flowview_applications`,
2. converts the hourly and daily summaries from hexadecimal application ids to
   application ids, keeping the history that was already summarised,
3. adds `app_id` to the live raw partition,
4. copies the applications of the hours that had not been summarised yet from
   the legacy tables onto the raw flows they came from, so they are
   summarised from the raw partitions like every later hour,
5. and stops writing the legacy tables.  They are dropped once they are older
   than the NBAR History Retention.

The NBAR settings, account preferences and report pages are kept.  To give
the older raw flows their applications as well, so FlowView Filters can report
on them, run the backfill before the legacy tables expire:

```shell
php cli/applications.php --backfill-from-nbar --add-column
```

The backfill matches each legacy per-minute record to the raw flows of the
same capture, exporter, addresses, ports and protocol that ended within a
minute of it, and only sets flows that have no application.  It then drops the
cached results of the partitions it changed and starts a materialization of
every Filter for them.

When it finishes, the backfill drops each legacy table it copied completely:
one whose records all fall inside `--start`/`--end` and whose raw partitions
all have `app_id` (so use `--add-column`) and were updated.  The legacy tables
it could not finish are kept and listed, for a later run or the retention.
Add `--keep-legacy` to keep them all.  Once no legacy table is left, the map
of their ids, `plugin_flowview_app_migrate`, is dropped too.

To remove the legacy tables at once regardless of what was copied, for
instance to reclaim their space, run:

```shell
php cli/applications.php --drop-legacy
```

It drops the slices, the single table of #295, `plugin_flowview_nbar_names`
and `plugin_flowview_app_migrate`.  The applications of the raw flows not
backfilled yet are lost, and so are the names the upgrade had not moved into
the dictionary yet.  The NBAR summaries are kept, and an unfinished conversion
of them still completes: the table that records its progress is never dropped.

The upgrade, the backfill, the drops and the expiry of the legacy tables take
turns through one task of the process registry, so `--backfill-from-nbar` and `--drop-legacy` say so
and stop while the background upgrade is converting the history, and the
upgrade tries again later while either runs.

### Locks and high availability

The work that must not run twice at once (altering a raw partition, the NBAR
summary and daily workers, the page count of a report, the shared scan of the
live partition and the legacy NBAR tables) registers a task of the `flowview`
type in Cacti's process registry, through `register_process_start()`.  The
registry lives in the database, so it is shared by the nodes of a Galera
cluster or a proxy that spreads connections over them, and kept across a
failover.
`register_process_start()` does not check its own INSERT, and on Cacti 1.2.x
two processes that read the registry at the same moment can both register, as
the registry's key includes the pid.  FlowView therefore reads the registry
back after registering, and holds a task only when its own process is the one
registered on it; otherwise it removes its registration and waits its turn.
A task is unregistered when its
work ends, or when its process does, even on a fatal error.  Its timeout is
far beyond the work it guards (an hour for the NBAR workers, a day for an
alter, as a copying `ALTER TABLE` of a large partition can run for hours), as
the registry retires a holder that outlives it.

#### The process registry must be InnoDB in an HA setup

These locks are only as highly available as Cacti's `processes` table.  A
`MEMORY` table is neither replicated to the other nodes of a Galera or
replicated cluster nor kept across a failover or restart, so each node then
keeps its own registry and two Cacti hosts can run the same FlowView task at
once.  In an HA setup the table must be InnoDB, with a unique key on the task.

| Cacti version | `processes` table | Action |
| --- | --- | --- |
| 1.2.32 and later 1.2.x, and develop | Converted to InnoDB with the unique `task` key by `register_process_start()` the first time it runs | None |
| 1.2.29 to 1.2.31 | Created as `MEMORY`, keyed on the pid | Convert it by hand, as below, before relying on FlowView's locks in an HA setup |

On Cacti 1.2.29, 1.2.30 or 1.2.31 only, run the same change that 1.2.32 makes,
once, against the Cacti database, on one node and while the poller is stopped
(between polling cycles).  The table becomes InnoDB first so that the `DELETE`,
which keeps the newest row of any task registered twice, replicates to every
node, and the unique key is added once those duplicates are gone:

```sql
ALTER TABLE processes
	ENGINE=InnoDB;

DELETE older
	FROM processes AS older
	INNER JOIN processes AS newer
	ON older.tasktype = newer.tasktype
	AND older.taskname = newer.taskname
	AND older.taskid = newer.taskid
	AND older.id < newer.id;

ALTER TABLE processes
	ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`);
```

Each node converts its own `MEMORY` rows, and the `DELETE` replicates the rows
it removed rather than its condition, so nodes that held different
registrations still differ afterwards.  On a Galera cluster, stop the poller on
every Cacti host and run `TRUNCATE TABLE processes;` in place of the `DELETE`,
which empties the registry on every node before the key is added.

Check the result with:

```sql
SELECT t.ENGINE,
	(SELECT COUNT(*)
		FROM information_schema.STATISTICS AS s
		WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
		AND s.TABLE_NAME = t.TABLE_NAME
		AND s.INDEX_NAME = 'task'
		AND s.NON_UNIQUE = 0) AS task_key
	FROM information_schema.TABLES AS t
	WHERE t.TABLE_SCHEMA = SCHEMA()
	AND t.TABLE_NAME = 'processes';
```

which should report `InnoDB` and a `task_key` of 3.  Do not run it on other
Cacti versions: earlier releases are not supported by this FlowView, and
later ones convert the table themselves.  A single database server without
failover does not need the change, as one `MEMORY` registry is then shared by
every process.  With more than one Cacti host sharing the database, also use a
Cacti release whose poller maintenance only prunes its own host's registry
entries (Cacti/cacti#9353).

### Known limitations

* SonicWall's own flow template ("Flow IPFIX extn", 257) describes
  connections with SonicWall-only fields, both directions in one record and
  addresses as plain integers, which FlowView does not translate into flows.
  SonicWall flows are classified when a template carries the IANA addresses
  together with the SonicWall application id.  A packet capture from a
  SonicWall would allow the extension template to be mapped through its
  Column Map.
* The Fortinet layout above follows Fortinet's template documentation and
  RFC 6759.  When a FortiGate sends IE 95 without the PANA-L7-PEN engine,
  set the stream to the Fortinet profile.
* The applications of flows in partitions that were never given the `app_id`
  column, or that expired before a backfill, can not be recovered.

## Cisco Apps (NBAR)

Cisco Apps is the application report of FlowView.  It reports the
applications the collector stores with every flow, from NetFlow v9 and IPFIX,
IPv4 and IPv6, for Cisco NBAR2 and the other vendors in Application Visibility
above.

Configure a FlowView listener for each export stream and configure the router to
export application-bearing records to it. The report's Setup guide contains a
Cisco 1100 Series example with placeholders for the collector, UDP port and router
interfaces. Check Cisco documentation for the exact platform and IOS XE release.
Creating a listener alone does not enable NBAR on the router.

The report offers Top applications, Conversations and Connections. Filter by IP
matches either endpoint. Conversations requires the account's Internal Networks
settings to identify hosts and upload/download direction. Combine Options accepts
two or three captures; leave them all unselected to save networks without combining.
Choose one observation point per traffic path: overlapping LAN/WAN captures add
both copies and can overcount traffic.

STATUS describes recent retained application records for each selected capture,
independently of historical report filters. A quiet capture can show no recent
NBAR despite a working exporter. It is not a connectivity test.

First seen and Last seen are the earliest/latest retained observation minutes in
the selected period. They do not prove continuous activity, or give exact connection
start/end times. Missing dates are shown as Unavailable. Average bandwidth divides
data volume by the full selected period. Column sorting applies to the displayed
page; resizing is saved in that browser.

NBAR History Retention is separate from the existing FlowView Data Retention Policy.
It offers 1, 3, 7, 14 or 30 days, with a seven-day default. Timespan choices and custom
ranges respect this setting. The existing Cacti poller maintains summaries and
performs bounded cleanup; no extra scheduled task is required. A shorter retention
setting cannot be undone to recover deleted history. If polling stops, maintenance
and cleanup stop too. Shared maintenance locks are scoped to the FlowView database.

## Cisco Apps (NBAR) historical Connections

Connections reads the automatically maintained daily history for each selected capture.
Opening a report or changing its IP filter does not queue a new complete connection build.
The normal FlowView poller maintains this history; no additional cron job is required.

Pages contain up to 100 connections, ordered by total data volume across the selected
captures and period. Indexed candidates are checked against every selected daily segment
so byte, packet and record totals remain exact. Partial days use hourly or raw data.
Previous, Next and a numeric page field provide navigation without a large dropdown or
an expensive full-result count. Very deep pages or broadly tied results can still require
more work; a shorter period or IP filter reduces that work.

A small account-scoped session cache holds nearby pages for 120 seconds for past periods
and 30 seconds for periods including current data. This is separate from retained history.
The existing authenticated FlowView realm controls access; capture selections and filters are included in cache keys.

## Reusable NBAR daily summaries

Top Applications, Conversations and Connections share daily summaries built automatically
per capture, independently of report filters and Cacti accounts. Calendar days run from
local midnight to the following midnight in the Cacti server timezone, including daylight
saving changes. Completed hours are added to today's summary in bounded transactions.
Completed days are reused; late exports invalidate affected summaries and trigger a rebuild.
Partial days and unpublished or changed intervals fall back to hourly summaries or raw records.
IP, application and IP-version filters are applied to the preserved summary fields.

Daily history follows Cisco Apps (NBAR) History Retention, currently selectable up to
30 days. Retention is a rolling data window, not a new retention period beginning each time
a report is opened. Daily summaries are shared source data and are reused for different
periods, filters and users; access to them is the FlowView realm, as there are no per-capture
permissions. Connections reads pages from
this history rather than preparing another full copy for every selection.

### Database requirements and exporter identity

NBAR daily summary materialization and observation-date backfill require MariaDB statement deadlines. On MySQL, these workers safely defer their DML rather than running without a bound, so daily summaries are never built there: reports of 7 to 30 days read the hourly summaries instead, which is slower but complete. Exact counts use the MySQL SELECT execution-time hint.

New NBAR records retain the actual exporter address through hourly and daily summaries. Legacy rows keep their counters with an unknown exporter, and earlier multi-exporter rows cannot be attributed retrospectively.

NBAR maintenance is launched independently of the poller. A registered supervisor runs the PHP maintenance child with a 90-second process deadline. MariaDB hourly mutations also set and restore a verified 20-second statement deadline. MySQL hourly builds remain available only inside the supervised child; raw records remain the fallback until a checkpoint is published.

NBAR timespan requests keep their session state separate from Flow Reports. Conversation totals exclude IPv4 and IPv6 multicast endpoints, and feed lookup failures are shown separately from empty captures. Retention maintenance drains additional batches across the hourly and daily tables, and expires the legacy NBAR tables of the first reports, within a shared ten-second cleanup budget, under the supervised worker deadline.  The raw flow partitions follow the FlowView Data Retention Policy, so the NBAR summaries can only be materialized again for hours that policy still retains.

Chart fallback labels are grouped by their complete expression, so applications without learned names keep separate slices.

Applications are decoded by the collector's own template engine, so there is no separate NBAR template cache: templates are kept per listener, exporter and source id or observation domain, a template with no record length is ignored, a withdrawn IPFIX template is forgotten, and the collector keeps at most 20,000 application ids in memory, reading the rest from the dictionary.

NBAR maintenance supervision uses PHP's direct argv-array process API rather than Cacti's version-dependent timeout command interface, so startup and hard child termination work on the minimum supported Cacti 1.2.29 and newer releases. Both output pipes are drained in bounded chunks.

# Possible Bugs?

If you figure out this problem, goto GitHub and create a pulls request or open
an issue.

# Future Changes

Got any ideas or complaints, please see the Cacti forums or GitHub for a
resolution.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
