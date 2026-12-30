<?php

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/applications.php');

/**
 * flowview_db_connect_real - makes a connection to the database server
 * on this machine
 *
 * @param mixed $host
 * @param mixed $user
 * @param mixed $pass
 * @param mixed $db_name
 * @param mixed $db_type
 * @param string $port
 * @param int $retries
 * @param string $db_ssl
 * @param string $db_ssl_key
 * @param string $db_ssl_cert
 * @param string $db_ssl_ca
 *
 * @return mixed
 */
function flowview_db_connect_real($host, $user, $pass, $db_name, $db_type, string $port = '3306', int $retries = 20, string $db_ssl = '',
	string $db_ssl_key = '', string $db_ssl_cert = '', string $db_ssl_ca = '') {
	return db_connect_real($host, $user, $pass, $db_name, $db_type, (int) $port, $retries, (bool) $db_ssl, $db_ssl_key, $db_ssl_cert, $db_ssl_ca);
}

/**
 * flowview_db_close - closes the open connection
 *
 * @param mixed $flowview_cnn
 *
 * @return mixed
 */
function flowview_db_close(&$flowview_cnn) {
	return db_close($flowview_cnn);
}

/**
 * flowview_db_check_reconnect - check the flowview database connection.  If
 * the connection is gone, attempt to reconnect and update the global
 * flowview connection with the new one.
 *
 * @param bool $log
 *
 * @return mixed
 */
function flowview_db_check_reconnect(bool $log = true) {
	global $flowview_cnn, $config, $local_db_cnn_id, $remote_db_cnn_id;

	/**
	 * db_check_reconnect() spl_object_hash()es the handle, so a null or other
	 * non-object connection (e.g. when the shared Cacti handle it aliases is
	 * not established in a long-running service like flow-capture) must be
	 * passed as false.  Core then checks and, if needed, reconnects the
	 * default connection - and logs its "Database Connection went away"
	 * warning - instead of fatally throwing a TypeError.
	 */
	if (!is_object($flowview_cnn)) {
		$flowview_cnn = false;
	}

	$previous_cnn = $flowview_cnn;

	$result = db_check_reconnect($flowview_cnn, $log);

	/**
	 * Older Cacti releases do not hand the new connection back, and for a
	 * database other than Cacti's they return the session they cached, which
	 * is the one that went away.  So a connection that still does not answer
	 * is opened again here.
	 */
	if (is_object($flowview_cnn) && db_fetch_cell('SELECT 1', '', false, $flowview_cnn) === false) {
		$result = flowview_db_reopen($flowview_cnn);
	}

	/**
	 * When flowview is sharing the main Cacti database, $flowview_cnn is
	 * just an alias of $local_db_cnn_id/$remote_db_cnn_id set up by
	 * flowview_connect().  Propagate the reconnected handle back to
	 * whichever one it was aliasing, otherwise a subsequent call to
	 * flowview_connect() will overwrite $flowview_cnn with the stale,
	 * dead connection again.
	 */
	if ($flowview_cnn !== $previous_cnn) {
		if ($config['poller_id'] == 1 && $local_db_cnn_id === $previous_cnn) {
			$local_db_cnn_id = $flowview_cnn;
		} elseif ($remote_db_cnn_id === $previous_cnn) {
			$remote_db_cnn_id = $flowview_cnn;
		}
	}

	return $result;
}

/**
 * flowview_db_reopen - opens a connection that went away again, with the
 * details Cacti recorded when it was first opened, and replaces it.  The
 * session Cacti cached for its database is forgotten first, else that dead
 * one would be handed back again.
 *
 * @param object $cnn The connection, replaced by the new one
 *
 * @return bool Whether it was opened again
 */
