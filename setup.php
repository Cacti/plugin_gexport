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

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_gexport_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Installs the Graph Export plugin: registers its Cacti hooks
 * (config_arrays, draw_navigation_text, poller_bottom), registers its
 * gexport.php realm, and creates its database tables. Invoked by Cacti's
 * plugin architecture when an administrator installs this plugin from
 * Console > Plugin Management.
 *
 * @return void
 */
function plugin_gexport_install() {
	global $config;

	// graph setup all arrays needed for automation
	api_plugin_register_hook('gexport', 'config_arrays',        'gexport_config_arrays',        'setup.php');
	api_plugin_register_hook('gexport', 'draw_navigation_text', 'gexport_draw_navigation_text', 'setup.php');
	api_plugin_register_hook('gexport', 'poller_bottom',        'gexport_poller_bottom',        'setup.php');

	api_plugin_register_realm('gexport', 'gexport.php', __('Export Cacti Graphs Settings', 'gexport'), 1);

	require_once($config['base_path'] . '/plugins/gexport/includes/database.php');

	gexport_setup_table();
}

/**
 * Uninstalls the Graph Export plugin, dropping its graph_exports and
 * graph_exports_tasks tables. Invoked by Cacti's plugin architecture
 * when an administrator uninstalls this plugin from Console > Plugin
 * Management.
 *
 * @return bool Always returns true.
 */
function plugin_gexport_uninstall() {
	global $config;

	require_once($config['base_path'] . '/plugins/gexport/includes/database.php');

	gexport_drop_tables();

	return true;
}

/**
 * Verifies the plugin's configuration; currently a no-op placeholder.
 * Invoked by Cacti's plugin architecture on relevant page loads.
 *
 * @return bool Always returns true.
 */
function plugin_gexport_check_config() {
	return true;
}

/**
 * Reads this plugin's INFO file and returns its [info] section. Used by
 * Cacti's plugin architecture via the api_plugin_version hook, and
 * internally by gexport_check_upgrade() and poller_export.php's
 * display_version() to detect/report the plugin's version.
 *
 * @return array The parsed [info] section of the plugin's INFO file (keys
 *               such as name, version, author, homepage, longname).
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the plugin's base path.
 */
function plugin_gexport_version() {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/gexport/INFO', true);

	return isset($info['info']) && is_array($info['info']) ? $info['info'] : [];
}

/**
 * Hook implementation for Cacti's 'poller_bottom' filter. On the primary
 * poller, when at least one graph export configuration is enabled,
 * launches poller_export.php as a background process to perform this
 * cycle's graph exports. Called by Cacti's poller via
 * api_plugin_hook('poller_bottom', ...) at the end of each polling cycle.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the PHP binary and this plugin's poller script,
 *                        and to check the current poller_id.
 */
function gexport_poller_bottom() {
	global $config;

	// graph export
	if ($config['poller_id'] == 1) {
		$exports = db_fetch_assoc('SELECT * FROM graph_exports WHERE enabled="on"');

		if (sizeof($exports)) {
			$command_string = read_config_option('path_php_binary');
			$extra_args     = '-q "' . $config['base_path'] . '/plugins/gexport/poller_export.php"';
			exec_background($command_string, $extra_args);
		}
	}
}

/**
 * Detects whether the installed plugin_config version differs from this
 * plugin's INFO file version and, if so, re-enables its hooks (to pick
 * up any newly added ones), applies a series of version-gated
 * graph_exports/graph_exports_tasks schema migrations, and updates the
 * stored plugin_config record. Only runs on plugins.php/gexport.php.
 * Called from gexport_config_arrays() on every relevant page load.
 *
 * @return void
 *
 * @global array  $config           Cacti global configuration array;
 *                                   used to load database.php/
 *                                   functions.php.
 * @global object $database_default Cacti's default database connection
 *                                   handle (unused directly here;
 *                                   declared for parity with other
 *                                   database-touching functions in this
 *                                   file).
 */
