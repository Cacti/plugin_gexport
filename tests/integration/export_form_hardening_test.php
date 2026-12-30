<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * gexport.php is a web entry point that can not be loaded in the unit process,
 * so these checks confirm it uses the 3.0 hardening helpers: POST-only state
 * changes, strict save validation, and escaping of stored names.
 */

$contents = file_get_contents(__DIR__ . '/../../gexport.php');

if ($contents === false) {
	throw new RuntimeException('Unable to read gexport.php');
}

it('only saves or runs bulk actions for POST requests', function () use ($contents) {
	expect($contents)->toContain("if (in_array(get_request_var('action'), ['save', 'actions'], true) && !gexport_is_post_request()) {");
});

it('validates dropdown and remote fields against their allowed values on save', function () use ($contents) {
	expect($contents)
		->toContain("'export_type', gexport_choice_regex(gexport_export_types())")
		->toContain("'export_args', gexport_choice_regex(array_keys(gexport_export_args_choices()))")
		->toContain("'export_effective_user', '^[0-9]+$'")
		->toContain("'export_host', gexport_host_regex(), true")
		->toContain("'export_user', '^[^\\s-][^\\s]*$'")
		->toContain('gexport_valid_theme($save[\'export_theme\']) !== $save[\'export_theme\']')
		->toContain('gexport_remote_value_is_safe($save[\'export_user\'])')
		->toContain('gexport_remote_value_is_safe($save[\'export_directory\'])')
		->toContain('gexport_remote_value_is_safe($save[\'export_temp_directory\'])')
		->toContain('gexport_sanitize_id_list(get_nfilter_request_var(\'graph_tree\'))')
		->toContain('gexport_sanitize_id_list(get_nfilter_request_var(\'graph_site\'))')
		->toContain('gexport_submitted_password($save, $stored)')
		->toContain('if (gexport_password_required($save, $stored)) {')
		->toContain('foreach (gexport_too_long_fields($save) as $field => $width) {');
});

it('places only sanitized ids in the list page IN() lists', function () use ($contents) {
	expect($contents)
		->toContain("WHERE id IN(' . \$site_ids . ')")
		->toContain("WHERE id IN(' . \$tree_ids . ')")
		->not->toContain("IN(' . \$export['graph_site']")
		->not->toContain("IN(' . \$export['graph_tree']");
});

it('shows the last error of an export that was refused before its first run', function () use ($contents) {
	$start   = strpos($contents, "if (\$export['last_started'] != '0000-00-00 00:00:00') {");
	$errored = strpos($contents, "if (\$export['last_errored'] != '0000-00-00 00:00:00') {");
	$else    = strpos($contents, '} else {', $start);
	$close   = strpos($contents, "\n\t\t\t}\n", $else);

	expect($start)->toBeInt()
		->and($errored)->toBeGreaterThan($close);
});

it('escapes stored names before printing them', function () use ($contents) {
	expect($contents)
		->toContain("'<li>' . html_escape((string) db_fetch_cell_prepared('SELECT name FROM graph_exports WHERE id = ?'")
		->toContain("sprintf(__('Graph Export Definition [edit: %s]', 'gexport'), html_escape(\$export['name']))")
		->toContain('form_selectable_ecell($sites,')
		->toContain('form_selectable_ecell($trees,')
		->toContain('html_escape((string) $user)')
		->toContain("html_escape((string) \$export['last_error'])");
});