function flowview_db_reopen(object &$cnn): bool {
	global $database_sessions, $database_details;

	$details = null;

	foreach ($database_details ?? [] as $det) {
		if (($det['database_conn'] ?? null) === $cnn) {
			$details = $det;

			break;
		}
	}

	if ($details === null) {
		return false;
	}

	foreach ($database_sessions ?? [] as $key => $session) {
		if ($session === $cnn) {
			unset($database_sessions[$key]);
		}
	}

	$new = db_connect_real(
		$details['database_hostname'],
		$details['database_username'],
		$details['database_password'],
		$details['database_default'],
		$details['database_type'],
		$details['database_port'],
		$details['database_retries'],
		$details['database_ssl'],
		$details['database_ssl_key'],
		$details['database_ssl_cert'],
		$details['database_ssl_ca']
	);

	if (!is_object($new)) {
		return false;
	}

	$cnn = $new;

	return true;
}

/**
 * flowview_db_ensure_connected - makes sure the FlowView and the Cacti
 * database connections still answer, and opens again one that the database
 * server dropped.  A long-running process, such as the materialization
 * runner, otherwise fails every query after the server has gone away.  The
 * FlowView connection is checked first, as reconnecting it can close Cacti's
 * default connection, which core's process registry and settings use.
 *
 * @param bool $log Whether to log a connection that went away
 *
 * @return bool Whether both connections answer
 */
function flowview_db_ensure_connected(bool $log = true): bool {
	$flowview = flowview_db_check_reconnect($log);

	$default = false;
	$cacti   = db_check_reconnect($default, $log);

	return $flowview && $cacti;
}

/**
 * During the schema upgrade a failed write must stop even a nested helper
 * (base tables, queue, raw partitions) before the version is recorded.
 * Ordinary callers and silent probes (such as ALGORITHM=INSTANT,
 * followed by a regular ALTER on failure) handle false themselves.
 *
 * @param mixed $result
 * @param bool  $required
 *
 * @return mixed
 */
function flowview_db_check_write(mixed $result, bool $required = true): mixed {
	if ($required && $result === false) {
		throw new RuntimeException('FlowView database upgrade failed, see the database log. The upgrade will run again.');
	}

	return $result;
}

/**
 * flowview_db_execute - run an sql query and do not return any output
 *
 * @param mixed $sql
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_execute($sql, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return flowview_db_check_write(db_execute($sql, $log, $flowview_cnn), $log && defined('FLOWVIEW_SCHEMA_UPGRADE'));
}

/**
 * flowview_db_execute_prepared - run an sql query and do not return any output
 *
 * @param mixed $sql
 * @param array $parms
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_execute_prepared($sql, array $parms = [], bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return flowview_db_check_write(db_execute_prepared($sql, $parms, $log, $flowview_cnn), $log && defined('FLOWVIEW_SCHEMA_UPGRADE'));
}

/**
 * flowview_db_fetch_cell - run a 'select' sql query and return the first column of the
 * first row found
 *
 * @param mixed $sql
 * @param string $col_name
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_cell($sql, string $col_name = '', bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_cell($sql, $col_name, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_cell_prepared - run a 'select' sql query and return the first column of the
 * first row found
 *
 * @param mixed $sql
 * @param array $params
 * @param string $col_name
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_cell_prepared($sql, array $params = [], string $col_name = '', bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_cell_prepared($sql, $params, $col_name, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_row - run a 'select' sql query and return the first row found
 *
 * @param mixed $sql
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_row($sql, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_row($sql, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_row_prepared - run a 'select' sql query and return the first row found
 *
 * @param mixed $sql
 * @param array $params
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_row_prepared($sql, array $params = [], bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_row_prepared($sql, $params, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_assoc - run a 'select' sql query and return all rows found
 *
 * @param mixed $sql
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_assoc($sql, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_assoc($sql, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_assoc_prepared - run a 'select' sql query and return all rows found
 *
 * @param mixed $sql
 * @param array $params
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_assoc_prepared($sql, array $params = [], bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_fetch_assoc_prepared($sql, $params, $log, $flowview_cnn);
}

/**
 * flowview_db_fetch_insert_id - get the last insert_id or auto incriment
 *
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_fetch_insert_id(mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return  db_fetch_insert_id($flowview_cnn);
}

/**
 * flowview_db_replace - replaces the data contained in a particular row
 *
 * @param mixed $table_name
 * @param mixed $array_items
 * @param mixed $keyCols
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_replace($table_name, $array_items, $keyCols, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_replace($table_name, $array_items, $keyCols, $flowview_cnn);
}

/**
 * flowview_sql_save - saves data to an sql table
 *
 * @param mixed $array_items
 * @param mixed $table_name
 * @param string $key_cols
 * @param bool $autoinc
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_sql_save($array_items, $table_name, string $key_cols = 'id', bool $autoinc = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return sql_save($array_items, $table_name, $key_cols, $autoinc, $flowview_cnn);
}

/**
 * Lists the base Flowview tables that the version upgrade alters but that do
 * not exist in the Flowview database, so cli/upgrade.php can create them
 * before altering them.
 *
 * @return array<int, string> The missing table names, empty when all exist.
 */