function gexport_check_upgrade() {
	global $config, $database_default;

	require_once($config['library_path'] . '/database.php');
	require_once($config['library_path'] . '/functions.php');
	require_once($config['base_path'] . '/plugins/gexport/includes/database.php');

	// Let's only run this check if we are on a page that actually needs the data
	$files = ['plugins.php', 'gexport.php'];

	if (!in_array(get_current_page(), $files, true)) {
		return;
	}

	$info    = plugin_gexport_version();

	if (empty($info['version']) || empty($info['longname']) || empty($info['author']) || empty($info['homepage']) || empty($info['name'])) {
		cacti_log('ERROR: gexport plugin INFO file is missing required fields, skipping upgrade check', false, 'GEXPORT');

		return;
	}

	$current = $info['version'];
	$old     = db_fetch_cell("SELECT version FROM plugin_config WHERE directory='gexport'");

	if (cacti_version_compare($old,$current,'<')) {
		if (api_plugin_is_enabled('gexport')) {
			// may sound ridiculous, but enables new hooks
			api_plugin_enable_hooks('gexport');
		}

		// db_update_table() diffs the live schema against each table definition
		// and issues the exact ALTER (or creates the table when missing); the one
		// column rename is applied as a guarded pre-step inside this helper.
		gexport_upgrade_tables();

		db_execute_prepared('UPDATE plugin_config
			SET version = ?, name = ?, author = ?, webpage = ?
			WHERE directory = ?',
			[$info['version'], $info['longname'], $info['author'], $info['homepage'], $info['name']]);

		// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
		gexport_prune_files();
	}
}

/**
 * Verifies that this plugin's PHP/Cacti dependencies are met; currently
 * always reports success. Invoked by Cacti's plugin architecture before
 * enabling the plugin.
 *
 * @return bool Always returns true.
 */
function gexport_check_dependencies() {
	return true;
}

/**
 * Hook implementation for Cacti's 'config_arrays' filter. Triggers this
 * plugin's database upgrade check, discovers available Cacti themes,
 * resolves the system temp directory, and defines the Export edit form's
 * field set (presentation/theme/tree/site selection, graph sizing,
 * timing, and remote-delivery/SCP options). Called by Cacti core via
 * api_plugin_hook('config_arrays', ...) while building the navigation
 * menu.
 *
 * @return void
 *
 * @global array $menu               Cacti's registered admin menu;
 *                                    appended with this plugin's
 *                                    'Graph Export' entry under
 *                                    'Utilities'.
 * @global array $fields_export_edit Populated here with the Export edit
 *                                    form's field definitions, used by
 *                                    gexport.php's edit form.
 * @global array $messages           Populated here (from the session)
 *                                    with a pending flash message for
 *                                    the Export edit form, when one is
 *                                    set.
 * @global array $config             Cacti global configuration array;
 *                                    used to discover installed themes.
 * @global array $graphs_per_page    Reserved/declared for parity with
 *                                    other config_arrays hook
 *                                    implementations; not used directly
 *                                    here.
 */
