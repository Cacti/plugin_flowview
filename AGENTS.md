# AI Coding Agent Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`flowview`, version 5.0) targeting Cacti 1.2.29+
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`)
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Before You Push

Read this whole file before changing code; several requirements below are enforced by CI. Then,
before every push to a pull request:

1. **Translatable strings:** if you added, changed, or removed a string wrapped in an i18n helper
   (`__()`, `__esc()`, `__n()`, ...), regenerate `locales/po/cacti.pot` (see
   [Internationalization](#internationalization-i18n)) and commit only that file. Check with
   `php tests/bin/check-i18n-pot.php origin/develop`, which the integration workflow runs on
   every PHP version.
2. **Tests:** run the Pest suite from a Cacti checkout with the plugin copied (not symlinked) into
   `plugins/flowview`: `include/vendor/bin/pest --configuration=plugins/flowview/phpunit.xml`.
   Compare any failure with `origin/develop` before treating it as unrelated.
3. **Coverage of changed lines:** CI requires **100%** of the PHP lines a pull request changes to be
   covered by the unit tests (`tests/bin/patch-coverage.php`, run on every PHP version). Run the
   suite with Xdebug and `--coverage-clover=plugins/flowview/coverage/clover.xml`, then
   `php tests/bin/patch-coverage.php <clover.xml> $(git merge-base origin/develop HEAD) 100`
   from the plugin's git checkout. Add tests for each new branch. Do not guard Cacti core
   functions that exist in the minimum supported release (1.2.29) with `function_exists()`: the
   fallback branch can never run under test and fails the gate. Stub such functions in the test
   file instead.
4. **Style:** run `php-cs-fixer fix --dry-run --diff` with Cacti core's `.php-cs-fixer.php` on the
   files you changed, and fix what your change adds (compare with `origin/develop`).
5. **Manifest:** run `php tests/bin/validate-manifest.php` when you add, move, or remove a
   top-level file or directory.
6. **CHANGELOG:** add an entry to `CHANGELOG.md`.

## Technology Stack

### Core Technologies
- **PHP**: Compatible with Cacti 1.2.x supported versions
- **Platform**: Cacti Plugin Architecture (Cacti 1.2.29+)
- **Database**: MySQL/MariaDB; supports a **dedicated flowview database** in addition to the main Cacti database (see `config.php.dist`/`database.php`), similar in spirit to other dual-database Cacti plugins
- **NetFlow**: Ingests NetFlow v5/v9/v10 (IPFIX) via `flow_collector.php`

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `read_config_option()`)
- Optional MariaDB MaxScale for shard/horizontal scaling (`maxscale/`)
- `Net/` vendored network/IP helper classes; `service/` process-management scripts

## Project Structure

```
flowview/                               # Repository root (install to plugins/flowview/ in Cacti)
├── maxscale/                           # MariaDB MaxScale integration assets
├── Net/                                # Vendored IP/network helper classes
├── service/                            # systemd/service unit assets for flow_collector
├── themes/                             # CSS theme overlays
├── arrays.php                          # Configuration arrays
├── config.php.dist                     # Template for dedicated flowview database config
├── config.php                          # Customer copy of config.php.dist (required to complete install; not shipped, whitelisted)
├── database.php                        # flowview_db_* wrapper (dual-database support)
├── flowview.php                        # Main NetFlow viewer UI
├── flowview_devices.php                # Device/exporter administration
├── flowview_filters.php                # Saved filter administration
├── flowview_databases.php              # Database/sharding administration
├── flowview_schedules.php              # Scheduled report administration
├── flowview_process.php                # CLI: parallel query execution / report runner
├── flow_collector.php                  # NetFlow v5/v9/v10 collector daemon
├── functions.php / functions-pre13.php # Core UI + protocol decode helpers
├── cli/                                # CLI utilities (importer, repair, materializer)
│   ├── applications.php                # CLI: application dictionary, catalogs, NBAR backfill
│   ├── bulkarin.php                    # CLI: bulk ARIN resolution
│   ├── cleanup.php                     # CLI: data retention cleanup
│   ├── drop_raw_tables.php             # CLI: drop raw flow partitions
│   ├── fixprivate.php                  # CLI: repair domains of private-range addresses
│   ├── import_flows.php                # CLI flow file importer
│   ├── load_irrdb.php                  # CLI: download and load the Internet Routing Registry now
│   ├── materialize_queries.php         # CLI: pre-build each query's partition cache (NAT on/off)
│   ├── repair_tables.php               # CLI: widen the raw partition table columns
│   ├── upgrade.php                     # Background schema upgrade runner
│   └── upgrade_nat_columns.php         # CLI: add the NAT columns to older partitions
├── run_schedule.php                    # CLI scheduled-report executor
├── INFO                                # Plugin metadata (name, version, compat)
├── README.md
└── setup.php                           # Plugin install/uninstall/upgrade hooks
```

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_flowview_`: `plugin_flowview_install()`, `plugin_flowview_check_upgrade()`, `plugin_flowview_version()`.
- **New plugin-owned functions** SHOULD use the `flowview_` prefix: `flowview_config_arrays()`, `flowview_setup_table()`, `flowview_connect()`. Preserve established subsystem prefixes such as `process_fv*`, `parallel_database_*`, and `display_*` when extending those APIs.
- Match the existing prefix used by the function you are editing; do not introduce a third naming scheme.