function flowview_upgrade_missing_tables(): array {
	$missing = [];

	foreach (['plugin_flowview_devices', 'plugin_flowview_dnscache', 'plugin_flowview_queries', 'plugin_flowview_schedules'] as $table) {
		if (!flowview_db_table_exists($table, false)) {
			$missing[] = $table;
		}
	}

	return $missing;
}

/**
 * Creates the base Flowview tables, those that cli/upgrade.php alters, when
 * they do not exist. Unlike flowview_setup_table() it neither seeds data nor
 * touches the NBAR schema marker, so the upgrade can repair a missing table
 * without side effects.
 *
 * @return void
 */
function flowview_create_base_tables(): void {
	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_dnscache` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`ip` varchar(45) NOT NULL DEFAULT '',
		`host` varchar(255) NOT NULL DEFAULT '',
		`source` varchar(40) NOT NULL DEFAULT '',
		`arin_verified` tinyint(3) unsigned NOT NULL DEFAULT 0,
		`arin_id` int(10) unsigned NOT NULL DEFAULT 0,
		`time` bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		KEY `arin_id` (`arin_id`),
		UNIQUE KEY `ip` (`ip`))
		ENGINE=InnoDB,
		COMMENT='Plugin Flowview - DNS Cache to help speed things up'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_devices` (
		id int(11) unsigned NOT NULL AUTO_INCREMENT,
		name varchar(64) NOT NULL,
		enabled char(2) NOT NULL default 'on',
		cmethod int(11) unsigned NOT NULL default '0',
		bind_address varchar(32) NOT NULL default '0.0.0.0',
		allowfrom varchar(256) NOT NULL default '0.0.0.0',
		port int(11) unsigned NOT NULL,
		protocol char(3) NOT NULL default 'UDP',
		last_updated timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
		PRIMARY KEY (id))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - List of Devices to collect flows from'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_queries` (
		id int(11) unsigned NOT NULL AUTO_INCREMENT,
		name varchar(255) NOT NULL,
		enabled char(2) NOT NULL default 'on',
		device_id int(11) unsigned NOT NULL,
		template_id int(11) NOT NULL DEFAULT '0',
		ex_addr varchar(46) NOT NULL DEFAULT '',
		timespan int(11) unsigned NOT NULL DEFAULT '0',
		startdate varchar(32) NOT NULL,
		enddate varchar(32) NOT NULL,
		tosfields varchar(32) NOT NULL,
		tcpflags varchar(32) NOT NULL,
		protocols varchar(255) DEFAULT NULL,
		sourceip varchar(255) NOT NULL,
		sourceport varchar(255) NOT NULL,
		sourceinterface varchar(64) NOT NULL,
		sourceas varchar(64) NOT NULL,
		destip varchar(255) NOT NULL,
		destport varchar(255) NOT NULL,
		destinterface varchar(64) NOT NULL,
		destas varchar(64) NOT NULL,
		postnatsourceip varchar(255) NOT NULL DEFAULT '',
		postnatsourceport varchar(255) NOT NULL DEFAULT '',
		postnatdestip varchar(255) NOT NULL DEFAULT '',
		postnatdestport varchar(255) NOT NULL DEFAULT '',
		applications varchar(255) NOT NULL DEFAULT '',
		statistics int(3) unsigned NOT NULL,
		printed int(3) unsigned NOT NULL,
		includeif int(2) unsigned NOT NULL,
		sortfield varchar(15) NOT NULL DEFAULT 'bytes',
		cutofflines varchar(8) NOT NULL,
		cutoffoctets varchar(8) NOT NULL,
		resolve varchar(2) NOT NULL,
		graph_type varchar(10) NOT NULL default 'bar',
		graph_height int unsigned NOT NULL default '400',
		panel_table char(2) NOT NULL default 'on',
		panel_bytes char(2) NOT NULL default 'on',
		panel_packets char(2) NOT NULL default 'on',
		panel_flows char(2) NOT NULL default 'on',
		usenat char(2) NOT NULL default '',
		PRIMARY KEY (`id`))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - List of Saved Flow Queries'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_schedules` (
		id int(11) unsigned NOT NULL AUTO_INCREMENT,
		title varchar(128) NOT NULL default '',
		enabled varchar(3) NOT NULL default 'on',
		sendinterval bigint(20) unsigned NOT NULL,
		timeout int(10) unsigned not null default 60,
		lastsent bigint(20) unsigned NOT NULL default 0,
		start timestamp NOT NULL default '0000-00-00',
		notification_list int(10) unsigned not null default 0,
		email text NOT NULL,
		format_file varchar(128) default '',
		query_id int(11) unsigned NOT NULL,
		PRIMARY KEY (`id`),
		INDEX query_id (query_id))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - Scheduling for running and emails of saved queries'");
}

