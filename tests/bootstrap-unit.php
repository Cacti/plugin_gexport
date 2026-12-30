<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * gexport's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version     = trim((string) file_get_contents($version));
$expected_version  = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * gexport's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls'] = array();
$GLOBALS['__test_db_fixtures'] = array();
$GLOBALS['__test_allowed_trees'] = [];
$GLOBALS['__test_allowed_graphs'] = [];
$GLOBALS['__test_allowed_graph_calls'] = [];
$GLOBALS['__test_allowed_tree_calls'] = [];

if (!function_exists('gexport_test_mock_db')) {
	function gexport_test_mock_db($fn, $match, $result) {
		$GLOBALS['__test_db_fixtures'][] = array('fn' => $fn, 'match' => $match, 'result' => $result);
	}
}

if (!function_exists('gexport_test_reset_db_mocks')) {
	function gexport_test_reset_db_mocks() {
		$GLOBALS['__test_db_fixtures'] = array();
	}
}

if (!function_exists('gexport_test_db_result')) {
	function gexport_test_db_result($fn, $sql, $params, $default) {
		foreach (array_reverse($GLOBALS['__test_db_fixtures']) as $fixture) {
			if ($fixture['fn'] !== $fn) {
				continue;
			}

			$match = $fixture['match'];

			if (is_callable($match)) {
				if (!$match($sql, $params)) {
					continue;
				}
			} elseif (strpos($sql, $match) === false) {
				continue;
			}

			$result = $fixture['result'];

			return is_callable($result) ? $result($sql, $params) : $result;
		}

		return $default;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());
		return true;
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params);
		return true;
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		return gexport_test_db_result('db_fetch_assoc', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		return gexport_test_db_result('db_fetch_assoc_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql) {
		return gexport_test_db_result('db_fetch_row', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array()) {
		return gexport_test_db_result('db_fetch_row_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql) {
		return gexport_test_db_result('db_fetch_cell', $sql, array(), '');
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return gexport_test_db_result('db_fetch_cell_prepared', $sql, $params, '');
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return gexport_test_db_result('db_column_exists', $table . '.' . $column, array(), false);
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table) {
		return gexport_test_db_result('db_table_exists', $table, array(), false);
	}
}

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_update_table', 'table' => $table, 'data' => $data);
		return true;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'plugin' => $plugin, 'table' => $table, 'data' => $data);
		return true;
	}
}

$GLOBALS['__test_registered_hooks'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $subtype = '') {
		$GLOBALS['__test_registered_hooks'][] = array(
			'name'     => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
		);

		return true;
	}
}

$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled) {
		$GLOBALS['__test_registered_realms'][] = array(
			'name'        => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);

		return true;
	}
}

if (!function_exists('cacti_version_compare')) {
	function cacti_version_compare($a, $b, $op) {
		return version_compare((string) $a, (string) $b, $op);
	}
}

if (!function_exists('api_plugin_is_enabled')) {
	function api_plugin_is_enabled($plugin) {
		return true;
	}
}

$GLOBALS['__test_enabled_hooks_calls'] = array();

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['__test_enabled_hooks_calls'][] = $plugin;

		return true;
	}
}

if (!function_exists('get_current_page')) {
	function get_current_page() {
		return isset($GLOBALS['__test_current_page']) ? $GLOBALS['__test_current_page'] : '';
	}
}

if (!function_exists('test_set_current_page')) {
	function test_set_current_page($page) {
		$GLOBALS['__test_current_page'] = $page;
	}
}

$GLOBALS['__test_exec_calls'] = array();

if (!function_exists('exec_background')) {
	function exec_background($command, $args = '') {
		$GLOBALS['__test_exec_calls'][] = array('command' => $command, 'args' => $args);
	}
}

$GLOBALS['__test_config_options'] = array();

if (!function_exists('test_set_config_option')) {
	function test_set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		if (array_key_exists($name, $GLOBALS['__test_config_options'])) {
			return $GLOBALS['__test_config_options'][$name];
		}

		return '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	// Like Cacti: the last argument is the text domain and any others fill the format.
	function __($text, ...$args) {
		if (count($args) > 1) {
			array_pop($args);

			return vsprintf($text, $args);
		}

		return $text;
	}
}

