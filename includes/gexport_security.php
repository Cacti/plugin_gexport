<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/**
 * Validates and normalizes a submitted bulk-action value to one of this
 * plugin's four known action codes, rejecting anything else. Called from
 * gexport.php's bulk-actions handler before acting on a submitted
 * 'drp_action' value, to guard against an attacker-supplied action code.
 *
 * @param mixed $value The candidate bulk-action value.
 *
 * @return string The normalized action code as a numeric string ('1'-'4'),
 *                or '' when $value isn't a valid action code.
 */
function gexport_normalize_bulk_action($value) {
	if (is_int($value)) {
		$action = $value;
	} elseif (is_string($value) && preg_match('/^[0-9]+$/', $value)) {
		$action = (int) $value;
	} else {
		return '';
	}

	if ($action < 1 || $action > 4) {
		return '';
	}

	return (string) $action;
}

/**
 * Builds a safely-encoded URL for the Graph Export list filtered by a
 * given search term. Called from gexport.php while rendering navigation/
 * pagination links that need to preserve the current filter value.
 *
 * @param mixed $filter The filter/search term to embed in the URL.
 *
 * @return string The encoded 'gexport.php?filter=...' URL.
 */
function gexport_build_nav_filter_url($filter) {
	return 'gexport.php?filter=' . rawurlencode((string) $filter);
}

/**
 * Lists the Export Methods this plugin can run. 'sftp' is the stored key for
 * FTPS (FTP over TLS) and is kept for existing export definitions.
 *
 * @return array<int, string> The export_type values.
 */
function gexport_export_types(): array {
	return ['local', 'ftp', 'sftp', 'ftp_nc', 'scp', 'rsync'];
}

/**
 * Lists the Export Command Arguments offered by the edit form. export_args is
 * placed on the rsync/scp command line as several options, so it can not be
 * quoted as one argument; only these values are accepted instead.
 *
 * @return array<string, string> The argument strings mapped to their labels.
 */
function gexport_export_args_choices(): array {
	return [
		'-zav'                     => 'rsync -zav',
		'-avpro'                   => 'rsync -avpro',
		'-avpro --delete-excluded' => 'rsync -avpro --delete-excluded',
		'-rp'                      => 'scp -rp',
	];
}

/**
 * Builds a form_input_validate() pattern that matches exactly one of the
 * given values, for validating dropdown choices on save.
 *
 * @param array<int, string> $values The allowed values.
 *
 * @return string The anchored pattern, without delimiters.
 */
function gexport_choice_regex(array $values): string {
	$quoted = array_map(function ($value) {
		return preg_quote((string) $value, '/');
	}, $values);

	return '^(' . implode('|', $quoted) . ')$';
}

/**
 * Reduces a Tree or Site selection to a comma separated list of integer ids,
 * dropping anything else. Accepts the submitted array or the stored string,
 * so stored values are safe to place in an SQL IN() list.
 *
 * @param mixed $value The submitted array or stored comma separated string.
 *
 * @return string The unique ids joined with commas, or '' when none remain.
 */
function gexport_sanitize_id_list($value): string {
	if (is_array($value)) {
		$items = $value;
	} elseif (is_scalar($value)) {
		$items = explode(',', (string) $value);
	} else {
		$items = [];
	}

	$ids = [];

	foreach ($items as $item) {
		$item = is_scalar($item) ? trim((string) $item) : '';

		if ($item !== '' && ctype_digit($item)) {
			$ids[(int) $item] = (int) $item;
		}
	}

	return implode(',', $ids);
}

/**
 * Returns the export's theme when it names an installed Cacti theme, otherwise
 * 'modern'. The theme is used in file paths and in the exported page script.
 *
 * @param mixed $theme The stored or submitted theme name.
 *
 * @return string A theme directory name under include/themes.
 */
function gexport_valid_theme($theme): string {
	global $config;

	$theme = is_string($theme) ? $theme : '';

	if (preg_match('/^[A-Za-z0-9_-]+$/', $theme) && is_dir($config['base_path'] . '/include/themes/' . $theme)) {
		return $theme;
	}

	return 'modern';
}

/**
 * Reports whether a remote host, user or directory is safe to pass to rsync,
 * scp or ncftpput. A leading '-' would be read as a command option, such as
 * -oProxyCommand, and control characters have no place in these values.
 *
 * @param mixed $value The stored value.
 *
 * @return bool True when the value is empty or safe.
 */
function gexport_remote_value_is_safe($value): bool {
	$value = (string) $value;

	return $value === '' || ($value[0] !== '-' && !preg_match('/[\x00-\x1f\x7f]/', $value));
}

