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

require_once(__DIR__ . '/gexport_security.php');

/**
 * Computes an export configuration's next scheduled run time, based on
 * its timing mode (periodic/hourly/daily) and configured skip interval/
 * time-of-day. Called from gexport.php's form_save() when a schedule is
 * saved, and from graph_export() when a due export is detected, to
 * schedule its next run before executing it via run_export().
 *
 * @param array $export     The graph_exports row (or submitted form
 *                          values) describing the export's timing
 *                          configuration.
 * @param int   $start_time The reference Unix timestamp to compute the
 *                          next run relative to; defaults to the current
 *                          time when 0.
 *
 * @return string The computed next start time, formatted
 *                'Y-m-d H:i:s'/'Y-m-d H:i:00'.
 */
function gexport_calc_next_start($export, $start_time = 0) {
	if ($start_time == 0) {
		$start_time = time();
	}

	$poller_interval = read_config_option('poller_interval');

	// Fallback for an unrecognized/'disabled' export_timing value (the
	// graph_exports.export_timing column's own DB default). Push this
	// far into the future rather than "now", so an enabled row with an
	// invalid/disabled schedule is treated as never-due instead of
	// running on every subsequent poller cycle.
	$next_start = date('Y-m-d H:i:s', $start_time + (86400 * 365 * 100));

	if ($export['export_timing'] == 'periodic') {
		$now        = date('Y-m-d H:i:00', time());
		$next_run   = (int) strtotime($now) + $export['export_skip'] * $poller_interval;
		$next_start = date('Y-m-d H:i:s', $next_run);
	} else {
		switch($export['export_timing']) {
			case 'hourly':
				$next_start = date('Y-m-d H:' . $export['export_hourly'] . ':00', $start_time);
				$now_time   = (int) strtotime(date('Y-m-d H:i:00', $start_time));
				$next_run   = (int) strtotime($next_start);

				if ($next_run <= $now_time) {
					$next_run += 3600;
				}

				$next_start = date('Y-m-d H:i:00', $next_run);

				break;
			case 'daily':
				$next_start = date('Y-m-d ' . $export['export_daily'] . ':00', $start_time);
				$now_time   = (int) strtotime(date('Y-m-d H:i:00', $start_time));
				$next_run   = (int) strtotime($next_start);

				if ($next_run <= $now_time) {
					$next_run += 86400;
				}

				$next_start = date('Y-m-d H:i:00', $next_run);

				break;
		}
	}

	return $next_start;
}

/**
 * A function that determines, for each export definition, if it's time
 * to run or not. This function is currently single threaded and some
 * thought should be given to making multi-threaded. Called from
 * poller_export.php's main flow (or, for a single export, via the
 * '--id' CLI argument) once per poller cycle to check every enabled
 * export definition and start any that are due.
 *
 * @arg $id    - the id of the export to check, '0' for all export definitions.
 * @arg $force - force the export to run no regardless of it's timing settings.
 *
 * @param int  $id    The graph_exports.id to check, or 0 for every
 *                    enabled export definition; defaults to 0.
 * @param bool $force Whether to run regardless of scheduled timing;
 *                    defaults to false.
 *
 * @return void
 *
 * @global bool  $debug Reserved/declared for parity with other export
 *                       functions; not used directly here.
 * @global float $start Set to the run's start time (from microtime(true)),
 *                       used to compute and log overall run duration.
 */