if (!function_exists('__esc')) {
	function __esc($text, $domain = '') {
		return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('get_allowed_trees')) {
	function get_allowed_trees($edit = false, $return_sql = false, $sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
		$GLOBALS['__test_allowed_tree_calls'][] = [
			'sql_where' => $sql_where,
			'user_id'   => $user_id,
		];

		return $GLOBALS['__test_allowed_trees'];
	}
}

/*
 * RRDtool graphing stubs for export_graph_files(): each graph request is
 * recorded so tests can see which files were asked for.
 */
$GLOBALS['__test_rrd_graphs'] = [];
$GLOBALS['__test_graph_rras'] = [];

if (!function_exists('rrd_init')) {
	function rrd_init($output_to_term = true) {
		return false;
	}
}

if (!function_exists('rrd_close')) {
	function rrd_close($rrdtool_pipe) {
	}
}

if (!function_exists('rrdtool_function_graph')) {
	function rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, $rrdtool_pipe = false, &$xport_meta = [], $user = 0) {
		$GLOBALS['__test_rrd_graphs'][] = [
			'file'  => $graph_data_array['export_filename'],
			'theme' => $graph_data_array['graph_theme'] ?? '',
		];

		return true;
	}
}

if (!function_exists('get_graph_title')) {
	function get_graph_title($local_graph_id = 0) {
		return $GLOBALS['__test_graph_title'] ?? 'Graph ' . $local_graph_id;
	}
}

if (!function_exists('get_associated_rras')) {
	function get_associated_rras($local_graph_id, $sql_where = '') {
		return $GLOBALS['__test_graph_rras'];
	}
}

/*
 * Permission and data query helpers used while building the exported tree and
 * site navigation. Everything is allowed unless a test says otherwise.
 */
$GLOBALS['__test_graph_templates'] = [];
$GLOBALS['__test_dq_indexes']      = [];

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($host_id, $user = 0) {
		return true;
	}
}

if (!function_exists('is_graph_allowed')) {
	function is_graph_allowed($local_graph_id, $user = 0) {
		return true;
	}
}

if (!function_exists('is_graph_template_allowed')) {
	function is_graph_template_allowed($graph_template_id, $user = 0) {
		return true;
	}
}

if (!function_exists('get_allowed_graph_templates')) {
	function get_allowed_graph_templates($sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user = 0, $graph_template_id = 0) {
		return $GLOBALS['__test_graph_templates'];
	}
}

if (!function_exists('get_formatted_data_query_indexes')) {
	function get_formatted_data_query_indexes($host_id, $data_query_id) {
		return $GLOBALS['__test_dq_indexes'];
	}
}

if (!function_exists('clean_up_name')) {
	function clean_up_name($string) {
		return preg_replace('/[^A-Za-z0-9_]/', '_', (string) $string);
	}
}

if (!function_exists('db_qstr')) {
	function db_qstr($string) {
		return "'" . addslashes((string) $string) . "'";
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string, $quote = true) {
		return escapeshellarg((string) $string);
	}
}

/*
 * Reads a secret password field the way Cacti's form_secret_value() does, so
 * gexport_submitted_password() can be tested with and without that support.
 */
if (!function_exists('gexport_test_secret_reader')) {
	function gexport_test_secret_reader($field_name, $stored) {
		$submitted = (string) get_nfilter_request_var($field_name);

		return $submitted !== '' ? $submitted : (string) $stored;
	}
}

if (!function_exists('get_allowed_graphs')) {
	function get_allowed_graphs($sql_where = '', $sql_order = 'gtg.title_cache', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_id = 0) {
		$GLOBALS['__test_allowed_graph_calls'][] = [
			'sql_where' => $sql_where,
			'user_id'   => $user_id,
		];

		return $GLOBALS['__test_allowed_graphs'];
	}
}

if (!function_exists('array_rekey')) {
	function array_rekey($rows, $key, $value) {
		$rekeyed = [];

		if (is_array($rows)) {
			foreach ($rows as $row) {
				$rekeyed[$row[$key]] = $row[$value];
			}
		}

		return $rekeyed;
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return true;
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return '';
	}
}

$GLOBALS['__test_request'] = array();

if (!function_exists('db_get_table_column_types')) {
	function db_get_table_column_types($table, $db_conn = false) {
		return $GLOBALS['__test_column_types'][$table] ?? false;
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]);
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('get_filter_request_var')) {
	function get_filter_request_var($name) {
		return '';
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_HIGH')) {
	define('POLLER_VERBOSITY_HIGH', 4);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!function_exists('plugin_test_read_source')) {
	function plugin_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

/**
 * Load a plugin source file at global scope.
 *
 * Some plugin files define data as file-scope variables that the rest of
 * the plugin reads as globals, and they read $config while doing so.
 * Requiring them from inside a method would make both halves of that
 * method-local, so the require happens here and any variable the file
 * introduced is published to $GLOBALS.
 *
 * @param string $path Absolute path to the file.
 *
 * @return void
 */
function gexport_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}