/**
 * flowview_db_table_exists - checks whether a table exists
 *
 * @param mixed $table
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_table_exists($table, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	$matched = preg_match('/^(?:`?(?<database>[A-Za-z0-9_]+)`?\.)?`?(?<table>[A-Za-z0-9_]+)`?$/D', $table, $matches);
	if ($matched === 1) {
		$table_pattern = addcslashes($matches['table'], '\\%_');
		$sql = 'SHOW TABLES LIKE \'' . $table_pattern . '\'';

		return (db_fetch_cell($sql, '', $log, $flowview_cnn) ? true : false);
	}
	return false;
}

/**
 * flowview_db_table_create - creates a database table if it does not already exist
 *
 * @param mixed $table
 * @param mixed $data
 * @param $cnn_id
 *
 * @return void
 */
function flowview_db_table_create($table, $data, mixed $cnn_id = false): void {
	$flowview_cnn = flowview_get_connection($cnn_id);

	$result = flowview_db_fetch_assoc('SHOW TABLES') ?: [];
	$tables = [];
	foreach($result as $index => $arr) {
		foreach ($arr as $t) {
			$tables[] = $t;
		}
	}

	if (!in_array($table, $tables)) {
		$c = 0;
		$sql = 'CREATE TABLE IF NOT EXISTS `' . $table . "` (\n";

		foreach ($data['columns'] as $column) {
			if (isset($column['name'])) {
				if ($c > 0) {
					$sql .= ",\n";
				}

				$sql .= '`' . $column['name'] . '`';

				if (isset($column['type'])) {
					$sql .= ' ' . $column['type'];
				}

				if (isset($column['unsigned'])) {
					$sql .= ' unsigned';
				}

				if (isset($column['NULL']) && $column['NULL'] == false) {
					$sql .= ' NOT NULL';
				}

				if (isset($column['NULL']) && $column['NULL'] == true && !isset($column['default'])) {
					$sql .= ' default NULL';
				}

				if (isset($column['default'])) {
					if (strtolower($column['type']) == 'timestamp' && $column['default'] === 'CURRENT_TIMESTAMP') {
						$sql .= ' default CURRENT_TIMESTAMP';
					} else {
						$sql .= ' default ' . (is_numeric($column['default']) ? $column['default'] : "'" . $column['default'] . "'");
					}
				}

				if (isset($column['auto_increment'])) {
					$sql .= ' auto_increment';
				}

				$c++;
			}
		}

		if (isset($data['primary'])) {
			$sql .= ",\n PRIMARY KEY (`" . $data['primary'] . '`)';
		}

		if (isset($data['keys']) && cacti_sizeof($data['keys'])) {
			foreach ($data['keys'] as $key) {
				if (isset($key['name'])) {
					$sql .= ",\n INDEX `" . $key['name'] . '` (' . db_format_index_create($key['columns']) . ')';
				}
			}
		}

		if (isset($data['unique_keys'])) {
			foreach ($data['unique_keys'] as $key) {
				if (isset($key['name'])) {
					$sql .= ",\n UNIQUE INDEX `" . $key['name'] . '` (' . db_format_index_create($key['columns']) . ')';
				}
			}
		}

		$sql .= ') ENGINE = ' . $data['type'];

		if (isset($data['charset'])) {
			$sql .= ' DEFAULT CHARSET = ' . $data['charset'];
		}

		if (isset($data['row_format']) && strtolower(db_get_global_variable('innodb_file_format')) == 'barracuda') {
			$sql .= ' ROW_FORMAT = ' . $data['row_format'];
		}

		if (isset($data['comment'])) {
			$sql .= " COMMENT = '" . $data['comment'] . "'";
		}

		if (flowview_db_execute($sql)) {
			db_execute_prepared("REPLACE INTO plugin_db_changes
				(plugin, `table`, `column`, `method`)
				VALUES (?, ?, '', 'create')",
				['flowview', $table]);

			if (isset($data['collate'])) {
				flowview_db_execute("ALTER TABLE `$table` COLLATE = " . $data['collate']);
			}
		}
	}
}