function gexport_config_arrays() {
	global $menu, $fields_export_edit, $messages, $config, $graphs_per_page;

	// perform database upgrade, if required
	gexport_check_upgrade();

	$themes = [];
	$dir    = dir($config['base_path'] . '/include/themes/');

	if ($dir !== false) {
		while (false !== ($entry = $dir->read())) {
			if ($entry != '.' && $entry != '..') {
				if (is_dir($config['base_path'] . '/include/themes/' . $entry)) {
					$themes[$entry] = ucwords($entry);
				}
			}
		}
		$dir->close();
	}
	asort($themes);

	// Replace OS check and fixed temp dir with sys_get_temp_dir()
	$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR;

	if (isset($_SESSION['gexport_message']) && $_SESSION['gexport_message'] != '') {
		$messages['gexport_message'] = ['message' => $_SESSION['gexport_message'], 'type' => 'info'];
	}

	$menu[__('Utilities')]['plugins/gexport/gexport.php'] = __('Graph Exports', 'gexport');

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('General Administration'), ['gexport.php']);
	}

	$sites = array_rekey(db_fetch_assoc('SELECT "0" AS id, "All Sites" AS name UNION SELECT id, name FROM sites ORDER BY name'), 'id', 'name');
	$trees = array_rekey(db_fetch_assoc('SELECT "0" AS id, "All Trees" AS name UNION SELECT id, name FROM graph_tree ORDER BY name'), 'id', 'name');

	$fields_export_edit = [
		'export_hdr_general' => [
			'friendly_name' => __('General', 'gexport'),
			'collapsible'   => 'true',
			'method'        => 'spacer',
		],
		'name' => [
			'friendly_name' => __('Export Name', 'gexport'),
			'description'   => __('The name of this Graph Export Definition.', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:name|',
			'default'       => 'New Graph Export',
			'max_length'    => '64',
			'size'          => '40'
		],
		'enabled' => [
			'friendly_name' => __('Enabled', 'gexport'),
			'description'   => __('Check this Checkbox if you wish this Graph Export Definition to be enabled.', 'gexport'),
			'value'         => '|arg1:enabled|',
			'default'       => 'on',
			'method'        => 'checkbox',
		],
		'export_type' => [
			'friendly_name' => __('Export Method', 'gexport'),
			'description'   => __('Choose which export method to use.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_type|',
			'default'       => 'disabled',
			'array'         => [
				'local'  => __('Local', 'gexport'),
				'ftp'    => __('FTP', 'gexport'),
				'sftp'   => __('FTPS (FTP over TLS)', 'gexport'),
				'ftp_nc' => __('FTP NC', 'gexport'),
				'scp'    => __('SCP', 'gexport'),
				'rsync'  => __('RSYNC', 'gexport')
			]
		],
		'export_args' => [
			'friendly_name' => __('Export Command Arguments','gexport'),
			'description'   => __('Arguments to use with non-local export methods. rsync should use ', 'gexport'),
			'method'        => 'drop_array',
			'default'       => '-zav',
			'value'         => '|arg1:export_args|',
			'array'         => [
				'-zav'                     => ('rsync -zav'),
				'-avpro'                   => ('rsync -avpro'),
				'-avpro --delete-excluded' => ('rsync -avpro --delete-excluded'),
				'-rp'                      => ('scp -rp')
			]
		],
		'export_theme' => [
			'friendly_name' => __('Theme', 'gexport'),
			'description'   => __('Please select one of the available Themes to skin your Cacti Graph Exports with.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_theme|',
			'default'       => 'modern',
			'array'         => $themes
		],
		'export_presentation' => [
			'friendly_name' => __('Presentation Method', 'gexport'),
			'description'   => __('Choose which presentation would you want for the html generated pages. If you choose classical presentation; the Graphs will be in a only-one-html page. If you choose tree presentation, the Graph Tree architecture will be kept in the static html pages', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_presentation|',
			'default'       => 'disabled',
			'array'         => [
				'preview' => __('Site', 'gexport'),
				'tree'    => __('Tree', 'gexport'),
			]
		],
		'export_hdr_timing' => [
			'friendly_name' => __('Export Timing', 'gexport'),
			'method'        => 'spacer',
		],
		'export_timing' => [
			'friendly_name' => __('Timing Method', 'gexport'),
			'description'   => __('Choose when to Export Graphs.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_timing|',
			'default'       => 'hourly',
			'array'         => [
				'periodic' => __('Periodic', 'gexport'),
				'hourly'   => __('Hourly', 'gexport'),
				'daily'    => __('Daily', 'gexport')
			],
		],
		'export_skip' => [
			'friendly_name' => __('Periodic Export Cycle', 'gexport'),
			'description'   => __('How often do you wish Cacti to Export Graphs.  This is the unit of Polling Cycles you wish to export Graphs.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_skip|',
			'array'         => [
				1  => __('Every Polling Cycle', 'gexport'),
				2  => __('Every %d Polling Cycles', 2, 'gexport'),
				3  => __('Every %d Polling Cycles', 3, 'gexport'),
				4  => __('Every %d Polling Cycles', 4, 'gexport'),
				5  => __('Every %d Polling Cycles', 5, 'gexport'),
				6  => __('Every %d Polling Cycles', 6, 'gexport'),
				7  => __('Every %d Polling Cycles', 7, 'gexport'),
				8  => __('Every %d Polling Cycles', 8, 'gexport'),
				9  => __('Every %d Polling Cycles', 9, 'gexport'),
				10 => __('Every %d Polling Cycles', 10, 'gexport'),
				11 => __('Every %d Polling Cycles', 11, 'gexport'),
				12 => __('Every %d Polling Cycles', 12, 'gexport')
			],
		],
		'export_hourly' => [
			'friendly_name' => __('Hourly at specified minutes', 'gexport'),
			'description'   => __('If you want Cacti to export static images on an hourly basis, put the minutes of the hour when to do that. Cacti assumes that you run the data gathering script every 5 minutes, so it will round your value to the one closest to its runtime. For instance, 43 would equal 40 minutes past the hour.', 'gexport'),
			'method'        => 'textbox',
			'placeholder'   => 'MM',
			'value'         => '|arg1:export_hourly|',
			'default'       => '00',
			'max_length'    => '10',
			'size'          => '5'
		],
		'export_daily' => [
			'friendly_name' => __('Daily at specified time', 'gexport'),
			'description'   => __('If you want Cacti to export static images on an daily basis, put here the time when to do that. Cacti assumes that you run the data gathering script every 5 minutes, so it will round your value to the one closest to its runtime. For instance, 21:23 would equal 20 minutes after 9 PM.', 'gexport'),
			'method'        => 'textbox',
			'placeholder'   => 'HH:MM',
			'value'         => '|arg1:export_daily|',
			'default'       => '00:00',
			'max_length'    => '10',
			'size'          => '5'
		],
		'export_threads' => [
			'friendly_name' => __('Use x Threads', 'gexport'),
			'description'   => __('How many background threads do you wish Cacti to use when exporting graphs.  Default is 0 to run all export in poller thread, 1 or more to spawn separate background threads','gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:export_threads|',
			'default'       => '0',
			'max_length'    => '10',
			'size'          => '5'
		],
		'export_thumb_options' => [
			'friendly_name' => __('Graph Selection & Settings', 'gexport'),
			'collapsible'   => 'true',
			'method'        => 'spacer',
		],
		'export_effective_user' => [
			'friendly_name' => __('Effective User', 'gexport'),
			'description'   => __('The user name to utilize for establishing permissions to Cacti Graphs.  This user name will be used to determine which Graphs/Trees can be exported.  N/A means don\'t assume any security is in place.', 'gexport'),
			'method'        => 'drop_sql',
			'value'         => '|arg1:export_effective_user|',
			'sql'           => 'SELECT id, username AS name FROM user_auth ORDER BY name',
			'none_value'    => __('N/A', 'gexport'),
			'default'       => '0'
		],
		'graph_tree' => [
			'friendly_name' => __('Tree', 'gexport'),
			'description'   => __('The Tree(s) to export.', 'gexport'),
			'method'        => 'drop_multi',
			'class'         => 'multiselect',
			'value'         => '|arg1:graph_tree|',
			'array'         => $trees,
			'default'       => '0'
		],
		'export_expand_hosts' => [
			'friendly_name' => __('Expand Devices/Sites', 'gexport'),
			'description'   => __('This setting determines if Tree Devices and Site Templates and Devices will be expanded or not.  If set to expanded, each host will have a sub-folder containing either Graph Templates or Data Query items.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:export_expand_hosts|',
			'default'       => 'off',
			'array'         => [
				'off' => __('Off', 'gexport'),
				'on'  => __('On', 'gexport')
			]
		],
		'graph_site' => [
			'friendly_name' => __('Site', 'gexport'),
			'description'   => __('The Site for Cacti Graphs to be Exported from.', 'gexport'),
			'method'        => 'drop_multi',
			'class'         => 'multiselect',
			'value'         => '|arg1:graph_site|',
			'array'         => $sites,
			'default'       => '0'
		],
		'graph_width' => [
			'friendly_name' => __('Graph Thumbnail Width', 'gexport'),
			'description'   => __('The default width of Thumbnail Graphs in pixels.', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:graph_width|',
			'default'       => '300',
			'max_length'    => '10',
			'size'          => '5'
		],
		'graph_height' => [
			'friendly_name' => __('Graph Thumbnail Height', 'gexport'),
			'description'   => __('The height of Thumbnail Graphs in pixels.', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:graph_height|',
			'default'       => '100',
			'max_length'    => '10',
			'size'          => '5'
		],
		'graph_thumbnails' => [
			'friendly_name' => __('Default View Thumbnails', 'gexport'),
			'description'   => __('Check this if you want the default Graph View to be in Thumbnail mode.', 'gexport'),
			'method'        => 'checkbox',
			'value'         => '|arg1:graph_thumbnails|',
		],
		'graph_columns' => [
			'friendly_name' => __('Default Graph Columns', 'gexport'),
			'description'   => __('The number of columns to use by default when displaying Graphs.', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:graph_columns|',
			'default'       => '2',
			'max_length'    => '5',
			'size'          => '5'
		],
		'graph_perpage' => [
			'friendly_name' => __('Graphs Per Page', 'gexport'),
			'description'   => __('Choose the number of Graphs Per Page to display.', 'gexport'),
			'method'        => 'drop_array',
			'value'         => '|arg1:graph_perpage|',
			'default'       => 20,
			'array'         => $graphs_per_page,
		],
		'graph_max' => [
			'friendly_name' => __('Maximum Graphs to Export', 'gexport'),
			'description'   => __('After this number is reached, an error will be generated, but exporting will continue.  Set to 0 for no limit.', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:graph_max|',
			'default'       => '2000',
			'max_length'    => '5',
			'size'          => '5'
		],
		'export_hdr_paths' => [
			'friendly_name' => __('Export Location Information', 'gexport'),
			'collapsible'   => 'true',
			'method'        => 'spacer',
		],
		'export_thumbs' => [
			'friendly_name' => __('Export Thumbnails', 'gexport'),
			'description'   => __('Check this if you want the export thumbnails mode.', 'gexport'),
			'method'        => 'checkbox',
			'value'         => '|arg1:export_thumbs|',
		],
		'export_clear' => [
			'friendly_name' => __('Clear Directory', 'gexport'),
			'description'   => __('Check this Checkbox if you wish this Graph Export to clear the final directory before populating.', 'gexport'),
			'value'         => '|arg1:export_clear|',
			'method'        => 'checkbox',
		],
		'export_directory' => [
			'friendly_name' => __('Export Directory', 'gexport'),
			'description'   => __('This is the directory, either on the local system or on the remote system, that will contain the exported data.', 'gexport'),
			'method'        => 'dirpath',
			'value'         => '|arg1:export_directory|',
			'max_length'    => '255'
		],
		'export_temp_directory' => [
			'friendly_name' => __('Local Scratch Directory', 'gexport'),
			'description'   => __('This is the directory that Cacti will temporarily store output prior to sending to the remote site via the transfer method.  The contents of this directory will be deleted after the data is transferred.', 'gexport'),
			'method'        => 'dirpath',
			'value'         => '|arg1:export_temp_directory|',
			'default'       => $tmp,
			'max_length'    => '255'
		],
		'export_hdr_remote' => [
			'friendly_name' => __('Remote Options', 'gexport'),
			'method'        => 'spacer',
			'collapsible'   => 'true'
		],
		'export_sanitize_remote' => [
			'friendly_name' => __('Sanitize remote directory', 'gexport'),
			'description'   => __('Check this if you want to delete any existing files in the FTP remote directory. This option is in use only when using the PHP built-in ftp functions.', 'gexport'),
			'method'        => 'checkbox',
			'value'         => '|arg1:export_sanitize_remote|',
		],
		'export_host' => [
			'friendly_name' => __('Remote Host', 'gexport'),
			'description'   => __('Denotes the host to send Exported Graphs to.', 'gexport'),
			'placeholder'   => 'hostname',
			'method'        => 'textbox',
			'value'         => '|arg1:export_host|',
			'max_length'    => '255'
		],
		'export_port' => [
			'friendly_name' => __('Remote Port', 'gexport'),
			'description'   => __('Communication port to use for the export method if non-standard (leave empty for defaults).', 'gexport'),
			'placeholder'   => 'default',
			'method'        => 'textbox',
			'value'         => '|arg1:export_port|',
			'max_length'    => '10',
			'size'          => '5'
		],
		'export_passive' => [
			'friendly_name' => __('Use passive mode', 'gexport'),
			'description'   => __('Check this if you want to connect in passive mode to the FTP server.', 'gexport'),
			'method'        => 'checkbox',
			'value'         => '|arg1:export_passive|',
		],
		'export_user' => [
			'friendly_name' => __('User', 'gexport'),
			'description'   => __('Account to logon on the remote server (leave empty for defaults).', 'gexport'),
			'method'        => 'textbox',
			'value'         => '|arg1:export_user|',
			'max_length'    => '40',
			'size'          => 30
		],
		'export_password' => [
			'friendly_name' => __('Password', 'gexport'),
			'description'   => __('Password for the remote ftp account (leave empty for blank).', 'gexport'),
			'method'        => 'textbox_password',
			'value'         => '|arg1:export_password|',
			'secret'        => true,
			'form_id'       => '|arg1:id|',
			'max_length'    => '64',
			'size'          => 30
		],
		'export_private_key_path' => [
			'friendly_name' => __('Private Key Path', 'gexport'),
			'description'   => __('For SCP and RSYNC, enter the Private Key path if required.', 'gexport'),
			'method'        => 'filepath',
			'value'         => '|arg1:export_private_key_path|',
			'max_length'    => '255',
			'size'          => 50
		]
	];
}

/**
 * Hook implementation for Cacti's 'draw_navigation_text' filter. Adds
 * breadcrumb entries for gexport.php's default, edit, and actions views.
 * Called by Cacti core via api_plugin_hook('draw_navigation_text', ...)
 * while rendering the page breadcrumb trail.
 *
 * @param array $nav The existing breadcrumb map contributed by Cacti
 *                   core and other plugins.
 *
 * @return array The $nav array with this plugin's breadcrumb entries
 *               added.
 */
function gexport_draw_navigation_text($nav) {
	$nav['gexport.php:'] = [
		'title'   => __('Exported Cacti Graph Pages', 'gexport'),
		'mapping' => 'index.php:',
		'url'     => 'gexport.php',
		'level'   => '1'];

	$nav['gexport.php:edit'] = [
		'title'   => __('(Edit)', 'gexport'),
		'mapping' => 'index.php:,gexport.php:',
		'url'     => '',
		'level'   => '2'];

	$nav['gexport.php:actions'] = [
		'title'   => __('Actions', 'gexport'),
		'mapping' => 'index.php:,gexport.php:',
		'url'     => '',
		'level'   => '2'];

	return $nav;
}

/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function gexport_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/gexport';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: gexport manifest.json could not be parsed; skipping file prune', false, 'GEXPORT');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (str_starts_with($rel, '.git') || str_starts_with($rel, '.md')) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: gexport prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'GEXPORT');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: gexport prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'GEXPORT');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = gexport_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: gexport upgrade could not remove %s (check file/directory permissions)', $rel), false, 'GEXPORT');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: gexport upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'GEXPORT');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for gexport_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function gexport_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!gexport_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