/**
 * Reports why an export definition can not be run safely, or '' when it can.
 * Called from run_export() before anything is written or sent, so a
 * definition saved by an older version, or changed in the database, can not
 * put options or shell syntax on a transfer command line.
 *
 * @param array<string, mixed> $export The graph_exports row.
 *
 * @return string The problem, or '' when the definition can be run.
 */
function gexport_export_config_problem(array $export): string {
	$type = (string) ($export['export_type'] ?? '');

	if (!in_array($type, gexport_export_types(), true)) {
		return __('Export Method is not supported.  Please choose an Export Method and save the Graph Export.', 'gexport');
	}

	if (($type == 'rsync' || $type == 'scp') && !array_key_exists((string) ($export['export_args'] ?? ''), gexport_export_args_choices())) {
		return __('Export Command Arguments are not one of the supported choices.  Please choose one and save the Graph Export.', 'gexport');
	}

	if ($type != 'local') {
		$fields = [
			'export_host'           => __('Remote Host', 'gexport'),
			'export_user'           => __('User', 'gexport'),
			'export_directory'      => __('Export Directory', 'gexport'),
			'export_temp_directory' => __('Local Scratch Directory', 'gexport'),
		];

		foreach ($fields as $field => $label) {
			if (!gexport_remote_value_is_safe($export[$field] ?? '')) {
				return __('%s can not start with \'-\' or contain control characters.', $label, 'gexport');
			}
		}
	}

	return '';
}

/**
 * Returns the form_input_validate() pattern for the Remote Host: a host name,
 * an IPv4 address, or an IPv6 address with or without brackets, such as ::1.
 * A leading '-' would be read as an rsync, scp or ncftpput option.
 *
 * @return string The anchored pattern, without delimiters.
 */
function gexport_host_regex(): string {
	return '^[A-Za-z0-9:\[][A-Za-z0-9._:\[\]-]*$';
}

/**
 * Reports whether the request arrived by POST. Saving and the bulk actions
 * change state, and Cacti only checks the CSRF token on POST requests.
 *
 * @return bool True for a POST request.
 */
function gexport_is_post_request(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/**
 * Finds the values that are longer than their column, which the database would
 * cut without an error. Called from export_form_save().
 *
 * @param array $save The values being saved, by column.
 *
 * @return array<string, int> The width of each column that is too narrow, by column.
 */
function gexport_too_long_fields(array $save): array {
	$fields = [];

	// the width in the database, which can be smaller than in the definition until the upgrade ran
	foreach (db_get_table_column_types('graph_exports') ?: [] as $name => $column) {
		if (preg_match('/^(?:var)?char\((\d+)\)/i', $column['type'], $width) && mb_strlen((string) ($save[$name] ?? '')) > (int) $width[1]) {
			$fields[$name] = (int) $width[1];
		}
	}

	return $fields;
}

/**
 * Whether an export now connects somewhere else, or as someone else, than the
 * stored one. Called from gexport_submitted_password().
 *
 * @param array $save   The values being saved.
 * @param array $stored The stored graph_exports row, [] for a new export.
 *
 * @return bool
 */
function gexport_connection_changed(array $save, array $stored): bool {
	foreach (['export_type', 'export_host', 'export_port', 'export_user'] as $column) {
		if ((string) ($save[$column] ?? '') !== (string) ($stored[$column] ?? '')) {
			return true;
		}
	}

	return false;
}

/**
 * Returns the FTP password to save. Where Cacti supports secret password
 * fields, the stored password is never written into the edit page and a
 * blank submission keeps it while the connection stays the same; older Cacti
 * versions submit the password itself.
 *
 * @param array  $save   The values being saved.
 * @param array  $stored The stored graph_exports row, [] for a new export.
 * @param string $reader The Cacti function that reads a secret field.
 *
 * @return string The password to store.
 */
function gexport_submitted_password(array $save, array $stored, string $reader = 'form_secret_value'): string {
	if (!function_exists($reader)) {
		return (string) get_nfilter_request_var('export_password');
	}

	return (string) $reader('export_password', gexport_connection_changed($save, $stored) ? '' : (string) ($stored['export_password'] ?? ''));
}

/**
 * Whether the password has to be entered again: one is stored, the export
 * still logs in with a password, and gexport_submitted_password() did not keep
 * the stored one. Called from export_form_save().
 *
 * @param array  $save   The values being saved, with the password to store.
 * @param array  $stored The stored graph_exports row, [] for a new export.
 * @param string $reader The Cacti function that reads a secret field.
 *
 * @return bool
 */
function gexport_password_required(array $save, array $stored, string $reader = 'form_secret_value'): bool {
	return function_exists($reader)
		&& in_array($save['export_type'], ['sftp', 'ftp', 'ftp_nc'], true)
		&& (string) $save['export_user'] !== ''
		&& $save['export_password'] === ''
		&& (string) ($stored['export_password'] ?? '') !== ''
		&& !isset_request_var('export_password_clear');
}