function graph_export($id = 0, $force = false) {
	global $debug, $start;

	// take time to log performance data
	$start           = microtime(true);
	$start_time      = time();
	$poller_interval = read_config_option('poller_interval');
	$runnow          = false;
	$sql_where       = '';
	$started_exports = 0;
	$total_exported  = 0;

	if ($force) {
		export_debug('This is a forced run');
	}

	// force run
	if ($id > 0) {
		$sql_where = ' AND id=' . $id;
	}

	$exports = db_fetch_assoc('SELECT *
		FROM graph_exports
		WHERE enabled="on"' . $sql_where);

	if (cacti_sizeof($exports)) {
		foreach ($exports as $export) {
			export_debug("Checking export '" . $export['name'] . "' to determine if it's time to run.");

			// insert poller stats into the settings table
			db_execute_prepared('UPDATE graph_exports
				SET last_checked = NOW()
				WHERE id = ?',
				[$export['id']]);

			$runnow = false;

			if (!$force) {
				if (strtotime($export['next_start']) < $start_time) {
					$runnow     = true;
					$next_start = gexport_calc_next_start($export);

					db_execute_prepared('UPDATE graph_exports
						SET next_start = ? WHERE id = ?',
						[$next_start, $export['id']]);
				}
			} else {
				$runnow = true;
			}

			if ($runnow) {
				$started_exports++;
				export_debug('Running Export for id ' . $export['id']);
				$total_exported += run_export($export);
			}
		}
	}

	$end = microtime(true);

	$export_stats = sprintf('Time:%01.2f Exports:%s Exported:%s', $end - $start, cacti_sizeof($exports), $started_exports);

	cacti_log('MASTER STATS: ' . $export_stats, true, 'EXPORT');

	// Cacti's ss_export() script server function, used by the Export
	// statistics template, reads this combined value.
	if ($started_exports > 0) {
		db_execute_prepared("REPLACE INTO settings (name, value) VALUES ('stats_export', ?)",
			[sprintf('ExportDuration:%01.2f TotalGraphsExported:%d', $end - $start, $total_exported)]);
	}
}

/**
 * A function the pre-processes the export structure and then executes
 * the required functions to export graphs, html and config, to sanitize
 * directories, and transfer data to the remote host(s). Dispatches to
 * the type-specific exporter/transfer functions based on the export's
 * configured 'export_type' (local, sftp, ftp, ftp_nc, rsync, scp).
 * Called from graph_export() for each export definition that is due to
 * run.
 *
 * @arg $export   - the export item structure.
 *
 * @param array $export Reference to the graph_exports row describing the
 *                      export to run; its export_pid/status/last_started
 *                      fields are updated as a side effect.
 *
 * @return int The number of graphs exported, or 0 when a previous run of
 *             the same export is still active or its export directory
 *             is refused by gexport_check_export_path().
 *
 * @global string $export_path Set to the resolved local/temp export
 *                             directory for the current export, for
 *                             other functions in this file to read.
 */
function run_export(&$export) {
	global $export_path;

	$exported = 0;
	$problem  = gexport_export_config_problem($export);

	if ($problem !== '') {
		gexport_record_failure($export, $problem);

		return 0;
	}

	if (!empty($export['export_pid'])) {
		export_warn('Previous run of the following Graph Export ended in an unclean state Export:' . $export['name']);

		if (posix_kill($export['export_pid'], 0) !== false) {
			export_warn('Can not start the following Graph Export:' . $export['name'] . ' is still running');

			return 0;
		}
	}

	/*
	 * Resolve and check the export directory before anything is created,
	 * copied or deleted, so every later step works on the checked path.
	 */
	$directory = gexport_export_directory($export);
	$checked   = gexport_check_export_path($directory);
	$problem   = $checked['problem'];

	$stExportDir = $checked['path'];

	if ($problem === '' && $export['export_type'] != 'local') {
		gexport_remove_stale_staging(gexport_canonical_path(dirname($directory)), basename($directory));

		$staging = gexport_create_staging_directory(gexport_canonical_path(dirname($directory)), basename($directory));
		$problem = $staging['problem'];

		// rsync -a and scp -p copy the mode of the directory they send to the
		// remote export directory, so the site is built in a subdirectory with
		// the usual mode; the private staging directory around it is not sent.
		$stExportDir = $staging['path'] . DIRECTORY_SEPARATOR . 'site';

		// also removed if a transfer stops the run with export_fatal()
		register_shutdown_function('delTree', $staging['path']);
	}

	if ($problem !== '') {
		gexport_record_failure($export, $problem);

		return 0;
	}

	db_execute_prepared('UPDATE graph_exports
		SET export_pid = ?, status = 1, last_started=NOW()
		WHERE id = ?',
		[getmypid(), $export['id']]);

	switch ($export['export_type']) {
		case 'local':
			export_debug("Export Type is 'local'");

			$export_path = $stExportDir;

			$exported = exporter($export, $export_path);

			break;
		case 'sftp':
			export_debug("Export Type is 'sftp_php'");

			if (!function_exists('ftp_ssl_connect')) {
				export_fatal($export, 'Secure FTP Function does not exist.  Export can not continue.');
			}
		case 'ftp':
			export_debug("Export Type is 'ftp'");

			$exported = exporter($export, $stExportDir);

			export_pre_ftp_upload($export);

			export_log('Using PHP built-in FTP functions.');
			export_ftp_php_execute($export, $stExportDir);
			export_post_ftp_upload($export, $stExportDir);

			break;
		case 'ftp_nc':
			export_debug("Export Type is 'ftp_nc'");

			if (strstr(PHP_OS, 'WIN')) {
				export_fatal($export, 'ncftpput only available in unix environment!  Export can not continue.');
			}

			$exported = exporter($export, $stExportDir);

			export_pre_ftp_upload($export);

			export_log('Using ncftpput.');
			$problem = export_ftp_ncftpput_execute($stExportDir);
			export_post_ftp_upload($export, $stExportDir);

			break;
		case 'rsync':
			export_debug("Export Type is 'rsync'");

			$exported = exporter($export, $stExportDir);

			export_rsync_execute($export, $stExportDir);

			break;
		case 'scp':
			export_debug("Export Type is 'scp'");

			$exported = exporter($export, $stExportDir);

			export_scp_execute($export, $stExportDir);

			break;
		default:
			export_fatal($export, 'Export method not specified. Exporting can not continue.  Please set method properly in Cacti configuration.');
	}

	db_execute_prepared('UPDATE graph_exports SET export_pid = 0 WHERE id = ?', [$export['id']]);

	if ($export['export_type'] != 'local') {
		delTree($staging['path']);
	}

	config_export_stats($export, $exported);

	// a failed transfer is recorded after the run statistics, which mark the run as finished
	if ($problem !== '') {
		gexport_record_failure($export, $problem);
	}

	return $exported;
}

/**
 * Logs why an export did not run or did not finish, and records it as the
 * export's last error with the error status shown in the Graph Exports
 * console. Called from run_export().
 *
 * @param array  $export  The graph_exports row.
 * @param string $problem Why the export failed.
 *
 * @return void
 */
function gexport_record_failure(array $export, string $problem): void {
	export_recordlog('ERROR: Graph Export ' . $export['id'] . ' failed. ' . $problem, POLLER_VERBOSITY_NONE);

	db_execute_prepared('UPDATE graph_exports
		SET last_error = ?, last_errored = NOW(), status = 2
		WHERE id = ?',
		[$problem, $export['id']]);
}

/**
 * Transfers the exported files in the temporary export directory to a
 * remote host via rsync, honoring an optional SSH private key and port,
 * and optionally pruning empty/deleted directories on the destination.
 * Calls export_fatal() (which exits) on validation or transfer failure.
 * Called from run_export() for exports of type 'rsync'.
 *
 * @param array  $export      Reference to the graph_exports row; used
 *                            for its rsync/SSH connection settings.
 * @param string $stExportDir The local temp directory whose contents are
 *                            rsync'd to the remote host.
 *
 * @return void
 */
function export_rsync_execute(&$export, $stExportDir) {
	// @codeCoverageIgnoreStart
	// Runs the transfer; the checks and the command line are built and tested separately.
	$problem = gexport_ssh_transfer_problem($export, 'SSH');

	if ($problem !== '') {
		export_fatal($export, $problem);
	}

	$output = [];
	$retvar = 0;

	exec(gexport_rsync_command($export, $stExportDir), $output, $retvar);

	if ($retvar != 0) {
		$retvar_message = export_rsync_get_message($retvar);
		export_note('RSYNC OUTPUT: \'' . trim(implode(',',$output)) . '\'');
		export_fatal($export, "RSYNC FAILED! Return Code was '$retvar' with message '" . $retvar_message . "'");
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Reports why an rsync or scp transfer can not start, or '' when it can: the
 * private key must exist and be readable, the host must resolve and the port
 * must be numeric. Called from export_rsync_execute() and export_scp_execute().
 *
 * @param array<string, mixed> $export The graph_exports row.
 * @param string               $label  'SSH' or 'SCP', used in the port message.
 *
 * @return string The problem, or '' when the transfer can start.
 */
function gexport_ssh_transfer_problem(array $export, string $label): string {
	$key  = (string) $export['export_private_key_path'];
	$host = (string) $export['export_host'];
	$port = (string) $export['export_port'];

	if ($key != '' && !file_exists($key)) {
		return 'ssh Private Key file does not exist.';
	}

	if ($key != '' && !is_readable($key)) {
		return 'ssh Private Key file is not readable.';
	}

	if (preg_match('~^(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)(\.(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)){3}$~', $host) != 1 && gethostbyname($host) == $host) {
		return "Hostname '" . $host . "' can not be resolved to an IP Address.";
	}

	if ($port != '' && !is_numeric($port)) {
		return $label . " port '" . $port . "' must be numeric.";
	}

	return '';
}

/**
 * Returns the user@host:directory destination for an rsync or scp transfer.
 *
 * @param array<string, mixed> $export The graph_exports row.
 *
 * @return string The remote target.
 */
function gexport_remote_target(array $export): string {
	return ($export['export_user'] != '' ? $export['export_user'] . '@' : '') . $export['export_host'] . ':' . $export['export_directory'];
}

/**
 * Builds the rsync command line for an export. export_args is one of the
 * fixed choices in gexport_export_args_choices() and holds several options,
 * so it is not quoted; every other value is quoted, and '--' ends the options
 * so no source or target can be read as one.
 *
 * @param array<string, mixed> $export The graph_exports row.
 * @param string               $source The local directory to send.
 *
 * @return string The shell command, with stderr merged into stdout.
 */
function gexport_rsync_command(array $export, string $source): string {
	$ssh = [];

	if ($export['export_private_key_path'] != '') {
		$ssh[] = '-i ' . cacti_escapeshellarg((string) $export['export_private_key_path']);
	}

	if ($export['export_port'] != '') {
		$ssh[] = '-p ' . cacti_escapeshellarg((string) $export['export_port']);
	}

	$shell = cacti_sizeof($ssh) ? ' -e ' . cacti_escapeshellarg('ssh ' . implode(' ', $ssh)) : '';
	$prune = $export['export_sanitize_remote'] == 'on' ? ' --delete-delay --prune-empty-dirs' : '';

	return 'rsync -q ' . $export['export_args'] . $prune . $shell . ' -- ' .
		cacti_escapeshellarg($source . '/.') . ' ' .
		cacti_escapeshellarg(gexport_remote_target($export)) . ' 2>&1';
}

/**
 * Builds the scp command line for an export, quoting every value except the
 * fixed export_args choice and ending the options with '--'.
 *
 * @param array<string, mixed> $export The graph_exports row.
 * @param string               $source The local directory to send.
 *
 * @return string The shell command, with stderr merged into stdout.
 */
function gexport_scp_command(array $export, string $source): string {
	$key  = $export['export_private_key_path'] != '' ? ' -i ' . cacti_escapeshellarg((string) $export['export_private_key_path']) : '';
	$port = $export['export_port'] != '' ? ' -P ' . cacti_escapeshellarg((string) $export['export_port']) : '';

	return 'scp ' . $export['export_args'] . $key . $port . ' -- ' .
		cacti_escapeshellarg($source . '/.') . ' ' .
		cacti_escapeshellarg(gexport_remote_target($export)) . ' 2>&1';
}

/**
 * Translates an rsync process exit code into a human-readable message.
 * Called from export_rsync_execute() (and, atypically, reused by
 * export_scp_execute()) when a transfer fails, to describe the failure
 * in the fatal error message.
 *
 * @param int $error_code The rsync process's exit code.
 *
 * @return string The corresponding human-readable error description, or
 *                a generic 'Unknown error' message with the code
 *                appended.
 */
function export_rsync_get_message($error_code) {
	return match ($error_code) {
		0 => __('Success','gexport'),
		1 => __('Syntax or usage error','gexport'),
		2 => __('Protocol incompatibility','gexport'),
		3 => __('Errors selecting input/output files, dirs','gexport'),
		4 => __('Requested action not supported: an attempt was made to manipulate 64-bit files on a platform that cannot support them; or an option was specified that is supported by the client and not by the server.','gexport'),
		5 => __('Error starting client-server protocol','gexport'),
		6 => __('Daemon unable to append to log-file','gexport'),
		10 => __('Error in socket I/O','gexport'),
		11 => __('Error in file I/O','gexport'),
		12 => __('Error in rsync protocol data stream','gexport'),
		13 => __('Errors with program diagnostics','gexport'),
		14 => __('Error in IPC code','gexport'),
		20 => __('Received SIGUSR1 or SIGINT','gexport'),
		21 => __('Some error returned by waitpid()','gexport'),
		22 => __('Error allocating core memory buffers','gexport'),
		23 => __('Partial transfer due to error','gexport'),
		24 => __('Partial transfer due to vanished source files','gexport'),
		25 => __('The --max-delete limit stopped deletions','gexport'),
		30 => __('Timeout in data send/receive','gexport'),
		35 => __('Timeout waiting for daemon connection','gexport'),
		default => __('Unknown error ','gexport') . $error_code,
	};
}

/**
 * Transfers the exported files in the temporary export directory to a
 * remote host via scp, honoring an optional SSH private key and port.
 * Calls export_fatal() (which exits) on validation or transfer failure.
 * Called from run_export() for exports of type 'scp'.
 *
 * @param array  $export      Reference to the graph_exports row; used
 *                            for its scp/SSH connection settings.
 * @param string $stExportDir The local temp directory whose contents are
 *                            copied to the remote host.
 *
 * @return void
 */
function export_scp_execute(&$export, $stExportDir) {
	// @codeCoverageIgnoreStart
	// Runs the transfer; the checks and the command line are built and tested separately.
	$problem = gexport_ssh_transfer_problem($export, 'SCP');

	if ($problem !== '') {
		export_fatal($export, $problem);
	}

	$output = [];
	$retvar = 0;

	exec(gexport_scp_command($export, $stExportDir), $output, $retvar);
	// @codeCoverageIgnoreEnd

	if ($retvar != 0) {
		$retvar_message = export_scp_get_message($retvar);
		export_note('SCP OUTPUT: \'' . trim(implode(',',$output)) . '\'');
		export_fatal($export, "SCP FAILED! Return Code was '$retvar' with message '" . $retvar_message . "'");
	}
}

/**
 * Translates an scp process exit code into a human-readable message.
 * Called from export_scp_execute() when a transfer fails, to describe
 * the failure in the fatal error message.
 *
 * @param int $error_code The scp process's exit code.
 *
 * @return string The corresponding human-readable error description, or
 *                a generic 'Unknown error' message with the code
 *                appended.
 */
function export_scp_get_message($error_code) {
	return match ($error_code) {
		0 => __('Operation was successful', 'gexport'),
		1 => __('General error in file copy', 'gexport'),
		2 => __('Destination is not directory, but it should be', 'gexport'),
		3 => __('Maximum symlink level exceeded', 'gexport'),
		4 => __('Connecting to host failed.', 'gexport'),
		5 => __('Connection broken', 'gexport'),
		6 => __('File does not exist', 'gexport'),
		7 => __('No permission to access file.', 'gexport'),
		8 => __('General error in sftp protocol', 'gexport'),
		9 => __('File transfer protocol mismatch', 'gexport'),
		10 => __('No file matches a given criteria', 'gexport'),
		65 => __('Host not allowed to connect', 'gexport'),
		66 => __('General error in ssh protocol', 'gexport'),
		67 => __('Key exchange failed', 'gexport'),
		68 => __('Reserved', 'gexport'),
		69 => __('MAC error', 'gexport'),
		70 => __('Compression error', 'gexport'),
		71 => __('Service not available', 'gexport'),
		72 => __('Protocol version not supported', 'gexport'),
		73 => __('Host key not verifiable', 'gexport'),
		74 => __('Connection failed', 'gexport'),
		75 => __('Disconnected by application', 'gexport'),
		76 => __('Too many connections', 'gexport'),
		77 => __('Authentication cancelled by user', 'gexport'),
		78 => __('No more authentication methods available', 'gexport'),
		79 => __('Invalid user name', 'gexport'),
		default => __('Unknown error ', 'gexport') . $error_code,
	};
}
/**
 * A wrapper function that reduces clutter in the run_export function.
 * Creates the export directory structure and generates the exported
 * graph images/HTML/config for a single export definition. Called from
 * run_export() for every export type, before any remote transfer step.
 *
 * @arg $export      - the export item structure.
 * @arg $export_path - the location to storage export output.
 *
 * @param array  $export      Reference to the graph_exports row
 *                            describing the export to generate.
 * @param string $export_path The local (or temp) directory to write the
 *                            exported graphs/HTML/config into.
 *
 * @return int The number of graphs exported.
 *
 * @global array $config Cacti global configuration array; used to
 *                       resolve the base install path.
 */
function exporter(&$export, $export_path) {
	global $config;

	$root_path = $config['base_path'];

	$exported = 0;

	create_export_directory_structure($export, $root_path, $export_path);

	$exported = export_graphs($export, $export_path);
	tree_site_export($export, $export_path);

	return $exported;
}

/**
 * A function to export stats to the Cacti system for information and
 * possible graphing. It uses a global variable to get the start time of
 * the export process. Called from run_export() after an export
 * definition finishes (successfully or not), to record run duration and
 * counts.
 *
 * @arg $export   - the export item structure
 * @arg $exported - the number of graphs exported.
 *
 * @param array $export   Reference to the graph_exports row being
 *                        updated with its final run statistics.
 * @param int   $exported The number of graphs exported during this run.
 *
 * @return void
 *
 * @global float $start The run's start time (from microtime(true)), set
 *                      by run_export()'s caller, used to compute
 *                      duration.
 */
function config_export_stats(&$export, $exported) {
	global $start;
	// take time to log performance data
	$end = microtime(true);

	$export_stats = sprintf(
		'ExportID:%s (%s) ExportDate:%s ExportDuration:%01.2f TotalGraphsExported:%s MaximumThreads: %s',
		$export['id'], $export['name'], date('Y-m-d_G:i:s'), $end - $start, $exported, $export['export_threads']);

	cacti_log('STATS: ' . $export_stats, true, 'EXPORT');

	// insert poller stats into the settings table
	db_execute_prepared('UPDATE graph_exports
		SET last_runtime = ?, total_graphs = ?, last_ended=NOW(), status=0
		WHERE id = ?',
		[$end - $start, $exported, $export['id']]);

	db_execute_prepared(sprintf("REPLACE INTO settings (name,value) values ('stats_export_%s', ?)", $export['id']), [$export_stats]);
}

/**
 * A simple export logging function that indicates a fatal condition for
 * developers and users. Records the error on the export's graph_exports
 * row and terminates the script. Called throughout this file whenever an
 * unrecoverable export/transfer error occurs.
 *
 * @arg $export    - the export item structure
 * @arg $stMessage - the debug message.
 *
 * @param array  $export    Reference to the graph_exports row to record
 *                          the fatal error against.
 * @param string $stMessage The fatal error message to log and record.
 *
 * @return never This function always terminates script execution via
 *               exit and therefore never returns.
 */
function export_fatal(&$export, $stMessage): never {
	export_recordlog('FATAL ERROR: ' . $stMessage, POLLER_VERBOSITY_NONE);

	// insert poller stats into the settings table
	db_execute_prepared('UPDATE graph_exports
		SET last_error = ?, last_ended=NOW(), last_errored=NOW(), status=2
		WHERE id = ?',
		[$stMessage, $export['id']]);

	exit;
}

/**
 * A simple export logging function that indicates a warning condition
 * for developers and users. Called from run_export() when a previous run
 * ended in an unclean state.
 *
 * @arg $stMessage - the message
 *
 * @param string $stMessage The warning message to log.
 *
 * @return void
 */
function export_warn($stMessage) {
	export_recordlog($stMessage, POLLER_VERBOSITY_MEDIUM);
}

/**
 * A simple export logging function, logged at the 'none' verbosity
 * level so it is always recorded. Called throughout this file to record
 * transfer command output for troubleshooting failures.
 *
 * @param string $stMessage The message to log.
 *
 * @return void
 */
function export_note($stMessage) {
	export_recordlog($stMessage, POLLER_VERBOSITY_NONE);
}

/**
 * A simple export logging function that also logs to stdout for
 * developers. Called throughout this file to record notable
 * higher-level progress messages.
 *
 * @arg $stMessage - the debug message.
 *
 * @param string $stMessage The message to log.
 *
 * @return void
 */
function export_log($stMessage) {
	export_recordlog($stMessage, POLLER_VERBOSITY_HIGH);
}

/**
 * A common cli debug level output for developers. Called throughout this
 * file to record verbose diagnostic/progress messages during an export
 * run.
 *
 * @arg $stMessage - the debug message.
 *
 * @param string $stMessage The debug message to log.
 *
 * @return void
 */
function export_debug($stMessage) {
	export_recordlog($stMessage, POLLER_VERBOSITY_DEBUG);
}

/**
 * A common logging function to output to the cacti log file and screen.
 * Default is to use debug mode unless the loglevel is overridden or the
 * global debug flag is set. Called by all of this file's export_fatal/
 * export_warn/export_note/export_log/export_debug wrapper functions to
 * actually perform the logging.
 *
 * @message  - the message to record
 * @loglevel - the cacti loggiing level to use which affects both
 *             screen and log file output
 *
 * @param string $message  The message to record.
 * @param int    $loglevel The Cacti logging verbosity level to use;
 *                         defaults to POLLER_VERBOSITY_DEBUG.
 *
 * @return void
 *
 * @global bool $debug When true, forces the log level to
 *                     POLLER_VERBOSITY_NONE and prepends the current
 *                     memory usage to the message.
 */
function export_recordlog($message, $loglevel = POLLER_VERBOSITY_DEBUG) {
	global $debug;

	if ($debug) {
		$loglevel = POLLER_VERBOSITY_NONE;
		$message  = 'MEMUSE: ' . number_format_i18n(memory_get_usage()) . ', MESSAGE: ' . rtrim($message);
	}

	$message = 'PID: ' . getmypid() . ' ' . rtrim($message);
	cacti_log($message, true, 'EXPORT', $loglevel);
}

/** export_pre_ftp_upload - this function creates a global variable
 * of your pre-checked ftp credentials and settings that will be used
 * for the actual ftp transfer.
 * @param mixed $export
 * @arg $export       - the export item structure */
/**
 * Builds the $aFtpExport connection-settings array (host, remote
 * directory, port, credentials, passive/active mode) used by the
 * PHP-native FTP transfer functions, defaulting to anonymous/active
 * transfer when no username is configured. Calls export_fatal() when
 * the host or remote directory is blank. Called from run_export() before
 * an FTP-based transfer.
 *
 * @param array $export Reference to the graph_exports row supplying the
 *                      FTP connection settings.
 *
 * @return void
 *
 * @global array $config     Cacti global configuration array (declared
 *                           but not directly used here).
 * @global array $aFtpExport Set to the resolved FTP connection settings
 *                           for export_ftp_php_execute() and related
 *                           functions to use.
 */
function export_pre_ftp_upload(&$export) {
	global $config, $aFtpExport;

	$aFtpExport['server'] = $export['export_host'];

	if (empty($aFtpExport['server'])) {
		export_fatal($export, 'FTP Hostname is not expected to be blank!');
	}

	$aFtpExport['remotedir'] = $export['export_directory'];

	if (empty($aFtpExport['remotedir'])) {
		export_fatal($export, 'FTP Remote export path is not expected to be blank!');
	}

	$aFtpExport['port'] = $export['export_port'];
	$aFtpExport['port'] = empty($aFtpExport['port']) ? '21' : $aFtpExport['port'];

	$aFtpExport['username'] = $export['export_user'];
	$aFtpExport['password'] = $export['export_password'];

	if (empty($aFtpExport['username'])) {
		$aFtpExport['username'] = 'Anonymous';
		$aFtpExport['password'] = '';
		export_log('Using Anonymous transfer method.');
	}

	if ($export['export_passive'] == 'on') {
		$aFtpExport['passive'] = true;
		export_log('Using passive transfer method.');
	} else {
		$aFtpExport['passive'] = false;
		export_log('Using active transfer method.');
	}

	// 'sftp' is the stored key for FTPS, so it must connect with ftp_ssl_connect().
	$aFtpExport['type'] = ($export['export_type'] == 'sftp') ? 'sftp' : 'ftp';
}

/**
 * Returns the local directory an export writes into: the Export Directory
 * for a local export, otherwise a per-export staging directory under the
 * Local Scratch Directory or the system temporary directory. Called from
 * run_export() before the directory is checked.
 *
 * @param array $export The graph_exports row describing the export.
 *
 * @return string The export directory, before it is canonicalized.
 *
 * @global array $config Cacti global configuration array; used to pick
 *                       the temporary directory on Windows.
 */
function gexport_export_directory(array $export): string {
	global $config;

	$type = (string) $export['export_type'];

	if ($type == 'local') {
		return (string) $export['export_directory'];
	}

	$prefix = match ($type) {
		'ftp_nc' => 'cacti-ftp-temp-',
		'rsync'  => 'cacti-rsync-temp-',
		'scp'    => 'cacti-scp-temp-',
		default  => 'cacti-ftp-temp-',
	};

	$temp_directory = rtrim((string) $export['export_temp_directory'], "/ \n\r\t");

	if (trim((string) $export['export_temp_directory']) != '') {
		return $temp_directory . '/' . $prefix . $export['id'];
	}

	if ($type == 'ftp' || $type == 'sftp' || $config['cacti_server_os'] == 'win32') {
		return rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . $export['id'];
	}

	return '/tmp/' . $prefix . $export['id'];
}

/**
 * Resolves a path that may not exist yet to its canonical form: realpath()
 * of the path itself or, failing that, of its nearest existing parent with
 * the remaining segments appended. Symbolic links in the existing part are
 * resolved, so the result names the directory that would really be written.
 * A '..' segment or a symbolic link in the part that does not exist yet is
 * refused, since neither can be resolved until something is created.
 * Called from gexport_check_export_path().
 *
 * @param string $path The path to resolve.
 *
 * @return string The canonical path, or '' when it can not be resolved.
 */
function gexport_canonical_path(string $path): string {
	if (trim($path) === '') {
		return '';
	}

	$remainder = [];
	$current   = $path;

	clearstatcache();

	while (($real = realpath($current)) === false) {
		$parent = dirname($current);

		// mkdir() would follow a link that resolves nowhere.
		if (is_link($current) || $parent === $current) {
			return '';
		}

		array_unshift($remainder, basename($current));

		$current = $parent;
	}

	foreach ($remainder as $segment) {
		if ($segment === '..') {
			return '';
		}

		if ($segment !== '' && $segment !== '.') {
			$real = rtrim($real, '/\\') . DIRECTORY_SEPARATOR . $segment;
		}
	}

	return $real;
}

/**
 * Canonicalizes an export directory and checks it against the Cacti and
 * system path rules, so the checks see the directory that would really be
 * written rather than the configured string. Called from run_export()
 * before anything is created, copied or deleted.
 *
 * @param string $export_path The configured export directory.
 *
 * @return array{path: string, problem: string} The canonical path, and
 *                                              why it can not be used, or
 *                                              '' when it can.
 *
 * @global array $config Cacti global configuration array; used to
 *                       resolve the Cacti install path.
 */
function gexport_check_export_path(string $export_path): array {
	global $config;

	$canonical = gexport_canonical_path($export_path);

	if ($canonical === '') {
		return [
			'path'    => '',
			'problem' => "Export path '" . $export_path . "' can not be resolved to a directory.  Export can not continue.",
		];
	}

	if (strlen($canonical) < 3) {
		return [
			'path'    => $canonical,
			'problem' => "Export path '" . $canonical . "' is not long enough.  Export can not continue.",
		];
	}

	$root_path = realpath($config['base_path']);
	$problem   = check_cacti_paths($root_path === false ? $config['base_path'] : $root_path, $canonical);

	if ($problem === '') {
		$problem = check_system_paths($canonical);
	}

	return ['path' => $canonical, 'problem' => $problem];
}

/**
 * Returns a directory in the forms a canonical path may take: as given
 * and, when it exists, as realpath() resolves it, so a protected directory
 * that is itself a link, such as /etc resolving to /private/etc, is still
 * matched. Called from check_cacti_paths() and check_system_paths().
 *
 * @param string $path The directory.
 *
 * @return array<int, string> The distinct forms, without a trailing
 *                            separator.
 */
function gexport_path_forms(string $path): array {
	$forms = [rtrim($path, '/\\')];
	$real  = realpath($path);

	if ($real !== false) {
		$forms[] = rtrim($real, '/\\');
	}

	return array_values(array_unique($forms));
}

/**
 * Reports whether a path is a directory or lies below it, comparing whole
 * path segments without regard to case, so '/opt/cacti/logs' is not within
 * '/opt/cacti/log'. Called from check_cacti_paths() and
 * check_system_paths().
 *
 * @param string $path      The path to test.
 * @param string $directory The directory to test against.
 *
 * @return bool True when $path is $directory or lies below it.
 */
function gexport_path_is_within(string $path, string $directory): bool {
	$path      = strtolower(rtrim(str_replace('\\', '/', $path), '/'));
	$directory = strtolower(rtrim(str_replace('\\', '/', $directory), '/'));

	return $path === $directory || str_starts_with($path, $directory . '/');
}

/**
 * This function is looking for bad export paths that can potentially get
 * the user in trouble. We avoid paths that can get erased by accident,
 * such as being within, equal to, or a parent of the Cacti install's own
 * system directories. Directories are compared as whole path segments,
 * in both their configured and resolved forms. Called from
 * gexport_check_export_path() with the canonical export path.
 *
 * @param string $root_path   The canonical Cacti install path.
 * @param string $export_path The canonical export path to validate.
 *
 * @return string Why the export path can not be used, or '' when it can.
 */
function check_cacti_paths(string $root_path, string $export_path): string {
	$cacti_system_paths = [
		'api',
		'bin',
		'build',
		'cache',
		'cli',
		'contrib',
		'docker',
		'docs',
		'formats',
		'images',
		'include',
		'install',
		'lib',
		'locales',
		'log',
		'mibs',
		'misc',
		'patches',
		'plugins',
		'resource',
		'rra',
		'scripts',
		'service',
		'tests'];

	foreach ($cacti_system_paths as $cacti_system_path) {
		foreach (gexport_path_forms($root_path . '/' . $cacti_system_path) as $protected) {
			if (gexport_path_is_within($export_path, $protected)) {
				return "Export path '" . $export_path . "' is potentially within a Cacti system path '" . $cacti_system_path . "'.  Can not continue.";
			}
		}
	}

	foreach (gexport_path_forms($root_path) as $root) {
		// can not be the web root
		if (strcasecmp(rtrim($export_path, '/\\'), $root) == 0) {
			return "Export path '" . $export_path . "' is the Cacti web root.  Can not continue.";
		}

		// can not be a parent of the Cacti web root
		if (gexport_path_is_within($root, $export_path)) {
			return "Export path '" . $export_path . "' is a parent folder from the Cacti web root.  Can not continue.";
		}
	}

	return '';
}

/**
 * Prevents exporting to well-known operating system directories (e.g.
 * /boot, /etc, Windows/Program Files), their parent folders, and shared
 * top-level directories such as /home and /tmp themselves. Directories
 * are compared as whole path segments, in both their configured and
 * resolved forms. Home directories stay usable where /home resolves into
 * /usr, such as /usr/home on FreeBSD. Called from
 * gexport_check_export_path() with the canonical export path.
 *
 * @param string $export_path The canonical export path to validate.
 * @param string $file_root   A directory standing in for the file system
 *                            root, so the rules can be tested against a
 *                            prepared tree; '' for the real root.
 *
 * @return string Why the export path can not be used, or '' when it can.
 */
function check_system_paths(string $export_path, string $file_root = ''): string {
	// a drive or network share root, then a Windows system directory
	if (preg_match('#^(?:[a-z]:|//[^/]+/[^/]+)/(windows|winnt|program files(?: \(x86\))?|programdata)(/|$)#i', str_replace('\\', '/', $export_path), $matches)) {
		return "Export path '" . $export_path . "' is within a system path '" . strtolower($matches[1]) . "'.  Can not continue.";
	}

	// a whole drive or network share, or the Windows users directory itself
	if (preg_match('#^(?:[a-z]:|//[^/]+/[^/]+)(/users)?/?$#i', str_replace('\\', '/', $export_path))) {
		return "Export path '" . $export_path . "' is a drive, share or users directory.  Can not continue.";
	}

	// the home directory of the user running the export holds its SSH keys
	$account = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

	foreach (gexport_path_forms(is_array($account) && $account['dir'] != '' ? $account['dir'] : '') as $home) {
		if ($home !== '' && strcasecmp(rtrim($export_path, '/'), $home) == 0) {
			return "Export path '" . $export_path . "' is the home directory of the user running the export.  Can not continue.";
		}
	}

	// shared top-level directories, which Clear Directory would empty
	$shared_paths = ['/home', '/media', '/mnt', '/opt', '/srv', '/tmp'];

	foreach ($shared_paths as $shared_path) {
		foreach (gexport_path_forms($file_root . $shared_path) as $shared) {
			if (strcasecmp(rtrim($export_path, '/'), $shared) == 0) {
				return "Export path '" . $export_path . "' is the shared directory '" . $shared_path . "'.  Can not continue.";
			}
		}
	}

	// home directories stay usable where /home resolves into /usr, as /usr/home does on FreeBSD
	foreach (gexport_path_forms($file_root . '/home') as $home) {
		if (gexport_path_is_within($home, $file_root . '/usr') && str_starts_with(strtolower($export_path), strtolower($home) . '/')) {
			return '';
		}
	}

	// don't allow to export to system paths
	$system_paths = [
		'/boot',
		'/lib',
		'/usr',
		'/usr/bin',
		'/bin',
		'/sbin',
		'/usr/sbin',
		'/usr/lib',
		'/var/lib',
		'/var/log',
		'/root',
		'/etc'];

	foreach ($system_paths as $system_path) {
		foreach (gexport_path_forms($file_root . $system_path) as $protected) {
			if (gexport_path_is_within($export_path, $protected)) {
				return "Export path '" . $export_path . "' is within a system path '" . $system_path . "'.  Can not continue.";
			}

			if (gexport_path_is_within($protected, $export_path)) {
				return "Export path '" . $export_path . "' is a parent folder of the system path '" . $system_path . "'.  Can not continue.";
			}
		}
	}

	return '';
}

/**
 * Returns the user id the export runs as: from posix_geteuid(), or, where
 * PHP has no POSIX functions, from the owner of a new temporary file.
 * Called from gexport_create_staging_directory().
 *
 * @param bool $posix Whether posix_geteuid() may be used; false tests the
 *                    temporary file fallback.
 *
 * @return int The user id, or -1 when it can not be determined.
 */
function gexport_effective_uid(bool $posix = true): int {
	if ($posix && function_exists('posix_geteuid')) {
		return posix_geteuid();
	}

	$probe = tempnam(sys_get_temp_dir(), 'gexport-uid-');

	if ($probe === false) {
		return -1; // @codeCoverageIgnore
	}

	$owner = fileowner($probe);

	unlink($probe);

	return $owner === false ? -1 : $owner;
}

/**
 * Removes staging directories an earlier run of the export left behind:
 * the fixed-name directory used before each run had its own, and any
 * random-named one older than a day, which a run that was killed could
 * not remove. Only real directories owned by the user running the export
 * are removed. Called from run_export() before a new staging directory is
 * created.
 *
 * @param string $parent The canonical directory the staging directories
 *                       are created in.
 * @param string $name   The staging directory name, before the random
 *                       suffix.
 *
 * @return void
 */
function gexport_remove_stale_staging(string $parent, string $name): void {
	$owner = gexport_effective_uid();

	clearstatcache();

	$pattern = '/^' . preg_quote($name, '/') . '(-[0-9a-f]{16})?$/';

	// the Local Scratch Directory may not exist yet
	$entries = is_dir($parent) ? scandir($parent) : [];

	foreach ($entries ?: [] as $entry) {
		$path = $parent . DIRECTORY_SEPARATOR . $entry;

		if (preg_match($pattern, $entry) !== 1 || is_link($path) || !is_dir($path)) {
			continue;
		}

		$stale = $entry === $name || (int) @filemtime($path) < time() - 86400;

		if ($stale && @fileowner($path) === $owner) {
			delTree($path);
		}
	}
}

/**
 * Creates a new staging directory for a remote export, with a random name,
 * an exclusive mkdir() and mode 0700, so nothing another local user placed
 * in a shared temporary directory is written to, uploaded or deleted. The
 * new directory is then checked to be a directory owned by the user
 * running the export; where that user can not be determined, outside
 * Windows, the export is refused. Called from run_export(), which removes
 * the directory when the run ends.
 *
 * @param string   $parent The canonical directory to create it in, such as
 *                         the Local Scratch Directory, which is created
 *                         with mode 0700 if it does not exist yet.
 * @param string   $name   The name to give it, before the random suffix.
 * @param int|null $owner  The user id that must own it, or null for the
 *                         user running the export; -1 when it is unknown.
 *
 * @return array{path: string, problem: string} The staging directory, and
 *                                              why it can not be used, or
 *                                              '' when it can.
 */
function gexport_create_staging_directory(string $parent, string $name, ?int $owner = null): array {
	$owner   = $owner ?? gexport_effective_uid();
	$windows = PHP_OS_FAMILY === 'Windows';

	if ($owner < 0 && !$windows) {
		return [
			'path'    => '',
			'problem' => 'Unable to determine the user running the export, so its staging directory can not be checked.  Export can not continue.',
		];
	}

	clearstatcache();

	$ancestor = $parent;

	while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
		$ancestor = dirname($ancestor);
	}

	$path = $parent . DIRECTORY_SEPARATOR . $name . '-' . bin2hex(random_bytes(8));

	// mkdir() of the new name fails if anything already exists there
	if (!is_dir($ancestor) || !is_writable($ancestor) || (!is_dir($parent) && !mkdir($parent, 0700, true)) || !mkdir($path, 0700)) {
		return [
			'path'    => '',
			'problem' => "Unable to create a staging directory in '" . $parent . "'.  Export can not continue.",
		];
	}

	if (is_link($path) || !is_dir($path) || (!$windows && fileowner($path) !== $owner)) {
		return [
			'path'    => $path,
			'problem' => "Staging directory '" . $path . "' is not a directory owned by the user running the export.  Export can not continue.",
		];
	}

	return ['path' => $path, 'problem' => ''];
}

/**
 * Gets the host ids associated with the selected trees.
 *
 * Graph and header tree items carry host_id 0, which would pull every
 * non-device graph into the export, so only device items are used. The ids
 * are fetched as rows rather than with GROUP_CONCAT(), which truncates at
 * group_concat_max_len and can leave a partial id at the end of the list.
 *
 * @param array $tree_ids The selected graph_tree_items.graph_tree_id values.
 *
 * @return string The matching host ids as a comma-separated list, or ''
 *                when none exist.
 */
function gexport_get_tree_hosts($tree_ids) {
	$placeholders = implode(', ', array_fill(0, cacti_sizeof($tree_ids), '?'));

	$rows = db_fetch_assoc_prepared('SELECT DISTINCT host_id
		FROM graph_tree_items
		WHERE graph_tree_id IN(' . $placeholders . ')
		AND host_id > 0',
		array_values($tree_ids));

	if (!cacti_sizeof($rows)) {
		return '';
	}

	return implode(',', array_map(intval(...), array_column($rows, 'host_id')));
}

/**
 * This function exports all the graphs and some html for mgtg view data.
 * These are all the graphs that are in scope for the export be it a tree
 * export, or a site export. Validates/prepares the local export
 * directory, determines the set of graphs allowed for the configured
 * user and tree/site selection, then exports each one (directly, or via
 * the multi-threaded task queue when export_threads > 0). Called from
 * exporter() for every export run.
 *
 * @arg $export       - the export item structure
 * @arg $export_path  - the directory holding the export contents.
 *
 * @param array  $export      Reference to the graph_exports row
 *                            describing what/how to export.
 * @param string $export_path The local directory to write exported
 *                            graphs/HTML into.
 *
 * @return int The number of graphs actually exported.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not directly used here).
 */
function export_graphs(&$export, $export_path) {
	global $config;

	// if the path is not a directory, don't continue
	clearstatcache();

	if (!is_dir($export_path)) {
		if (!mkdir($export_path)) {
			export_fatal($export, "Unable to create path '" . $export_path . "'!  Export can not continue.");
		}
	} else {
		if ($export['export_clear'] == 'on' && delTree($export_path, true) === false) {
			export_fatal($export, "Export path '" . $export_path . "' no longer resolves to the checked directory.  Export can not continue."); // @codeCoverageIgnore
		}
	}

	clearstatcache();

	if (!is_dir($export_path . '/graphs')) {
		if (!mkdir($export_path . '/graphs')) {
			export_fatal($export, "Unable to create path '" . $export_path . "/graphs'!  Export can not continue.");
		}
	}

	clearstatcache();

	if (!is_writable($export_path)) {
		export_fatal($export, "Unable to write to path '" . $export_path . "'!  Export can not continue.");
	}

	clearstatcache();

	if (!is_writable($export_path . '/graphs')) {
		export_fatal($export, "Unable to write to path '" . $export_path . "/graphs'!  Export can not continue.");
	}

	// blank paths are not good
	if (strlen($export_path) == 0) {
		export_fatal($export, 'Export path is null!  Export can not continue.');
	}

	export_log('Running graph export');

	$user       = $export['export_effective_user'];
	$trees      = gexport_sanitize_id_list($export['graph_tree']);
	$sites      = gexport_sanitize_id_list($export['graph_site']);
	$export_id  = $export['id'];

	$ntree      = [];
	$graphs     = [];
	$ngraph     = [];

	$limit      = 1000;
	$sql_where  = '';
	$hosts      = '';
	$total_rows = 0;
	$exported   = 0;
	$metadata   = [];

	if ($user == 0) {
		$user = -1;
	}

	export_debug('Export presentation is ' . $export['export_presentation']);

	if ($export['export_presentation'] == 'tree') {
		// '0' is the "All Trees" selection; a selection with no valid id matches no tree.
		if ($trees != '' && $trees != '0') {
			$sql_where = 'gt.id IN(' . $trees . ')';
		}

		$trees = $trees != '' ? get_allowed_trees(false, false, $sql_where, 'name', '', $total_rows, $user) : [];
		$trees = is_array($trees) ? $trees : [];

		export_debug('There are ' . cacti_sizeof($trees) . ' trees to export');

		if (cacti_sizeof($trees)) {
			foreach ($trees as $tree) {
				$ntree[] = $tree['id'];

				export_debug('Tree \'' . $tree['name'] . '\' with id \'' . $tree['id'] . '\' is allowed');
			}
		}

		if (cacti_sizeof($ntree)) {
			$graphs = array_rekey(
				db_fetch_assoc('SELECT DISTINCT local_graph_id
					FROM graph_tree_items
					WHERE local_graph_id > 0
					AND graph_tree_id IN(' . implode(', ', $ntree) . ')'),
				'local_graph_id', 'local_graph_id'
			);

			if (cacti_sizeof($graphs)) {
				foreach ($graphs as $local_graph_id) {
					if (is_graph_allowed($local_graph_id, $user)) {
						$ngraph[$local_graph_id] = $local_graph_id;
					}
				}
			}

			export_debug('There are ' . cacti_sizeof($graphs) . ' graphs not in hosts to export for all trees');

			$hosts = gexport_get_tree_hosts($ntree);

			export_debug('There are ' . cacti_sizeof(explode(',',$hosts)) . ' hosts to export for all trees');

			if ($hosts != '') {
				$sql_where = 'gl.host_id IN(' . $hosts . ')';
				$graphs    = get_allowed_graphs($sql_where, 'gtg.title_cache', '', $total_rows, $user);

				if (cacti_sizeof($graphs)) {
					foreach ($graphs as $graph) {
						if (is_graph_allowed($graph['local_graph_id'], $user)) {
							$ngraph[$graph['local_graph_id']] = $graph['local_graph_id'];
						}
					}
				}
			}

			export_debug('There are ' . cacti_sizeof($ngraph) . ' total graphs to export for all trees');
		}
	} else {
		if ($sites != '0' && $sites != '') {
			$hosts = db_fetch_cell('SELECT GROUP_CONCAT(id) FROM host WHERE site_id IN(' . $sites . ')');
		} elseif ($sites == '0') {
			$hosts = db_fetch_cell('SELECT GROUP_CONCAT(id) FROM host WHERE site_id > 0');
		}

		if ($hosts != '') {
			$sql_where = 'gl.host_id IN(' . $hosts . ')';
		}

		// Without matching devices the query would be unrestricted, so export nothing.
		$graphs = $hosts != '' ? get_allowed_graphs($sql_where, 'gtg.title_cache', '', $total_rows, $user) : [];

		if (cacti_sizeof($graphs)) {
			foreach ($graphs as $graph) {
				if (is_graph_allowed($graph['local_graph_id'], $user)) {
					$ngraph[$graph['local_graph_id']] = $graph['local_graph_id'];
				}
			}
		}
	}

	if (cacti_sizeof($ngraph)) {
		if ($export['export_threads'] > 0) {
			export_graph_clear_tasks();
		}

		foreach ($ngraph as $local_graph_id) {
			if ($export['export_threads'] > 0) {
				export_graph_prepare_task($export_id, $user, $export_path, $local_graph_id);
			} else {
				export_graph_files($export, $user, $export_path, $local_graph_id);
			}

			$exported++;

			if ($exported >= $export['graph_max'] && $export['graph_max'] > 0) {
				db_execute_prepared('UPDATE graph_exports
					SET last_error="WARNING: Max number of Graphs ' . $export['graph_max'] . ' reached",
					last_errored=NOW()
					WHERE id = ?',
					[$export['id']]);

				break;
			}
		}

		if ($export['export_threads'] > 0) {
			export_graph_monitor_tasks($export);
		}
	}

	return $exported;
}

/**
 * Recursively deletes all files and subdirectories under a directory
 * (following/removing symlinks without traversing them), optionally
 * leaving the top-level directory itself in place. Called from
 * export_graphs() to clear a previous export's contents when the export
 * definition's 'export_clear' option is enabled.
 *
 * Only a canonical path is accepted, the form gexport_check_export_path()
 * checked: if the path now resolves somewhere else, for example because a
 * component was replaced by a symbolic link, nothing is deleted.
 *
 * @param string $dir  The canonical directory to empty.
 * @param bool   $skip Whether to leave the top-level directory itself in
 *                     place after emptying it; defaults to false
 *                     (removes it too).
 *
 * @return bool|int False if $dir is not the canonical path of an existing
 *                  directory; otherwise 0 when $skip is true, or the
 *                  result of rmdir() on the now-empty directory.
 */
function delTree($dir, $skip = false) {
	clearstatcache();

	if (!is_dir($dir) || realpath($dir) !== $dir) {
		return false;
	}

	$scan_result = scandir($dir);
	$files       = array_diff(is_array($scan_result) ? $scan_result : [], ['.', '..']);

	foreach ($files as $file) {
		$path = $dir . DIRECTORY_SEPARATOR . $file;

		if (is_link($path)) {
			unlink($path);
		} elseif (is_dir($path)) {
			delTree($path);
		} else {
			unlink($path);
		}
	}

	return ($skip ? 0 : rmdir($dir));
}

/**
 * Checks whether a process id is still alive, without actually sending a
 * signal (signal 0 is a no-op used purely for existence testing). Called
 * from export_graph_monitor_tasks() to detect worker processes that died
 * without updating their task status.
 *
 * @param int $pid The process id to check.
 *
 * @return bool True if the process exists (and is signalable), false
 *              otherwise.
 */
function export_is_task_running($pid) {
	return posix_kill($pid, 0);
}

/**
 * Runs the multi-threaded export supervisor loop: periodically checks
 * the graph_exports_tasks queue, marks stalled tasks as failed, detects
 * worker processes that died without updating their status, and spawns
 * new background poller_export.php worker processes (up to the export's
 * configured thread count) until every queued task has completed.
 * Called from export_graphs() after all tasks have been queued, when the
 * export definition's 'export_threads' setting is greater than 0.
 *
 * @param array $export The graph_exports row; used for its
 *                      'export_threads' concurrency limit.
 *
 * @return void Blocks (looping with a 2-second sleep) until all queued
 *              tasks reach a terminal status.
 *
 * @global bool $debug Reserved/declared for parity with other export
 *                     functions; not used directly here.
 */
function export_graph_monitor_tasks($export) {
	global $debug;

	$max_threads = $export['export_threads'];
	$script_file = __DIR__ . '/../poller_export.php';
	$script_php  = read_config_option('path_php_binary');

	$spawn_time = new DateTime();

	while (true) {
		$expire_time = new DateTime();
		$expire_time->modify('-30 seconds');

		$pids_left = db_fetch_cell('SELECT COUNT(*)
			FROM graph_exports_tasks
			WHERE status IN (0,1)');

		// printf("%s: Found %s pids, spawn %s, expire %s\n", (new DateTime())->format('H:i:s'), $pids_left, $spawn_time->format('H:i:s'), $expire_time->format('H:i:s'));
		if ($pids_left == 0) {
			break;
		}

		if ($spawn_time < $expire_time) {
			// printf("%s: Running failure checks\n", (new DateTime())->format('H:i:s'));
			$pids_fail = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM graph_exports_tasks
				WHERE status < 2
				AND start_time != 0
				AND start_time < ?',
				[$expire_time->getTimestamp()]);

			if ($pids_fail > 0) {
				db_execute_prepared('UPDATE graph_exports_tasks
					SET status = 3
					WHERE status = 1
					AND start_time != 0
					AND start_time < ?',
					[$expire_time->getTimestamp()]);
			}
		}

		$pids_running = array_rekey(
			db_fetch_assoc('SELECT DISTINCT id, pid
				FROM graph_exports_tasks
				WHERE status = 1'),
			'id', 'pid'
		);

		$thread_run = cacti_sizeof($pids_running);
		$thread_adj = $thread_run;

		if ($thread_adj > 0 && $spawn_time < $expire_time) {
			// printf("%s: Running adjustments checks\n", (new DateTime())->format('H:i:s'));
			foreach ($pids_running as $id => $pid) {
				if ($pid != 0 && !export_is_task_running($pid)) {
					export_debug('TASKS Pid ' . $pid . ' is not running, adjusting');
					db_execute_prepared('UPDATE graph_exports_tasks
						SET status = 4
						WHERE status = 1
						AND id = ?
						AND pid = ?',
						[$id, $pid]);
					$thread_adj--;
				}
			}
		}
		export_debug('TASKS ' . $thread_run . ' Database, ' . $thread_adj . ' Active');

		if ($thread_adj < $max_threads) {
			$wanted_count = $max_threads - $thread_adj;
			// printf("%s: Spawning threads %s of %s\n", (new DateTime())->format('H:i:s'), $wanted_count, $max_threads);

			$tasks = db_fetch_assoc('SELECT DISTINCT *
				FROM graph_exports_tasks
				WHERE status = 0
				LIMIT ' . $wanted_count);

			export_debug('TASKS ' . $wanted_count . ' available, ' . cacti_sizeof($tasks) . ' found');

			if (cacti_sizeof($tasks) > 0) {
				$spawn_time = new DateTime();

				foreach ($tasks as $task) {
					db_execute_prepared('UPDATE graph_exports_tasks
						SET status = 1, start_time = ?
						WHERE id = ?',
						[time(), $task['id']]);

					export_debug('TASKS Spawning task ' . $task['id'] . ' for Export[' . $task['export_id'] . '], Graph[' . $task['local_graph_id'] . ']');
					exec_background($script_php, '-q ' . $script_file . ' --thread=' . $task['id']);
				}
			}
		}

		sleep(2);
	}
}

/**
 * Empties the graph_exports_tasks queue table. Called from
 * export_graphs() before queuing a new batch of per-graph export tasks,
 * when multi-threaded exporting is enabled.
 *
 * @return void
 */
function export_graph_clear_tasks() {
	db_execute('TRUNCATE TABLE graph_exports_tasks');
}

/**
 * Queues a single graph's export as a pending row in graph_exports_tasks
 * for a background worker to later pick up and process. Called from
 * export_graphs() for each allowed graph, when multi-threaded exporting
 * is enabled.
 *
 * @param int    $export_id      The graph_exports.id this task belongs
 *                               to.
 * @param int    $user           The effective user id to export the
 *                               graph as (permissions context).
 * @param string $folder         The local export directory the worker
 *                               should write the graph's files into.
 * @param int    $local_graph_id The graph_local.id to export.
 *
 * @return void
 */
function export_graph_prepare_task($export_id, $user, $folder, $local_graph_id) {
	export_debug('TASKS Preparing task for Export[' . $export_id . '], Graph[' . $local_graph_id . ']');

	// MJV: Do something here
	db_execute_prepared('INSERT INTO graph_exports_tasks (export_id, local_graph_id, user, folder)
		VALUES (?, ?, ?, ?)', [$export_id, $local_graph_id, $user, $folder]);
}

/**
 * Executes a single queued export task: looks up its graph_exports_tasks
 * and parent graph_exports rows, records this worker process's pid,
 * exports the graph's files, and marks the task complete. Invoked by a
 * background poller_export.php worker process started (via
 * export_graph_monitor_tasks()) with a '--thread=<task_id>' argument.
 *
 * @param int $task_id The graph_exports_tasks.id to execute.
 *
 * @return void
 */
function export_graph_start_task($task_id) {
	$start = microtime(true);

	$exports = 0;

	$task = db_fetch_row_prepared('SELECT * FROM graph_exports_tasks
		WHERE id = ?',
		[$task_id]);

	if (!is_array($task) || !cacti_sizeof($task)) {
		export_warn('TASKS Launched ' . $task_id . ' - Invalid ID, Aborting');
	} else {
		db_execute_prepared('UPDATE graph_exports_tasks
			SET pid = ?
			WHERE id = ?',
			[getmypid(), $task['id']]);

		export_debug('TASKS Launched ' . $task['id'] . ', exporting graph ' . $task['local_graph_id'] . ' as user \'' . $task['user'] . '\'');

		$export = db_fetch_row_prepared('SELECT * FROM graph_exports
			WHERE id = ?',
			[$task['export_id']]);
		$export = is_array($export) ? $export : [];

		if (empty($export)) {
			export_warn('TASKS Launched ' . $task['id'] . ' - Export[' . $task['export_id'] . '] no longer exists, Aborting');
		} else {
			$exports = export_graph_files($export, $task['user'], $task['folder'], $task['local_graph_id']);
		}

		db_execute_prepared('UPDATE graph_exports_tasks
			SET status = 2
			WHERE id = ?',
			[$task['id']]);
	}
	$end = microtime(true);

	$export_stats = sprintf('Time:%01.2f Exports:%s', $end - $start, $exports);

	export_debug('THREAD STATS: ' . $export_stats);
}

/**
 * This function exports the actual files for a given graph: the graph's
 * PNG image (and optional thumbnail), and an HTML wrapper page linking
 * to it, applying the export definition's sizing/theme/thumbnail
 * settings. Called from export_graphs() (directly, in single-threaded
 * mode) or export_graph_start_task() (for a queued multi-threaded task)
 * for each graph in scope for the export.
 *
 * @arg $export       - the export item structure
 * @arg $export_path  - the directory holding the export contents.
 *
 * @param array  $export         The graph_exports row describing the
 *                               export's graph sizing/theme/thumbnail
 *                               settings.
 * @param int    $user           The effective user id to export the
 *                               graph as (permissions context).
 * @param string $export_path    The local directory to write the
 *                               graph's PNG/HTML files into.
 * @param int    $local_graph_id The graph_local.id to export.
 *
 * @return int The number of graph files successfully exported (0 or 1).
 */
function export_graph_files($export, $user, $export_path, $local_graph_id) {
	if ($user == 0) {
		$user = -1;
	}

	$theme = gexport_valid_theme($export['export_theme']);

	// open a pipe to rrdtool for writing
	$rrdtool_pipe = rrd_init();

	export_debug('Exporting Graph ID: ' . $local_graph_id);

	check_remove($export_path . '/graph_' . $local_graph_id . '.html');

	if ($export['export_thumbs'] == 'on') {
		// settings for preview graphs
		$graph_data_array['export_filename'] = $export_path . '/graphs/thumb_' . $local_graph_id . '.png';

		$graph_data_array['graph_height']    = $export['graph_height'];
		$graph_data_array['graph_width']     = $export['graph_width'];
		$graph_data_array['graph_nolegend']  = true;
		$graph_data_array['export']          = true;
		$graph_data_array['graph_theme']     = $theme;
		$graph_data_array['image_format']    = 'png';

		export_log("Creating Graph Thumbnail '" . $graph_data_array['export_filename'] . "'");
		check_remove($graph_data_array['export_filename']);

		rrdtool_function_graph($local_graph_id, 0, $graph_data_array, $rrdtool_pipe, $metadata, $user);
		unset($graph_data_array);
	}

	// settings for preview graphs
	$graph_data_array['export_filename'] = $export_path . '/graphs/graph_' . $local_graph_id . '.png';
	$graph_data_array['export']          = true;
	$graph_data_array['graph_theme']     = $theme;
	$graph_data_array['image_format']    = 'png';

	export_log("Creating Graph '" . $graph_data_array['export_filename'] . "'");
	check_remove($graph_data_array['export_filename']);

	rrdtool_function_graph($local_graph_id, 0, $graph_data_array, $rrdtool_pipe, $metadata, $user);
	unset($graph_data_array);

	// generate html files for each graph
	export_log("Creating File  '" . $export_path . '/graph_' . $local_graph_id . '.html');

	$fp_graph_index = fopen($export_path . '/graph_' . $local_graph_id . '.html', 'w');

	if (is_resource($fp_graph_index)) {
		fwrite($fp_graph_index, '<table class="center"><tr><td class="center"><strong>Graph - ' . html_escape(get_graph_title($local_graph_id)) . '</strong></td></tr>');

		$rras = get_associated_rras($local_graph_id, ' AND dspr.id IS NOT NULL');

		// generate graphs for each rra
		if (cacti_sizeof($rras)) {
			foreach ($rras as $rra) {
				$graph_data_array['export_filename'] = $export_path . '/graphs/graph_' . $local_graph_id . '_' . $rra['id'] . '.png';
				$graph_data_array['export']          = true;
				$graph_data_array['graph_end']       = time() - read_config_option('poller_interval');
				$graph_data_array['graph_theme']     = $theme;
				$graph_data_array['image_format']    = 'png';

				if (!empty($rra['timespan'])) {
					$graph_data_array['graph_start']  = $graph_data_array['graph_end'] - $rra['timespan'];
				} else {
					$graph_data_array['graph_start']     = $graph_data_array['graph_end'] - ($rra['rows'] * $rra['step'] * $rra['steps']);
				}

				check_remove($graph_data_array['export_filename']);

				export_log("Creating Graph '" . $graph_data_array['export_filename'] . "'");

				rrdtool_function_graph($local_graph_id, $rra['id'], $graph_data_array, $rrdtool_pipe, $metadata, $user);
				unset($graph_data_array);

				fwrite($fp_graph_index, "<tr><td class='center'><div><img src='graphs/graph_" . $local_graph_id . '_' . $rra['id'] . ".png'></div></td></tr>\n");
				fwrite($fp_graph_index, "<tr><td class='center'><div><strong>" . html_escape($rra['name']) . '</strong></div></td></tr>');
			}
		}

		fwrite($fp_graph_index, '</table>');
		fclose($fp_graph_index);
	} else {
		export_warn('Unable to write to file ' . $export_path . '/graph_' . $local_graph_id . '.html');
	}

	// close the rrdtool pipe
	rrd_close($rrdtool_pipe);

	return isset($rras) ? cacti_sizeof($rras) : 0;
}

/** export_ftp_php_execute - this function creates the ftp connection object,
 * optionally sanitizes the destination and then calls the function to copy
 * data to the remote host.
 * @arg $export       - the export item structure
 * @arg $stExportDir  - the temporary data holding the staged export contents.
 * @param mixed $export
 * @param mixed $stExportDir */
/**
 * Connects to the remote FTP or FTPS server using the PHP FTP extension,
 * logs in, sets active/passive mode, changes into the remote directory,
 * optionally sanitizes (deletes) its existing contents, uploads the
 * local export directory's contents, then closes the connection. Calls
 * export_fatal() (which exits) on any connection/login/directory
 * failure. Called from run_export() for exports of type 'ftp' or
 * 'sftp'.
 *
 * @param array  $export      Reference to the graph_exports row; used
 *                            for its remote-sanitize option.
 * @param string $stExportDir The local temp directory whose contents are
 *                            uploaded.
 *
 * @return void
 *
 * @global array $aFtpExport The FTP connection settings prepared by
 *                           export_pre_ftp_upload(); its 'type' selects
 *                           ftp_connect() or ftp_ssl_connect().
 */
function export_ftp_php_execute(&$export, $stExportDir) {
	global $aFtpExport;

	// Turn off warnings
	error_reporting(0);

	$stFtpType = $aFtpExport['type']; // @codeCoverageIgnore

	// connect to foreign system
	switch($stFtpType) {
		case 'ftp':
			$oFtpConnection = ftp_connect($aFtpExport['server'], $aFtpExport['port']);

			if (!$oFtpConnection) {
				export_fatal($export, 'FTP Connection failed! Check hostname and port.  Export can not continue.');
			} else {
				export_log('Connection to remote server was successful.');
			}

			break;
		case 'sftp':
			$oFtpConnection = ftp_ssl_connect($aFtpExport['server'], $aFtpExport['port']);

			if (!$oFtpConnection) {
				export_fatal($export, 'SFTP Connection failed! Check hostname and port.  Export can not continue.');
			} else {
				export_log('Connection to remote server was successful.');
			}

			break;
		default:
			export_fatal($export, "FTP type '" . $stFtpType . "' is not supported.  Export can not continue.");
	}

	// login to foreign system
	if (!ftp_login($oFtpConnection, $aFtpExport['username'], $aFtpExport['password'])) {
		ftp_close($oFtpConnection);
		export_fatal($export, 'FTP Login failed! Check username and password.  Export can not continue.');
	} else {
		export_log('Remote login was successful.');
	}

	// set connection type
	if ($aFtpExport['passive']) {
		ftp_pasv($oFtpConnection, true);
	} else {
		ftp_pasv($oFtpConnection, false);
	}

	// change directories into the remote upload directory
	if (!@ftp_chdir($oFtpConnection, $aFtpExport['remotedir'])) {
		ftp_close($oFtpConnection);
		export_fatal($export, "FTP Remote directory '" . $aFtpExport['remotedir'] . "' does not exist!.  Export can not continue.");
	}

	// sanitize the remote location if the user has asked so
	if ($export['export_sanitize_remote'] == 'on') {
		export_log('Deleting remote files.');

		// get rid of the files first
		$aFtpRemoteFiles = ftp_nlist($oFtpConnection, $aFtpExport['remotedir']);

		if (is_array($aFtpRemoteFiles)) {
			foreach ($aFtpRemoteFiles as $stFile) {
				export_log("Removing recursively remote file/directory '" . $stFile . "'");
				export_ftp_rmdirr($oFtpConnection, $stFile);
			}
		}

		$aFtpRemoteFiles = ftp_nlist($oFtpConnection, $aFtpExport['remotedir']);

		if (cacti_sizeof($aFtpRemoteFiles) > 0) {
			ftp_close($oFtpConnection);
			export_fatal($export, 'Problem sanitizing remote ftp location, must exit.');
		}
	}

	// upload files to remote system
	export_log('Uploading files to remote location.');
	ftp_chdir($oFtpConnection, $aFtpExport['remotedir']);
	export_ftp_php_uploaddir($stExportDir,$oFtpConnection);

	// end connection
	export_log('Closing ftp connection.');
	ftp_close($oFtpConnection);
}

/**
 * Recursively removes a remote file or directory over an existing FTP
 * connection: attempts a direct delete first, and if that fails (because
 * it is a non-empty directory), lists and removes its contents before
 * removing the directory itself. Called from export_ftp_php_execute()
 * when sanitizing the remote destination before upload.
 *
 * @param \FTP\Connection $handle The active FTP connection resource.
 * @param string          $path   The remote file or directory path to remove.
 *
 * @return bool True if the path was successfully removed, false
 *              otherwise.
 */
function export_ftp_rmdirr($handle, $path) {
	// Remove the cacti error handler
	restore_error_handler();

	if (!@ftp_delete($handle, $path)) {
		$list = @ftp_nlist($handle, $path);
		$list = is_array($list) ? $list : [];

		if (cacti_sizeof($list)) {
			foreach ($list as $value) {
				export_ftp_rmdirr($handle, $value);
			}
		}
	}

	$result = @ftp_rmdir($handle, $path) ? true : false;

	// Restore the cacti error handler
	set_error_handler('CactiErrorHandler');

	return $result;
}

/**
 * This function performs the transfer of the exported data to the remote
 * host, recursing into subdirectories and re-creating them remotely as
 * needed. Called from export_ftp_php_execute() to upload the local
 * export directory's contents over an existing FTP connection.
 *
 * @arg $dir - the directory to transfer to the remote host.
 * @arge $oFtpConnection - the ftp connection object created previously.
 *
 * @param string          $dir            The local directory to upload.
 * @param \FTP\Connection $oFtpConnection The active FTP connection resource.
 *
 * @return void
 *
 * @global array $aFtpExport The FTP connection settings (declared but
 *                           not directly used here).
 */
function export_ftp_php_uploaddir($dir, $oFtpConnection) {
	global $aFtpExport;

	export_log("Uploading directory: '$dir' to remote location.");

	if ($dh = opendir($dir)) {
		export_log('Uploading files to remote location.');

		while (($file = readdir($dh)) !== false) {
			$filePath = $dir . '/' . $file;

			if ($file != '.' && $file != '..' && !is_dir($filePath)) {
				if (!ftp_put($oFtpConnection, $file, $filePath, FTP_BINARY)) {
					export_log("Failed to upload '$file'.");
				}
			}

			if (($file != '.') &&
				($file != '..') &&
				(is_dir($filePath))) {
				export_log("Create remote directory: '$file'.");
				@ftp_mkdir($oFtpConnection,$file);

				export_log("Change remote directory to: '$file'.");
				ftp_chdir($oFtpConnection,$file);
				export_ftp_php_uploaddir($filePath,$oFtpConnection);

				export_log('Change remote directory: one up.');
				ftp_cdup($oFtpConnection);
			}
		}
		closedir($dh);
	}
}

/**
 * This function performs the transfer of the exported data to the remote
 * host, using the external ncftpput command-line utility instead of
 * PHP's FTP extension. Called from run_export() for exports of type
 * 'ftp_nc'. The host, user and password are passed in a private
 * login file that is removed once ncftpput finishes.
 *
 * @arg $stExportDir - the directory to transfer to the remote host.
 *
 * @param string $stExportDir The local directory to transfer.
 *
 * @return string Why the transfer failed, or '' when ncftpput succeeded;
 *                run_export() records the reason as the export's last
 *                error.
 *
 * @global array $aFtpExport The FTP connection settings prepared by
 *                           export_pre_ftp_upload().
 */
function export_ftp_ncftpput_execute($stExportDir) {
	global $aFtpExport;

	$stExportDir = realpath($stExportDir);

	if ($stExportDir === false) {
		return 'Export directory does not exist for ncftpput.';
	}

	chdir($stExportDir);

	$login_file = gexport_ncftpput_login_file($aFtpExport);

	if ($login_file === '') {
		return 'Unable to write the ncftpput login file; the FTP host, user and password can not contain line breaks.';
	}

	// run the command
	$iExecuteReturns = 0;

	try {
		system(gexport_ncftpput_command($aFtpExport, $login_file), $iExecuteReturns);
	} finally {
		gexport_ncftpput_remove_login_file($login_file);
	}

	$aNcftpputStatusCodes = [
		'Success.',
		'Could not connect to remote host.',
		'Could not connect to remote host - timed out.',
		'Transfer failed.',
		'Transfer failed - timed out.',
		'Directory change failed.',
		'Directory change failed - timed out.',
		'Malformed URL.',
		'Usage error.',
		'Error in login configuration file.',
		'Library initialization failed.',
		'Session initialization failed.'];

	$status = $aNcftpputStatusCodes[$iExecuteReturns] ?? 'Unknown error ' . $iExecuteReturns . '.';

	export_log('Ncftpput returned: ' . $status);

	return $iExecuteReturns == 0 ? '' : 'Ncftpput returned: ' . $status;
}

/**
 * Writes the FTP host, user and password to an ncftp login file, so the
 * password is not passed on the ncftpput command line where other local
 * users could read it from the process list. The file is created with an
 * exclusive create, mode 0600, in a new mode 0700 directory under the
 * system temporary directory, and is owned by the user running the export.
 * Called from export_ftp_ncftpput_execute(), which removes it with
 * gexport_ncftpput_remove_login_file() once ncftpput has finished.
 *
 * @param array $ftp The FTP connection settings prepared by
 *                   export_pre_ftp_upload().
 *
 * @return string The login file path, or '' when a value can not be
 *                written to the file or the file can not be created.
 */
function gexport_ncftpput_login_file(array $ftp): string {
	$lines = [
		'host' => (string) $ftp['server'],
		'user' => (string) $ftp['username'],
		'pass' => (string) $ftp['password'],
	];

	$contents = '';

	foreach ($lines as $key => $value) {
		// ncftp reads one value per line, so a line break would start a new setting.
		if (strpbrk($value, "\r\n\0") !== false) {
			return '';
		}

		$contents .= $key . ' ' . $value . "\n";
	}

	$directory = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gexport-ncftp-' . bin2hex(random_bytes(16));
	$file      = $directory . DIRECTORY_SEPARATOR . 'login.cfg';

	// mkdir() fails if the directory exists, and 'x' fails if the file does.
	$handle = @mkdir($directory, 0700) ? @fopen($file, 'x') : false;

	if ($handle === false) {
		// @codeCoverageIgnoreStart
		if (is_dir($directory)) {
			rmdir($directory);
		}

		return '';
		// @codeCoverageIgnoreEnd
	}

	$written = chmod($file, 0600) && fwrite($handle, $contents) === strlen($contents);

	fclose($handle);

	if (!$written) {
		// @codeCoverageIgnoreStart
		gexport_ncftpput_remove_login_file($file);

		return '';
		// @codeCoverageIgnoreEnd
	}

	return $file;
}

/**
 * Builds the ncftpput command that uploads the current directory into the
 * remote directory, reading the host, user and password from a login file
 * written by gexport_ncftpput_login_file(). Called from
 * export_ftp_ncftpput_execute().
 *
 * @param array  $ftp        The FTP connection settings prepared by
 *                           export_pre_ftp_upload().
 * @param string $login_file The ncftp login file to pass with -f.
 *
 * @return string The shell command to run.
 */
function gexport_ncftpput_command(array $ftp, string $login_file): string {
	$command = 'ncftpput -f ' . cacti_escapeshellarg($login_file) . ' -R -V -r 1';

	// if the user requested passive mode, use it
	if ($ftp['passive']) {
		$command .= ' -F';
	}

	// the port, the remote directory, and the current directory as the files to upload
	return $command . ' -P ' . cacti_escapeshellarg($ftp['port']) . ' ' . cacti_escapeshellarg($ftp['remotedir']) . ' .';
}

/**
 * Removes an ncftp login file and the private directory holding it.
 * Called from export_ftp_ncftpput_execute() after ncftpput has finished,
 * and from gexport_ncftpput_login_file() when the file can not be written.
 *
 * @param string $login_file The login file returned by
 *                           gexport_ncftpput_login_file().
 *
 * @return void
 */
function gexport_ncftpput_remove_login_file(string $login_file): void {
	if (is_file($login_file)) {
		unlink($login_file);
	}

	$directory = dirname($login_file);

	if (is_dir($directory)) {
		rmdir($directory);
	}
}

/**
 * This function clean's up the local temporary directory after the data
 * transfer has completed, recursively deleting its files and
 * subdirectories but preserving the configured temp-directory root
 * itself. Called from run_export() after an FTP/ncftpput/rsync transfer
 * completes.
 *
 * @arg $export - the export structure
 * @arg $stExportDir  - the temporary directory where files were staged.
 *
 * @param array  $export      Reference to the graph_exports row; used to
 *                            check its configured temp directory so it
 *                            is not itself removed.
 * @param string $stExportDir The temporary directory to clean up.
 *
 * @return void
 */
function export_post_ftp_upload(&$export, $stExportDir) {
	// clean-up after ftp-put
	if ($dh = opendir($stExportDir)) {
		while (($file = readdir($dh)) !== false) {
			$filePath = $stExportDir . '/' . $file;

			// a link is removed, never followed into its target
			if ($file != '.' && $file != '..' && (is_link($filePath) || !is_dir($filePath))) {
				export_log("Removing Local File '" . $file . "'");
				unlink($filePath);
			}

			// if the directory turns out to be a sub-directory, delete it too
			if ($file != '.' && $file != '..' && !is_link($filePath) && is_dir($filePath)) {
				export_log("Removing Local Directory '" . $filePath . "'");
				export_post_ftp_upload($export, $filePath);
			}
		}
		closedir($dh);

		// don't delete the root of the temporary export directory
		if ($export['export_temp_directory'] != $stExportDir) {
			rmdir($stExportDir);
		}
	}
}

/**
 * This function writes a json array of all graphs that lie on a branch
 * within a tree (or the equivalent grouping for a site/host/data-query
 * branch type), to a per-branch .json file used by the exported jstree
 * navigation to lazily load each branch's graph list. Memoizes already-
 * written files (via a static array) so repeated calls for the same
 * branch are a no-op. Called from create_export_directory_structure()
 * while walking a tree's or site's branches during export.
 *
 * @arg $tree_site_id - the tree or site id of the branch
 * @arg $branch_id    - the branch id of the branch
 * @arg $type         - the type of conf file including tree, branch, host, host_gt, host_dq, and host_dqi
 * @arg $host_id      - the host id of any host level tree objects
 * @arg $sub_id       - the sub id of the object passed.  This is either a numeric data point, or a hybrid
 *                      the case of the host_dqi object.
 * @arg $user         - the effective user to use for export, -1 indicates no permission check
 * @arg $export_path  - the location to store the json array configuration file
 *
 * @param int    $tree_site_id The tree or site id of the branch.
 * @param int    $branch_id    The branch id of the branch (used for the
 *                             'branch' type).
 * @param string $type         The type of conf file: 'branch',
 *                             'gtbranch', 'dqbranch', 'site',
 *                             'site_dt', 'site_gt', 'site_dq',
 *                             'site_dqi', 'host', 'host_gt', 'host_dq',
 *                             or 'host_dqi'.
 * @param int    $host_id      The host id, for host-level tree object
 *                             types.
 * @param mixed  $sub_id       An additional sub-identifier whose meaning
 *                             depends on $type (a data query id,
 *                             graph template id, or a
 *                             'dq:index:values' composite string for
 *                             the *_dqi types).
 * @param int    $user         The effective user id for permission
 *                             checks; -1 indicates no permission check.
 * @param string $export_path  The directory to write the resulting
 *                             .json configuration file into.
 *
 * @return int|void The number of graphs written to the json file; returns
 *                  early with no value if the file was already written
 *                  for this branch in this run, or 0 if $export_path
 *                  does not resolve to a real path.
 */
function write_branch_conf($tree_site_id, $branch_id, $type, $host_id, $sub_id, $user, $export_path) {
	static $json_files = [];
	$total_rows        = 0;
	$graph_array       = [];

	$export_path   = realpath($export_path);

	if ($export_path === false) {
		return 0;
	}
	$tree_site_id  = (int) $tree_site_id;
	$branch_id     = (int) $branch_id;
	$host_id       = (int) $host_id;

	if ($type == 'branch') {
		$json_file = $export_path . '/tree_' . $tree_site_id . '_branch_' . $branch_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = db_fetch_assoc_prepared('SELECT DISTINCT local_graph_id
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND parent = ?
			AND local_graph_id > 0
			ORDER BY position', [$tree_site_id, $branch_id]);
	} elseif ($type == 'gtbranch') {
		$json_file = $export_path . '/site_' . $tree_site_id . '_gtbranch_0.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = [];
	} elseif ($type == 'dqbranch') {
		$json_file = $export_path . '/site_' . $tree_site_id . '_gtbranch_0.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = [];
	} elseif ($type == 'site') {
		$json_file = $export_path . '/site_' . $tree_site_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = [];
	} elseif ($type == 'site_dt') {
		$json_file = $export_path . '/site_' . $tree_site_id . '_dt_' . $sub_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = [];
	} elseif ($type == 'site_gt') {
		$json_file = $export_path . '/site_' . $tree_site_id . '_gt_' . $sub_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$devices = array_rekey(db_fetch_assoc_prepared('SELECT id FROM host WHERE site_id = ?', [$tree_site_id]), 'id', 'id');

		if (empty($devices)) {
			$graphs = [];
		} else {
			$graphs = get_allowed_graphs('(gl.host_id IN(' . implode(',', $devices) . ') AND gt.id = ' . $sub_id . ')', 'gtg.title_cache', '', $total_rows, $user);
		}
	} elseif ($type == 'site_dq') {
		$json_file = $export_path . '/site_' . $tree_site_id . '_dq_' . $sub_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$devices = array_rekey(db_fetch_assoc_prepared('SELECT id FROM host WHERE site_id = ?', [$tree_site_id]), 'id', 'id');

		if (empty($devices)) {
			$graphs = [];
		} else {
			$graphs = get_allowed_graphs('(gl.host_id IN(' . implode(',', $devices) . ') AND gl.snmp_query_id = ' . $sub_id . ')', 'gtg.title_cache', '', $total_rows, $user);
		}
	} elseif ($type == 'site_dqi') {
		$parts     = explode(':', $sub_id);
		$dq        = $parts[0];
		$index     = $parts[1];
		$values    = json_decode($parts[2]);
		$nindex    = clean_up_name($parts[1]);
		$json_file = $export_path . '/site_' . $tree_site_id . '_dq_' . $dq . '_dqi_' . $nindex . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$devices = array_rekey(db_fetch_assoc_prepared('SELECT id FROM host WHERE site_id = ?', [$tree_site_id]), 'id', 'id');

		$sql_where = '';

		if (is_array($values) && cacti_sizeof($values)) {
			foreach ($values as $value) {
				// host_id | snmp_index
				$parts = explode('|', $value);
				$sql_where .= ($sql_where != '' ? ' OR ' : ' AND (') . '(host_id = ' . $parts[0] . ' AND snmp_index = ' . db_qstr($parts[1]) . ')';
			}
			$sql_where .= ')';
		}

		if (empty($devices)) {
			$graphs = [];
		} else {
			$graphs = get_allowed_graphs('(gl.host_id IN(' . implode(',', $devices) . ') AND gl.snmp_query_id=' . $dq . $sql_where . ')', 'gtg.title_cache', '', $total_rows, $user);
		}
	} elseif ($type == 'host') {
		$json_file = $export_path . '/host_' . $host_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = get_allowed_graphs('gl.host_id=' . $host_id, 'gtg.title_cache', '', $total_rows, $user);
	} elseif ($type == 'host_gt') {
		$json_file = $export_path . '/host_' . $host_id . '_gt_' . $sub_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = get_allowed_graphs('gl.host_id=' . $host_id . ' AND gl.graph_template_id=' . $sub_id, 'gtg.title_cache', '', $total_rows, $user);
	} elseif ($type == 'host_dq') {
		$json_file = $export_path . '/host_' . $host_id . '_dq_' . $sub_id . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = get_allowed_graphs('gl.host_id=' . $host_id . ' AND gl.snmp_query_id=' . $sub_id, 'gtg.title_cache', '', $total_rows, $user);
	} elseif ($type == 'host_dqi') {
		$parts     = explode(':', $sub_id);
		$dq        = $parts[0];
		$index     = clean_up_name($parts[1]);
		$json_file = $export_path . '/host_' . $host_id . '_dq_' . $dq . '_dqi_' . $index . '.json';

		if (isset($json_files[$json_file])) {
			return;
		}

		$graphs = get_allowed_graphs('gl.host_id=' . $host_id . ' AND gl.snmp_query_id=' . $dq . ' AND gl.snmp_index=' . db_qstr($parts[1]), 'gtg.title_cache', '', $total_rows, $user);
	} else {
		// Unrecognized $type; nothing to write.
		return 0;
	}

	$fp = fopen($json_file, 'w');

	if (is_resource($fp)) {
		if (cacti_sizeof($graphs)) {
			foreach ($graphs as $graph) {
				if ($host_id == 0) {
					if (is_graph_allowed($graph['local_graph_id'], $user)) {
						$graph_array[] = $graph['local_graph_id'];
					}
				} else {
					$graph_array[] = $graph['local_graph_id'];
				}
			}
		}

		fwrite($fp, json_encode($graph_array) . "\n");
		fclose($fp);
	} else {
		cacti_log('Unable to open ' . $json_file);
	}

	$json_files[$json_file] = true;

	return cacti_sizeof($graph_array);
}

/**
 * Creates jstree compatible static tree html. This is a set of unsorted
 * lists that jstree can properly parse into a tree object. Note that
 * this is a reentrant/recursive function that will call itself for each
 * child branch/host. Called from tree_site_export() for each tree in
 * scope for the export, and recursively by itself while descending the
 * tree structure.
 *
 * @arg $export_path  - the location to write the resulting index.html file
 * @arg $tree         - the tree array including information about the tree
 * @arg $parent       - the parent of any branch to be searched
 * @arg $expand_hosts - the setting of expand hosts for the export
 * @arg $user         - the effective user to use for permission checks.  -1 indicated
 *                      no permission check.
 * @arg $jstree       - the html of the jstree compatible unsorted list
 *
 * @param string $export_path  The directory to write the resulting
 *                             index.html file into.
 * @param array  $tree         The tree array including information
 *                             about the tree.
 * @param int    $parent       The parent branch id to search under (0
 *                             for the tree's top level).
 * @param bool   $expand_hosts The export's 'export_expand_hosts'
 *                             setting, controlling whether hosts under
 *                             a branch are expanded inline.
 * @param int    $user         The effective user id for permission
 *                             checks; -1 indicates no permission check.
 * @param string $jstree       The accumulated html of the jstree
 *                             compatible unsorted list built up across
 *                             recursive calls.
 *
 * @return string The jstree compatible unsorted-list html fragment for
 *                this branch (and, at the top-level call, written to
 *                $export_path's index.html).
 */
function export_generate_tree_html($export_path, $tree, $parent, $expand_hosts, $user, $jstree) {
	static $depth = 5;

	$total_rows = 0;

	$jstree .= str_repeat("\t", $depth) . "<ul>\n";

	$depth++;

	write_branch_conf($tree['id'], $parent, 'branch', 0, 0, $user, $export_path);

	$branches = db_fetch_assoc_prepared('SELECT id, title
		FROM graph_tree_items
		WHERE local_graph_id = 0
		AND host_id = 0
		AND graph_tree_id = ?
		AND parent = ?',
		[$tree['id'], $parent]);

	if (cacti_sizeof($branches)) {
		foreach ($branches as $branch) {
			write_branch_conf($tree['id'], $branch['id'], 'branch', 0, 0, $user, $export_path);

			$has_children = db_fetch_cell_prepared('SELECT count(*)
				FROM graph_tree_items
				WHERE graph_tree_id = ?
				AND local_graph_id = 0
				AND parent = ?',
				[$tree['id'], $branch['id']]);

			$jstree .= str_repeat("\t", $depth) . '<li id="tree_' . $tree['id'] . '_branch_' . $branch['id'] . '">' . html_escape($branch['title']);

			if ($has_children) {
				$depth++;
				$jstree .= "\n";

				$jstree = export_generate_tree_html($export_path, $tree, $branch['id'], $expand_hosts, $user, $jstree);

				$depth--;
				$jstree .= str_repeat("\t", $depth) . "</li>\n";
			} else {
				$jstree .= "</li>\n";
			}
		}
	}

	$hosts = db_fetch_assoc_prepared('SELECT DISTINCT host_id, host_grouping_type
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND host_id > 0
		ORDER BY position', [$tree['id'], $parent]);

	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $host) {
			if (is_device_allowed($host['host_id'], $user)) {
				write_branch_conf($tree['id'], $parent, 'host', $host['host_id'], 0, $user, $export_path);

				$host_description = get_host_description($host['host_id']);

				$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . "' data-jstree='{ \"type\" : \"device\" }'>" . html_escape($host_description) . "\n";

				$depth++;

				if ($expand_hosts == 'on') {
					$templates = get_allowed_graph_templates('gl.host_id =' . $host['host_id'], 'name', '', $total_rows, $user);
					$count     = 0;

					if (cacti_sizeof($templates)) {
						if ($host['host_grouping_type'] == 1) {
							foreach ($templates as $template) {
								$total_rows = write_branch_conf($tree['id'], $parent, 'host_gt', $host['host_id'], $template['id'], $user, $export_path);

								if ($total_rows) {
									if ($count == 0) {
										$jstree .= str_repeat("\t", $depth) . "<ul>\n";

										$depth++;
									}
									$count++;

									$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . '_gt_' . $template['id'] . "' data-jstree='{ \"type\" : \"graph_template\" }'>" . html_escape($template['name']) . "</li>\n";
								}
							}

							if ($count) {
								$depth--;
								$jstree .= str_repeat("\t", $depth) . "</ul>\n";
								$depth--;
								$jstree .= str_repeat("\t", $depth) . "</li>\n";
							}
						} else {
							$data_queries = db_fetch_assoc_prepared('SELECT sq.id, sq.name
								FROM snmp_query AS sq
								INNER JOIN host_snmp_query AS hsq
								ON sq.id=hsq.snmp_query_id
								WHERE hsq.host_id = ?',
								[$host['host_id']]);

							$data_queries[] = ['id' => '0', 'name' => __('Non Query Based', 'gexport')];

							foreach ($data_queries as $query) {
								$total_rows = write_branch_conf($tree['id'], $parent, 'host_dq', $host['host_id'], $query['id'], $user, $export_path);

								if ($total_rows && $query['id'] > 0) {
									if ($count == 0) {
										$jstree .= str_repeat("\t", $depth) . "<ul>\n";
										$depth++;
									}
									$count++;

									$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . '_dq_' . $query['id'] . "' data-jstree='{ \"type\" : \"data_query\" }'>" . html_escape($query['name']) . "\n";

									$depth++;
									$jstree .= str_repeat("\t", $depth) . "<ul>\n";

									$depth++;

									$graphs = db_fetch_assoc_prepared('SELECT gl.*
										FROM graph_local AS gl
										WHERE host_id = ?
										AND snmp_query_id = ?',
										[$host['host_id'], $query['id']]);

									$dqi = [];

									foreach ($graphs as $graph) {
										$dqi[$graph['snmp_index']] = $graph['snmp_index'];
									}

									// fetch a list of field names that are sorted by the preferred sort field
									$sort_field_data = get_formatted_data_query_indexes($host['host_id'], $query['id']);

									foreach ($dqi as $i) {
										$total_rows = write_branch_conf($tree['id'], $parent, 'host_dqi', $host['host_id'], $query['id'] . ':' . $i, $user, $export_path);

										if ($total_rows) {
											if (isset($sort_field_data[$i])) {
												$title = $sort_field_data[$i];
											} else {
												$title = $i;
											}
											$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . '_dq_' . $query['id'] . '_dqi_' . clean_up_name($i) . "' data-jstree='{ \"type\" : \"graph\" }'>" . html_escape($title) . "</li>\n";
										}
									}

									$depth--;
									$jstree .= str_repeat("\t", $depth) . "</ul>\n";
									$depth--;
									$jstree .= str_repeat("\t", $depth) . "</li>\n";
								}
							}

							if ($count) {
								$depth--;
								$jstree .= str_repeat("\t", $depth) . "</ul>\n";
								$depth--;
								$jstree .= str_repeat("\t", $depth) . "</li>\n";
							}
						}
					}
				}
			}
		}
	}

	$depth--;

	$jstree .= str_repeat("\t", $depth) . "</ul>\n";

	return $jstree;
}

/**
 * Creates jstree compatible static site html. This is a set of unsorted
 * lists that jstree can properly parse into a tree object. Note that
 * this is a reentrant/recursive function that will call itself for each
 * device-template/data-query branch and host. Called from
 * tree_site_export() for each site in scope for the export, and
 * recursively by itself while descending the site's structure.
 *
 * @arg $export_path  - the location to write the resulting index.html file
 * @arg $site         - the site array including information about the site
 * @arg $parent       - the parent of any branch to be searched
 * @arg $expand_hosts - the setting of expand hosts for the export
 * @arg $user         - the effective user to use for permission checks.  -1 indicated
 *                      no permission check.
 * @arg $jstree       - the html of the jstree compatible unsorted list
 *
 * @param string $export_path  The directory to write the resulting
 *                             index.html file into.
 * @param array  $site         The site array including information
 *                             about the site.
 * @param int    $parent       The parent branch id to search under.
 * @param bool   $expand_hosts The export's 'export_expand_hosts'
 *                             setting, controlling whether hosts under
 *                             a branch are expanded inline.
 * @param int    $user         The effective user id for permission
 *                             checks; -1 indicates no permission check.
 * @param string $jstree       The accumulated html of the jstree
 *                             compatible unsorted list built up across
 *                             recursive calls.
 *
 * @return string The jstree compatible unsorted-list html fragment for
 *                this site/branch (and, at the top-level call, written
 *                to $export_path's index.html).
 */
function export_generate_site_html($export_path, $site, $parent, $expand_hosts, $user, $jstree) {
	static $depth = 5;

	$total_rows = 0;
	$jstree .= str_repeat("\t", $depth) . "<ul>\n";

	$depth++;

	write_branch_conf($site['id'], $parent, 'site', 0, 0, $user, $export_path);

	$gtcount = 0;
	$dqcount = 0;
	$ingt    = false;
	$indq    = false;

	$device_templates = db_fetch_assoc_prepared('SELECT DISTINCT "site_dt" AS type, dt.id, dt.name
		FROM host_template AS dt
		INNER JOIN host AS h
		ON h.host_template_id=dt.id
		WHERE h.site_id = ?', [$site['id']]);

	if (cacti_sizeof($device_templates)) {
		foreach ($device_templates as $branch) {
			write_branch_conf($site['id'], 0, $branch['type'], 0, $branch['id'], $user, $export_path);

			$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . '_dt_' . $branch['id'] . "' data-jstree='{ \"type\" : \"device_template\" }'>" . html_escape($branch['name']) . "\n";
			$depth++;

			$jstree .= str_repeat("\t", $depth) . "<ul>\n";
			$depth++;

			$hosts = db_fetch_assoc_prepared('SELECT DISTINCT id AS host_id, "1" AS host_grouping_type
				FROM host
				WHERE site_id = ?
				AND host_template_id = ?
				ORDER BY description',
				[$site['id'], $branch['id']]);

			if (cacti_sizeof($hosts)) {
				foreach ($hosts as $host) {
					if (is_device_allowed($host['host_id'], $user)) {
						write_branch_conf($site['id'], $parent, 'host', $host['host_id'], 0, $user, $export_path);

						$host_description = get_host_description($host['host_id']);

						$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . "' data-jstree='{ \"type\" : \"device\" }'>" . html_escape($host_description) . "\n";

						$depth++;

						if ($expand_hosts == 'on') {
							$templates = get_allowed_graph_templates('gl.host_id =' . $host['host_id'], 'name', '', $total_rows, $user);
							$count     = 0;

							if (cacti_sizeof($templates)) {
								foreach ($templates as $template) {
									$total_rows = write_branch_conf($site['id'], $parent, 'host_gt', $host['host_id'], $template['id'], $user, $export_path);

									if ($total_rows) {
										if ($count == 0) {
											$jstree .= str_repeat("\t", $depth) . "<ul>\n";

											$depth++;
										}
										$count++;

										$jstree .= str_repeat("\t", $depth) . "<li id='host_" . $host['host_id'] . '_gt_' . $template['id'] . "' data-jstree='{ \"type\" : \"graph_template\" }'>" . html_escape($template['name']) . "</li>\n";
									}
								}

								if ($count) {
									$depth--;
									$jstree .= str_repeat("\t", $depth) . "</ul>\n";
									$depth--;
									$jstree .= str_repeat("\t", $depth) . "</li>\n";
								}
							}
						} else {
							$depth--;
							$jstree .= str_repeat("\t", $depth) . "</li>\n";
						}
					}
				}
			}

			$depth--;
			$jstree .= str_repeat("\t", $depth) . "</ul>\n";
			$depth--;
			$jstree .= str_repeat("\t", $depth) . "</li>\n";
		}
	}

	$graph_templates = db_fetch_assoc_prepared('SELECT DISTINCT "site_gt" AS type, gt.id, gt.name
		FROM graph_templates AS gt
		INNER JOIN graph_local AS gl
		ON gl.graph_template_id = gt.id
		INNER JOIN host AS h
		ON h.id = gl.host_id
		WHERE h.site_id = ?
		ORDER BY gt.name', [$site['id']]);

	if (cacti_sizeof($graph_templates)) {
		$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . "_gtbranch_0' data-jstree='{ \"type\" : \"graph_template_anchor\" }'>" . __('Graph Templates', 'gexport') . "\n";
		$depth++;
		$jstree .= str_repeat("\t", $depth) . "<ul>\n";
		$depth++;

		write_branch_conf($site['id'], 0, 'gtbranch', 0, 0, $user, $export_path);

		foreach ($graph_templates as $branch) {
			if (is_graph_template_allowed($branch['id'], $user)) {
				$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . '_gt_' . $branch['id'] . "' data-jstree='{ \"type\" : \"graph_template\" }'>" . html_escape($branch['name']) . "</li>\n";
				write_branch_conf($site['id'], 0, $branch['type'], 0, $branch['id'], $user, $export_path);
			}
		}

		$depth--;
		$jstree .= str_repeat("\t", $depth) . "</ul>\n";
		$depth--;
		$jstree .= str_repeat("\t", $depth) . "</li>\n";
	}

	$data_queries = db_fetch_assoc_prepared('SELECT DISTINCT "site_dq" AS type, dq.id, dq.name
		FROM snmp_query AS dq
		INNER JOIN graph_local AS gl
		ON dq.id=gl.snmp_query_id
		INNER JOIN host AS h
		ON h.id = gl.host_id
		WHERE h.site_id = ?', [$site['id']]);

	if (cacti_sizeof($data_queries)) {
		$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . "_dqbranch_0' data-jstree='{ \"type\" : \"data_query_anchor\" }'>" . __('Data Queries', 'gexport') . "\n";
		$depth++;
		$jstree .= str_repeat("\t", $depth) . "<ul>\n";
		$depth++;

		write_branch_conf($site['id'], 0, 'dqbranch', 0, 0, $user, $export_path);

		foreach ($data_queries as $branch) {
			$total_rows = write_branch_conf($site['id'], 0, 'site_dq', 0, $branch['id'], $user, $export_path);

			if ($total_rows) {
				$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . '_dq_' . $branch['id'] . "' data-jstree='{ \"type\" : \"data_query\" }'>" . html_escape($branch['name']) . "\n";
				$depth++;

				$jstree .= str_repeat("\t", $depth) . "<ul>\n";
				$depth++;

				$graphs = db_fetch_assoc_prepared('SELECT gl.*
					FROM graph_local AS gl
					INNER JOIN host AS h
					ON gl.host_id=h.id
					WHERE h.site_id = ?
					AND snmp_query_id = ?',
					[$site['id'], $branch['id']]);

				$sort_field_data = [];

				$dqi = [];

				foreach ($graphs as $graph) {
					if (!isset($sort_field_data[$graph['host_id']])) {
						$sort_field_data[$graph['host_id']] = get_formatted_data_query_indexes($graph['host_id'], $branch['id']);
					}

					if (isset($sort_field_data[$graph['host_id']][$graph['snmp_index']])) {
						$index = $sort_field_data[$graph['host_id']][$graph['snmp_index']];
						$value = $graph['host_id'] . '|' . $graph['snmp_index'];

						$dqi[$index][] = $value;
					}
				}

				foreach ($dqi as $index => $values) {
					$values     = json_encode($values);
					$total_rows = write_branch_conf($site['id'], 0, 'site_dqi', 0, $branch['id'] . ':' . $index . ':' . $values, $user, $export_path);

					if ($total_rows) {
						$jstree .= str_repeat("\t", $depth) . "<li id='site_" . $site['id'] . '_dq_' . $branch['id'] . '_dqi_' . clean_up_name($index) . "' data-jstree='{ \"type\" : \"graph\" }'>" . html_escape($index) . "</li>\n";
					}
				}

				$depth--;
				$jstree .= str_repeat("\t", $depth) . "</ul>\n";
				$depth--;
				$jstree .= str_repeat("\t", $depth) . "</li>\n";
			}
		}

		$depth--;
		$jstree .= str_repeat("\t", $depth) . "</ul>\n";
		$depth--;
		$jstree .= str_repeat("\t", $depth) . "</li>\n";
	}

	$depth--;

	$jstree .= str_repeat("\t", $depth) . "</ul>\n";

	return $jstree;
}

/**
 * The first of a series of functions that are designed to create the
 * jstree in html, and present the graphs within the tree into static
 * configuration files that will hold the graphs to be rendered. Builds
 * the top-level jstree HTML (including a small inline script exposing
 * display settings to client-side JavaScript) for each allowed tree or
 * site in scope, delegating branch-level generation to
 * export_generate_tree_html()/export_generate_site_html(), then writes
 * the result into the export directory's index.html using the plugin's
 * website.template. Called from exporter() after graphs have been
 * exported.
 *
 * @arg $export       - the export item data structure
 * @arg $export_path  - the location to write the resulting index.html file
 *
 * @param array  $export      Reference to the graph_exports row
 *                            describing the tree/site scope and display
 *                            settings.
 * @param string $export_path The directory to write the resulting
 *                            index.html file into.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the website.template file.
 */
function tree_site_export(&$export, $export_path) {
	global $config;

	// Define javascript global variables for form elements
	$jstree     = str_repeat("\t", 4) . "<script type='text/javascript' " . plugin_gexport_csp_nonce() . ">\n";
	$jstree    .= str_repeat("\t", 5) . 'var columnsPerRow=' . (int) $export['graph_columns'] . ";\n";
	$jstree    .= str_repeat("\t", 5) . 'var graphsPerPage=' . (int) $export['graph_perpage'] . ";\n";
	$jstree    .= str_repeat("\t", 5) . "var thumbnails=" . ($export['graph_thumbnails'] == 'on' ? 'true':'false') . ";\n";
	$jstree    .= str_repeat("\t", 5) . 'var theme=' . json_encode(gexport_valid_theme($export['export_theme'])) . ";\n";
	$jstree    .= str_repeat("\t", 4) . "</script>\n";

	$jstree .= str_repeat("\t", 4) . "<div id='jstree'><ul>\n";
	$user       = $export['export_effective_user'];
	$ntree      = [];
	$sql_where  = '';
	$total_rows = 0;
	$parent     = 0;

	if ($user == 0) {
		$user = -1;
	}

	if ($export['export_presentation'] == 'tree') {
		$trees = gexport_sanitize_id_list($export['graph_tree']);

		// '0' is the "All Trees" selection; a selection with no valid id matches no tree.
		if ($trees != '' && $trees != '0') {
			$sql_where = 'gt.id IN(' . $trees . ')';
		}

		$trees = $trees != '' ? get_allowed_trees(false, false, $sql_where, 'name', '', $total_rows, $user) : [];
		$trees = is_array($trees) ? $trees : [];

		if (cacti_sizeof($trees)) {
			foreach ($trees as $tree) {
				$jstree .= str_repeat("\t", 4) . "<li id='tree_" . $tree['id'] . "' data-jstree='{ \"type\" : \"tree\" }'>" . html_escape(get_tree_name($tree['id'])) . "\n";
				$jstree = export_generate_tree_html($export_path, $tree, $parent, $export['export_expand_hosts'], $user, $jstree);
				$jstree .= str_repeat("\t", 4) . "</li>\n";
			}
		}
	} else {
		$sites = gexport_sanitize_id_list($export['graph_site']);

		if ($sites != '0') {
			$sites = explode(',', $sites);
		} else {
			$sites = array_rekey(db_fetch_assoc('SELECT id FROM sites ORDER BY name'), 'id', 'id');
		}

		if (cacti_sizeof($sites)) {
			foreach ($sites as $site_id) {
				$site_data = db_fetch_row_prepared('SELECT * FROM sites WHERE id = ?', [$site_id]);
				$site_data = is_array($site_data) ? $site_data : [];

				if (cacti_sizeof($site_data)) {
					$jstree .= str_repeat("\t", 4) . "<li id='site_" . $site_id . "' data-jstree='{ \"type\" : \"site\" }'>" . html_escape($site_data['name']) . "\n";
					$jstree  = export_generate_site_html($export_path, $site_data, $parent, $export['export_expand_hosts'], $user, $jstree);
					$jstree .= str_repeat("\t", 4) . "</li>\n";
				}
			}
		}
	}

	if ($jstree != '') {
		$jstree .= str_repeat("\t", 3) . "</ul></div>\n";

		$website = file_get_contents($config['base_path'] . '/plugins/gexport/website.template');
		$website = is_string($website) ? $website : '';
		$website = str_replace('TREEDATA', $jstree, $website);

		$fp = fopen($export_path . '/index.html', 'w');

		if (is_resource($fp)) {
			fwrite($fp, $website);
			fclose($fp);
		}
	}
}

/**
 * Builds the export directory structure and copies graphics and
 * treeview scripts to those directories: creates the js/, js/images/,
 * images/, fonts/, css/, css/images/, webfonts/, and svgs/
 * subdirectories under the export path and copies the configured
 * theme's images/fonts/icons into them. Calls export_fatal() (which
 * exits) if any subdirectory cannot be created. Called from exporter()
 * before graphs are exported.
 *
 * @arg $root_path   - the directory where Cacti is installed
 * @arg $export_path - the export directory where graphs will either be staged or located.
 *
 * @param array  $export      Reference to the graph_exports row; used
 *                            for its configured display theme and for
 *                            fatal-error reporting.
 * @param string $root_path   The directory where Cacti is installed.
 * @param string $export_path The export directory to build the
 *                            supporting directory structure under.
 *
 * @return void
 */
function create_export_directory_structure(&$export, $root_path, $export_path) {
	$theme = gexport_valid_theme($export['export_theme']);

	// create the treeview sub-directory
	if (!is_dir("$export_path/js")) {
		if (!mkdir("$export_path/js", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/js failed.  Can not continue');
		}
	}

	if (!is_dir("$export_path/js/images")) {
		if (!mkdir("$export_path/js/images", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/js/images failed.  Can not continue');
		}
	}

	// create the images sub-directory
	if (!is_dir("$export_path/images")) {
		if (!mkdir("$export_path/images", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/images failed.  Can not continue');
		}
	}

	// create the images sub-directory
	if (!is_dir("$export_path/fonts")) {
		if (!mkdir("$export_path/fonts", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/fonts failed.  Can not continue');
		}
	}

	// create the images sub-directory
	if (!is_dir("$export_path/css")) {
		if (!mkdir("$export_path/css", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/css failed.  Can not continue');
		}
	}

	if (!is_dir("$export_path/css/default")) {
		if (!mkdir("$export_path/css/default", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/css/default failed.  Can not continue');
		}
	}

	if (!is_dir("$export_path/css/images")) {
		if (!mkdir("$export_path/css/images", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/css/images failed.  Can not continue');
		}
	}

	// create the graphs sub-directory
	if (!is_dir("$export_path/graphs")) {
		if (!mkdir("$export_path/graphs", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/graphs failed.  Can not continue');
		}
	}

	if (!is_dir("$export_path/webfonts")) {
		if (!mkdir("$export_path/webfonts", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/webfonts failed.  Can not continue');
		}
	}

	if (!is_dir("$export_path/svgs")) {
		if (!mkdir("$export_path/svgs", 0755, true)) {
			export_fatal($export, 'Create directory ' . $export_path . '/svgs failed.  Can not continue');
		}
	}

	// java scripts for the tree
	gexport_copy_asset("$root_path/include/js/jquery.js", "$export_path/js/jquery.js");
	gexport_copy_asset("$root_path/include/js/jquery-ui.js", "$export_path/js/jquery-ui.js");
	gexport_copy_asset("$root_path/include/js/jquery.tablesorter.js", "$export_path/js/jquery.tablesorter.js");
	gexport_copy_asset("$root_path/include/js/jstree.js", "$export_path/js/jstree.js");
	gexport_copy_asset("$root_path/include/js/jquery.cookie.js", "$export_path/js/jquery.cookie.js");
	gexport_copy_asset("$root_path/include/js/js.storage.js", "$export_path/js/js.storage.js");
	gexport_copy_asset("$root_path/include/js/jquery.ui.touch.punch.js", "$export_path/js/jquery.ui.touch.punch.js");
	gexport_copy_asset("$root_path/include/js/pace.js", "$export_path/js/pace.js");
	gexport_copy_asset("$root_path/include/layout.js", "$export_path/js/layout.js");

	$csrf_dir = file_exists("$root_path/include/vendor/csrf/csrf-magic.js") ? 'include/vendor/csrf' : 'include/csrf';
	gexport_copy_asset("$root_path/$csrf_dir/csrf-magic.js", "$export_path/js/csrf-magic.js");
	gexport_copy_asset("$root_path/include/themes/$theme/main.js", "$export_path/js/main.js");

	// css
	gexport_copy_asset("$root_path/include/themes/$theme/main.css", "$export_path/css/main.css");
	gexport_copy_asset("$root_path/include/themes/$theme/jquery-ui.css", "$export_path/css/jquery-ui.css");
	gexport_copy_asset("$root_path/include/themes/$theme/default/style.css", "$export_path/css/default/style.css");
	gexport_copy_asset("$root_path/include/themes/$theme/pace.css", "$export_path/css/pace.css");
	gexport_copy_asset("$root_path/include/fa/css/all.css", "$export_path/css/all.css");

	// fonts
	gexport_copy_asset("$root_path/include/fa/webfonts/fa-solid-900.ttf", "$export_path/webfonts/fa-solid-900.ttf");
	gexport_copy_asset("$root_path/include/fa/webfonts/fa-solid-900.woff", "$export_path/webfonts/fa-solid-900.woff");
	gexport_copy_asset("$root_path/include/fa/webfonts/fa-solid-900.woff2", "$export_path/webfonts/fa-solid-900.woff2");

	// images for html
	gexport_copy_asset("$root_path/images/favicon.ico", "$export_path/images/favicon.ico");

	gexport_copy_asset("$root_path/images/tree.png", "$export_path/images/tree.png");
	gexport_copy_asset("$root_path/images/server.png", "$export_path/images/server.png");
	gexport_copy_asset("$root_path/images/server_chart_curve.png", "$export_path/images/server_chart_curve.png");
	gexport_copy_asset("$root_path/images/server_chart.png", "$export_path/images/server_chart.png");
	gexport_copy_asset("$root_path/images/server_dataquery.png", "$export_path/images/server_dataquery.png");
	gexport_copy_asset("$root_path/images/site.png", "$export_path/images/site.png");
	gexport_copy_asset("$root_path/images/device_template.png", "$export_path/images/device_template.png");
	gexport_copy_asset("$root_path/images/server_table.png", "$export_path/images/server_table.png");
	gexport_copy_asset("$root_path/images/server_graph_template.png", "$export_path/images/server_graph_template.png");
	gexport_copy_asset("$root_path/include/themes/$theme/images/cacti_logo.svg", "$export_path/images/cacti_logo.svg");

	// jstree theme files
	$files = ['32px.png', '40px.png', 'style.css', 'throbber.gif'];

	foreach ($files as $file) {
		gexport_copy_asset("$root_path/include/themes/$theme/default/$file", "$export_path/css/default/$file");
	}

	$directory   = "$root_path/include/themes/$theme/images";
	$glob_result = glob("$directory/*.*");
	$directory   = array_diff(is_array($glob_result) ? $glob_result : [], ["$directory/.", "$directory/.."]);

	foreach ($directory as $file) {
		$file = basename($file);
		copy("$root_path/include/themes/$theme/images/$file", "$export_path/css/images/$file");
	}

	$directory   = "$root_path/include/fa/webfonts";
	$glob_result = glob("$directory/*.*");
	$directory   = array_diff(is_array($glob_result) ? $glob_result : [], ["$directory/.", "$directory/.."]);

	foreach ($directory as $file) {
		$file = basename($file);
		copy("$root_path/include/fa/webfonts/$file", "$export_path/webfonts/$file");
	}

	$directory   = "$root_path/include/fa/svgs";
	$glob_result = glob("$directory/*.*");
	$directory   = array_diff(is_array($glob_result) ? $glob_result : [], ["$directory/.", "$directory/.."]);

	foreach ($directory as $file) {
		$file = basename($file);
		copy("$root_path/include/fa/svgs/$file", "$export_path/svgs/$file");
	}
}

/**
 * Copies one Cacti web asset into the export. Distribution packages such as
 * Debian and Ubuntu leave out some of the bundled fonts and stylesheets, so a
 * missing source is skipped with a debug message instead of a PHP warning.
 * Called from create_export_directory_structure() for every asset.
 *
 * @param string $source The asset path inside the Cacti install.
 * @param string $target The destination path inside the export.
 *
 * @return bool True when the asset was copied, false when it was missing or
 *              the copy failed.
 */
function gexport_copy_asset(string $source, string $target): bool {
	if (!is_file($source) || !is_readable($source)) {
		export_debug("Skipping missing asset '" . $source . "'");

		return false;
	}

	return copy($source, $target);
}

/**
 * A simple function to return the host description of a host. Called
 * while building the jstree html to label host-level tree nodes.
 *
 * @arg $host_id - the id of the host in question
 *
 * @param int $host_id The id of the host in question.
 *
 * @return string|false The host's description, or false if not found.
 */
function get_host_description($host_id) {
	return db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$host_id]);
}

/**
 * A simple function to return the tree name of a tree. Called from
 * tree_site_export() to label a tree's top-level jstree node.
 *
 * @arg $tree_id - the id of the tree in question
 *
 * @param int $tree_id The id of the tree in question.
 *
 * @return string|false The tree's name, or false if not found.
 */
function get_tree_name($tree_id) {
	return db_fetch_cell_prepared('SELECT name FROM graph_tree WHERE id = ?', [$tree_id]);
}

/**
 * Delete the directory pointed to by the $path variable, recursively
 * removing writable files and subdirectories. Currently unused/dead
 * code: not called from anywhere else in this file.
 *
 * @arg $path   - the directory to delete or clean
 * @arg $deldir - (optional parameter, true as default) delete the directory (true) or just clean it (false)
 *
 * @param string $path   The directory to delete or clean.
 * @param bool   $deldir Whether to also remove the directory itself
 *                       (true) or just empty it (false); defaults to
 *                       true.
 *
 * @return void
 */
function del_directory($path, $deldir = true) {
	// check if the directory name have a '/' at the end, add if not
	if ($path[strlen($path) - 1] != '/') {
		$path .= '/';
	}

	// cascade through the directory structure(s) until they are all delected
	if (is_dir($path)) {
		$d = opendir($path);

		if ($d !== false) {
			while ($f = readdir($d)) {
				if ($f != '.' && $f != '..') {
					$rf = $path . $f;

					// if it is a directory, recursive call to the function
					if (is_dir($rf)) {
						del_directory($rf);
					} elseif (is_file($rf) && is_writable($rf)) {
						unlink($rf);
					}
				}
			}
			closedir($d);
		}

		// if $deldir is true, remove the directory
		if ($deldir && is_writable($path)) {
			rmdir($path);
		}
	}
}

/**
 * Simple function to check for the existence of a file and remove it.
 * Called from export_graph_files() to remove a previously exported
 * graph's HTML file before regenerating it.
 *
 * @arg $filename - the file to remove.
 *
 * @param string $filename The file to remove.
 *
 * @return void
 */
function check_remove($filename) {
	if (file_exists($filename) && is_writable($filename)) {
		unlink($filename);
	}
}