/**
 * flowview_db_column_exists - checks whether a column exists
 *
 * The answer can change between calls, as another process may alter the table.
 *
 * @phpstan-impure
 *
 * @param mixed $table
 * @param mixed $column
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_column_exists($table, $column, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_column_exists($table, $column, $log, $flowview_cnn);
}

/**
 * flowview_db_column_exists_now - whether a column exists, read from the
 * server every time.  Cacti keeps the answer of flowview_db_column_exists()
 * for the life of the process, so a column that an ALTER of this process or
 * of another one added since would still look missing.
 *
 * @param string $table
 * @param string $column
 * @param mixed  $cnn_id
 *
 * @return bool
 */
function flowview_db_column_exists_now(string $table, string $column, mixed $cnn_id = false): bool {
	return (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND COLUMN_NAME = ?',
		[$table, $column], '', false, $cnn_id) > 0;
}

/**
 * flowview_db_add_column - adds a column to a table if it does not already exist
 *
 * @param mixed $table
 * @param mixed $column
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_add_column($table, $column, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_add_column($table, $column, $log, $flowview_cnn);
}

/**
 * flowview_db_affected_rows - return the number of rows affected by the last transaction
 * or false on error
 *
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_affected_rows(mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_affected_rows($flowview_cnn);
}

/**
 * flowview_db_index_exists - checks whether an index exists
 *
 * @param mixed $table
 * @param mixed $index
 * @param bool $log
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_index_exists($table, $index, bool $log = true, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

	return db_index_exists($table, $index, $log, $flowview_cnn);
}

/**
 * flowview_get_connection - resolves the database connection to use for a
 * flowview_db_* call, falling back to this plugin's default connection
 * when no explicit connection id is given
 * the plugin's default connection
 *
 * @param mixed $cnn_id
 *
 * @return mixed
 */
function flowview_get_connection($cnn_id) {
	global $flowview_cnn;

	if ($cnn_id === false) {
		return $flowview_cnn;
	} else {
		return $cnn_id;
	}
}