### Database Tables
All plugin tables match `plugin_flowview%` or `parallel_database%` (see `plugin_flowview_uninstall()`, which discovers them dynamically via `information_schema.TABLES` rather than a hardcoded `DROP TABLE` list).

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
Plugin-maintained PHP files MUST include the standard GPL v2 license header used throughout this repository (see `setup.php`), crediting "The Cacti Group"; preserve the original license headers for vendored dependencies such as `Net/`.

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `js/cards.js`, `js/flowview_dashboard.js`, `js/nbar-preferences.js`, `js/nbar-report.js`, and `js/nbar-setup-guide.js` still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`). `js/cards.js` is a copy of Cacti core's shared card library (`include/js/cards.js`); keep it identical to core and make changes there.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### SQL Query Security
**ALWAYS use the `flowview_db_*` wrapper functions and prepared statements for variable values; never interpolate untrusted values into SQL. Dynamic identifiers (such as raw table names) cannot be bound, so validate or whitelist them before constructing the query.**

```php
// CORRECT
flowview_db_fetch_assoc_prepared('SELECT * FROM plugin_flowview_devices WHERE id = ?', array($id));

// WRONG - never do this
flowview_db_fetch_assoc("SELECT * FROM plugin_flowview_devices WHERE id = $id");
```

### Dedicated Database Awareness
Because flowview can point at a separate database connection, always use the `flowview_db_*`/`flowview_connect()` wrapper layer instead of core Cacti `db_*` functions for flowview's own tables — core `db_*` calls will silently target the wrong database when a dedicated flowview DB is configured.

### Input Validation
Use `get_filter_request_var()` / `get_nfilter_request_var()` for request input; never read `$_GET`/`$_POST` directly.

`get_filter_request_var()` (and its `gfrv()` shorthand) called with only the `$name` argument
(no regex/filter as the 2nd/3rd argument) already validates the value as numeric and returns it
as a **string** — it does not return an int, and it halts execution (raises an error/exits)
if the request value is not numeric. Because of this, do NOT cast its output to `(int)` when the
result is only used for string output (e.g. `print`/`echo`, string concatenation, embedding in
HTML/JS); the cast is redundant. Only cast when the value is genuinely used in an integer/numeric
context (e.g. arithmetic, strict `===` type comparisons).

## Database Operations

### Table Creation
Use `flowview_setup_table()`/`flowview_drop_table()` helpers in `setup.php` rather than ad hoc `CREATE TABLE`/`DROP TABLE` calls scattered across pages.

### Upgrade Handling
Schema upgrades run in the **background** via `cli/upgrade.php` (spawned with `exec_background()` from `plugin_flowview_check_upgrade()`), since flow tables can be very large:

```php
function plugin_flowview_check_upgrade($force = false) {
	global $config;

	$info    = plugin_flowview_version();
	$current = $info['version'];
	$old     = db_fetch_cell('SELECT version FROM plugin_config WHERE directory="flowview"');

	if ($current != $old || $force) {
		$php_binary = read_config_option('path_php_binary');
		exec_background($php_binary, '-q ' . $config['base_path'] . '/plugins/flowview/cli/upgrade.php');
		raise_message('flowview_upgrade', __('Please be advised the Flowview plugins Tables are being upgraded in the background...', 'flowview'), MESSAGE_LEVEL_INFO);
	}
}
```

## Galera/Aria Replication Compatibility Tracking

FlowView's raw flow tables use the Aria storage engine. MariaDB Galera Cluster does not fully
support replicating non-InnoDB storage engines out of the box (see
[Cacti/plugin_flowview#253](https://github.com/Cacti/plugin_flowview/issues/253)); Aria
replication is currently only reachable via the **experimental** `wsrep_mode=REPLICATE_ARIA`
option.

**Recurring check**: On any pull request opened at least one month after the previous pull
request, check the current MariaDB Galera Cluster documentation (the `wsrep_mode` system
variable and Galera known-limitations pages at https://mariadb.com/docs/galera-cluster/) for
whether Aria table replication has become officially/production supported and, if so, in which
MariaDB version(s). Update the "Current status" note below with the finding, the MariaDB
version(s) involved, and the date checked.

**Once confirmed supported** (MariaDB documentation no longer marks Aria replication under
Galera as experimental): add an application note to `README.md` stating the minimum MariaDB
version and any required configuration (e.g. `wsrep_mode=REPLICATE_ARIA`), then delete this
"Galera/Aria Replication Compatibility Tracking" section entirely — no further periodic checks
are needed once the support note lives in `README.md`.

**Current status (checked 2026-09-16)**: Still experimental. `wsrep_mode=REPLICATE_ARIA`
(introduced in MariaDB 10.6.0) allows DML updates on Aria tables to replicate, but MariaDB's own
documentation states this "is experimental and should not be relied upon in production systems."
No MariaDB version currently offers production-supported Aria replication under Galera.

## Plugin Architecture

### Plugin Hooks
Register all plugin hooks in `plugin_flowview_install()` (`setup.php`):

```php
api_plugin_register_hook('flowview', 'config_arrays',          'flowview_config_arrays',          'setup.php');
api_plugin_register_hook('flowview', 'draw_navigation_text',   'flowview_draw_navigation_text',   'setup.php');
api_plugin_register_hook('flowview', 'config_settings',        'flowview_config_settings',        'setup.php');
api_plugin_register_hook('flowview', 'poller_bottom',          'flowview_poller_bottom',          'setup.php');
api_plugin_register_hook('flowview', 'top_header_tabs',        'flowview_show_tab',               'setup.php');
api_plugin_register_hook('flowview', 'top_graph_header_tabs',  'flowview_show_tab',               'setup.php');
api_plugin_register_hook('flowview', 'page_head',              'flowview_page_head',              'setup.php');
api_plugin_register_hook('flowview', 'global_settings_update', 'flowview_global_settings_update', 'setup.php');
api_plugin_register_hook('flowview', 'graph_buttons',            'flowview_graph_button', 'setup.php');
api_plugin_register_hook('flowview', 'graph_buttons_thumbnails', 'flowview_graph_button', 'setup.php');