/**
 * flowview_db_get_table_column_types - returns all the types for each column of a table
 *
 * @param mixed $table
 * @param $cnn_id
 *
 * @return mixed
 */
function flowview_db_get_table_column_types($table, mixed $cnn_id = false) {
	$flowview_cnn = flowview_get_connection($cnn_id);

    $columns = db_fetch_assoc("SHOW COLUMNS FROM $table", false, $flowview_cnn);
    $cols    = [];
    if (is_array($columns) && cacti_sizeof($columns)) {
        foreach($columns as $col) {
            $cols[$col['Field']] = ['type' => $col['Type'], 'null' => $col['Null'], 'default' => $col['Default'], 'extra' => $col['Extra']];
        }
    }

    return $cols;
}

/**
 * flowview_db_create_nbar_tables - creates the Cisco Apps (NBAR) tables if they do not already exist
 *
 * The application dictionary, the hourly and daily summaries, the daily coverage
 * checkpoints and the observation date backfill checkpoints.  The daily summary
 * tables store the start of the day in their hour column.  There is no separate
 * copy of the flows: the summaries are materialised from the app_id column of the
 * raw flow partitions, and app_id is the id in plugin_flowview_applications.
 * Every table is checked after it is created, so a failure is reported instead
 * of surfacing later as a missing table.
 *
 * @return bool true when every table exists
 */