api_plugin_register_realm('flowview', 'flowview.php', __('NetFlow User', 'flowview'), 1);
api_plugin_register_realm('flowview', 'flowview_devices.php,flowview_schedules.php,flowview_filters.php,flowview_databases.php', __('NetFlow Admin', 'flowview'), 1);
```

### Required Configuration Before Install
`plugin_flowview_install()`/`plugin_flowview_check_config()` require either `config.php` or `config_local.php` to exist (derived from `config.php.dist`) before the database is set up; otherwise installation is blocked with `raise_message(..., MESSAGE_LEVEL_ERROR)`. To complete a normal install, customers MUST copy `config.php.dist` to `config.php` (the defaults use the Cacti database) in the plugin directory before enabling the plugin. Both files are expected on a normal install: `config.php.dist` is the shipped template, and the copied `config.php` is customer-owned configuration. `config.php` is therefore not committed to git and is listed under `whitelist` in `manifest.json` so upgrade pruning never touches it (and the manifest validator never requires it on disk).

### Flow Collector Service
`flow_collector.php` runs as a long-lived daemon (see `service/`) that decodes NetFlow v5/v9/v10 packets and writes them via the `flowview_db_*` layer; be mindful of performance (avoid per-packet queries) when touching this file.

## Best Practices

1. Use `flowview_db_*` wrappers exclusively for this plugin's tables.
2. Keep collector/decode paths (`flow_collector.php`, `process_fv5/9/10()`) allocation- and query-light; they run per-packet.
3. Route schema changes through the background upgrade runner, not inline on a web request.
4. Wrap all user-facing strings with `__('text', 'flowview')`.

## Common Pitfalls to Avoid

```php
// WRONG - core db_* on flowview tables (breaks with a dedicated flowview DB)
db_fetch_assoc('SELECT * FROM plugin_flowview_devices');

// CORRECT
flowview_db_fetch_assoc('SELECT * FROM plugin_flowview_devices');
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable.

## CI & Dependency Baselines

- Do not commit a `composer.json` or `composer.lock` in this plugin's own repo root — the shared CI workflow installs Pest/dev dependencies into Cacti's own Composer-managed vendor tree (checked out alongside the plugin). Use Cacti's `composer.json`, not a plugin-local one.
- Do not add a plugin-local `.phpstan.neon`/`phpstan.neon` or `.php-cs-fixer.php`/`.php-cs-fixer.dist.php` — lint/static-analysis steps run against Cacti's own config from the Cacti core checkout, targeting this plugin's directory. Use the Cacti version, not a plugin-local config.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- ALL user-facing strings MUST use `__()` (or `__esc()`, `__n()`, ...) with the `'flowview'` text domain.
- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds, changes, or removes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect; revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`. The plugin has no `include/cacti_version`, so keep the template's existing `Project-Id-Version` header line rather than the one `xgettext` writes.
- CI fails the integration tests (`tests/bin/check-i18n-pot.php`) when the set of translatable strings changes and `cacti.pot` does not. Renaming a label (for example a section tab) counts as a change.

## Times, Logs and Bounded Reads

- **Cacti writes its log in the system timezone.** `cacti_log()` calls `cacti_system_zone_set()` before it writes the timestamp and `cacti_browser_zone_set()` afterwards, while a web request may run in the user's browser timezone. When you parse Cacti log timestamps, or compare them with `time()`, parse them in the system zone (call `cacti_system_zone_set()`, capture `date_default_timezone_get()`, then call `cacti_browser_zone_set()`), and honour `CACTI_DATE_TIME_FORMAT` when it is defined.
- **Partition bounds are not event times.** A raw partition's name gives the hour or day it covers, not when anything happened in it. Do not show a partition boundary as the time something was found, started, or resumed. When the real time matters, record it when it happens (for example when the poller first sees it), and say plainly when it is unknown instead of substituting a boundary.
- **Say when a bounded read falls short.** When a feature reads a bounded slice for performance (the end of a log file, a `LIMIT`, the newest N rows) but presents it as a whole period ("the last day", "all templates"), detect when the slice did not cover that period and tell the user, as the Templates card does with "Showing the first N of M".

## Dashboard Cards

- The Dashboard uses Cacti's shared card API (`cards.js`, `cards.css`, `card-widgets.css`). From Cacti 1.2.32 these come from core; the plugin's copies load only on older releases. Put FlowView-specific behaviour and styling in `js/flowview_dashboard.js` and `css/dashboard.css`, which always load, not in the plugin's copies of the shared files.
- Card widths in `flowview_dashboard_card_meta()` are out of 8 columns, and `css/dashboard.css` sets `--cc-cols: 8` on the grid to match (the shared grid defaults to 4). Keep the default order so the half-width (span 4) cards pair up in full rows.
- Anything that depends on a card's rendered size (such as the `flowviewDashClipped` marker, which clips a card that really overflows after its last whole row and shows the "Show more" bar under it; the shared fade is never shown, as it washes out the rows under it) must be recomputed whenever the size can change: a card is added or refreshed, expanded or collapsed, a `<details>` in it opens or closes, or the window is resized.
- In table cards, put left-aligned (text) columns before right-aligned (numeric) ones, so a number never sits directly against the text column beside it.
- A card is rendered on every page load and by its own ajax request, so nothing slow may run when it renders. Keep anything slow to work out (anything that opens every partition, such as the sizes in `information_schema.TABLES`, a large file, or planning every Filter) behind `flowview_dashboard_cached()`: the poller works it out each run (`flowview_dashboard_cache_refresh()`) into `plugin_flowview_dashboard_cache`, and a card's refresh button works it out again. Check whether a table exists with `flowview_dashboard_has_table()`, which reads the names alone, never with the sizes. Time what you add with `flowview_dashboard_time()`, which the card's `Server-Timing` header reports.
- Links within Cacti must load through Cacti's ajax page loader, never as a whole page. Give a link Cacti's `pic` class (or another class `ajaxAnchors()` in Cacti's `include/layout.js` binds) when it is on the page as it loads; a link added later, such as in a refreshed Dashboard card, is not bound by Cacti, so follow it with `flowviewLoadPage()` (`js/flowview_nav.js`), which takes `loadUrl()` on Cacti 1.3 and `loadPage()` on 1.2.
- Adding a card: new cards are added to saved layouts once through the layout's `known` list (see `flowview_dashboard_layout()`), so a user's saved layout does not hide them.

## References

- [Cacti main repo](https://github.com/Cacti/cacti/tree/1.2.x)
- [Cacti Documentation](https://www.github.com/Cacti/documentation)
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allow_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()`
  (from Cacti core's `lib/plugins.php`) instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  Both are idempotent (safe no-ops when already applied), so the same call can run unconditionally
  from both the install AND upgrade paths.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## File manifest & upgrade pruning

The plugin ships a root `manifest.json` with three arrays: `tombstones` (files/directories older versions shipped that have since moved or been removed), `expected` (the top-level files and directories that ship today, directories written with a trailing `/`), and `whitelist` (paths holding user data that must never be touched, e.g. the customer-copied `config.php`). Keep `expected` current: CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree (it ignores `tests/`, `phpunit.xml`, `.git*`, `.md*`, and whitelisted paths). Custom customer CSS/theme files belong in `expected`, and stylesheets live in `css/` (not `themes/`). On upgrade, `flowview_prune_files()` deletes the tombstoned paths, the dev-only `tests/` tree, and the `phpunit.xml` test config, leaves `whitelist`, `.git*`, and `.md*` alone, and logs (without removing) any top-level entry the manifest does not account for. As a safety measure it refuses any tombstone that resolves outside the plugin directory (a tampered manifest.json) and logs a warning for any file or directory it cannot remove. When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.