function flowview_db_create_nbar_tables(): bool {
	flowview_app_create_tables();

	$tables = [
		'plugin_flowview_applications' => '',
		'plugin_flowview_nbar_hours' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_hours` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`revision` bigint(20) unsigned NOT NULL DEFAULT 0,
			`built` bigint(20) DEFAULT -1,
			`connection_built` bigint(20) DEFAULT -1,
			PRIMARY KEY (`listener_id`,`hour`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR hourly summary build state per capture'",

		'plugin_flowview_nbar_apps' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_apps` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`family` tinyint(3) unsigned NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`family`,`router`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR hourly traffic per application'",

		'plugin_flowview_nbar_pairs' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_pairs` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`src` varbinary(16) NOT NULL,
			`dst` varbinary(16) NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`src`,`dst`,`router`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR hourly traffic per application and endpoint pair'",

		'plugin_flowview_nbar_connections' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_connections` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`src` varbinary(16) NOT NULL,
			`dst` varbinary(16) NOT NULL,
			`sport` smallint(5) unsigned NOT NULL,
			`dport` smallint(5) unsigned NOT NULL,
			`protocol` tinyint(3) unsigned NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`src`,`dst`,`sport`,`dport`,`protocol`,`router`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR hourly traffic per application connection'",

		'plugin_flowview_nbar_daily_apps' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_daily_apps` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`family` tinyint(3) unsigned NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`family`,`router`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR daily traffic per application'",

		'plugin_flowview_nbar_daily_pairs' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_daily_pairs` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`src` varbinary(16) NOT NULL,
			`dst` varbinary(16) NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`src`,`dst`,`router`),
			KEY `hour` (`hour`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR daily traffic per application and endpoint pair'",

		'plugin_flowview_nbar_daily_connections' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_daily_connections` (
			`listener_id` int(10) unsigned NOT NULL,
			`hour` int(10) unsigned NOT NULL,
			`app_id` int(10) unsigned NOT NULL,
			`src` varbinary(16) NOT NULL,
			`dst` varbinary(16) NOT NULL,
			`sport` smallint(5) unsigned NOT NULL,
			`dport` smallint(5) unsigned NOT NULL,
			`protocol` tinyint(3) unsigned NOT NULL,
			`bytes` bigint(20) unsigned NOT NULL,
			`packets` bigint(20) unsigned NOT NULL,
			`flows` bigint(20) unsigned NOT NULL,
			`first_seen` int(10) unsigned DEFAULT NULL,
			`last_seen` int(10) unsigned DEFAULT NULL,
			`router` varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (`listener_id`,`hour`,`app_id`,`src`,`dst`,`sport`,`dport`,`protocol`,`router`),
			KEY `hour` (`hour`),
			KEY `capture_day_bytes` (`listener_id`,`hour`,`bytes`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR daily traffic per application connection'",

		'plugin_flowview_nbar_days' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_days` (
			`listener_id` int(10) unsigned NOT NULL,
			`day` int(10) unsigned NOT NULL,
			`covered_to` int(10) unsigned NOT NULL,
			`revision` decimal(30,0) NOT NULL,
			`timezone` varchar(64) CHARACTER SET ascii NOT NULL,
			`updated` int(10) unsigned NOT NULL,
			PRIMARY KEY (`listener_id`,`day`),
			KEY `day` (`day`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR daily summary coverage checkpoints'",

		'plugin_flowview_nbar_seen_upgrade' => "CREATE TABLE IF NOT EXISTS `plugin_flowview_nbar_seen_upgrade` (
			`kind` tinyint(3) unsigned NOT NULL,
			`listener_id` int(10) unsigned NOT NULL,
			`period` int(10) unsigned NOT NULL,
			`done` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`phase` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`app_cursor` varchar(32) DEFAULT NULL,
			PRIMARY KEY (`kind`,`listener_id`,`period`),
			KEY `pending` (`done`,`kind`,`period`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - NBAR observation date backfill checkpoints'",
	];

	foreach ($tables as $table => $sql) {
		if ($sql !== '') {
			flowview_db_execute($sql);
		}

		if (flowview_db_fetch_cell("SHOW TABLES LIKE '$table'") !== $table) {
			return false;
		}
	}

	return true;
}

/**
 * flowview_filter_enabled_sql - The condition that keeps the enabled Filters
 * and, when given, the Filter a page already uses, so it can still be shown.
 * Empty until the background upgrade has added the enabled column, when every
 * Filter counts as enabled.
 *
 * @param string $alias   The table alias of plugin_flowview_queries, if any
 * @param int    $keep_id A Filter to keep even when it is disabled
 *
 * @return string
 */
function flowview_filter_enabled_sql(string $alias = '', int $keep_id = 0): string {
	if (!flowview_db_column_exists('plugin_flowview_queries', 'enabled', false)) {
		return '';
	}

	$prefix = $alias != '' ? $alias . '.' : '';
	$sql    = $prefix . "enabled = 'on'";

	if ($keep_id > 0) {
		$sql = '(' . $sql . ' OR ' . $prefix . 'id = ' . $keep_id . ')';
	}

	return $sql;
}

/**
 * flowview_get_filter_choices - The Filters to offer in a Filter select: the
 * enabled ones, by name, and the one given, labelled as disabled when it is.
 *
 * @param int $keep_id The Filter the page already uses
 *
 * @return array<int, string> Filter names keyed by id
 */
function flowview_get_filter_choices(int $keep_id = 0): array {
	$where = flowview_filter_enabled_sql('', $keep_id);

	$filters = flowview_db_fetch_assoc('SELECT id, name' . ($where != '' ? ', enabled' : '') . '
		FROM plugin_flowview_queries' .
		($where != '' ? ' WHERE ' . $where : '') . '
		ORDER BY name') ?: [];

	$choices = [];

	foreach ($filters as $filter) {
		if (isset($filter['enabled']) && $filter['enabled'] != 'on') {
			$choices[$filter['id']] = __('%s (Disabled)', $filter['name'], 'flowview');
		} else {
			$choices[$filter['id']] = $filter['name'];
		}
	}

	return $choices;
}
/**
 * flowview_filter_is_enabled - Whether a Filter is enabled.  Every Filter is
 * until the background upgrade has added the enabled column.
 *
 * @param int $id The Filter
 *
 * @return bool
 */
function flowview_filter_is_enabled(int $id): bool {
	$enabled = flowview_filter_enabled_sql();

	if ($enabled == '') {
		return true;
	}

	return (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_flowview_queries
		WHERE id = ?
		AND ' . $enabled,
		[$id]) > 0;
}