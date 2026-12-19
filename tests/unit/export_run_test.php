<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Export run behaviour fixed for 3.0: the combined statistics read by
 * Cacti's ss_export() (issue #58), skipping theme/font assets that a
 * distribution package left out (issue #59), "All Trees" navigation, the
 * per-graph page for graphs without RRAs, and the SSH private key field.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gexport-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");
	file_put_contents($stubLibraryPath . '/functions.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;
});

beforeEach(function () {
	gexport_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']            = [];
	$GLOBALS['__test_allowed_trees']       = [];
	$GLOBALS['__test_allowed_tree_calls']  = [];
	$GLOBALS['__test_allowed_graphs']      = [];
	$GLOBALS['__test_allowed_graph_calls'] = [];
	$GLOBALS['__test_rrd_graphs']          = [];
	$GLOBALS['__test_graph_rras']          = [];
	test_set_current_page('');

	$this->exportPath = realpath(sys_get_temp_dir()) . '/gexport-run-' . uniqid();
});

afterEach(function () {
	if (is_dir($this->exportPath)) {
		delTree($this->exportPath);
	}
});

function gexport_test_local_export(string $path, array $overrides = []): array {
	return array_merge([
		'id'                    => 7,
		'name'                  => 'Local Export',
		'enabled'               => 'on',
		'export_type'           => 'local',
		'export_directory'      => $path,
		'export_presentation'   => 'preview',
		'export_effective_user' => 0,
		'export_expand_hosts'   => 'off',
		'export_theme'          => 'modern',
		'export_clear'          => '',
		'export_thumbs'         => '',
		'export_threads'        => 0,
		'export_pid'            => 0,
		'graph_tree'            => '',
		'graph_site'            => '',
		'graph_columns'         => 2,
		'graph_perpage'         => 20,
		'graph_thumbnails'      => '',
		'graph_height'          => 100,
		'graph_width'           => 300,
		'graph_max'             => 0,
		'next_start'            => '2000-01-01 00:00:00',
	], $overrides);
}

it('records the combined export statistics that Cacti ss_export() reads (#58)', function () {
	gexport_test_mock_db('db_fetch_assoc', 'FROM graph_exports', [gexport_test_local_export($this->exportPath)]);

	graph_export(7, true);

	$stats = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'] ?? '', "'stats_export'") !== false;
	}));

	expect($stats)->toHaveCount(1)
		->and($stats[0]['params'][0])->toMatch('/^ExportDuration:[0-9]+\.[0-9]{2} TotalGraphsExported:0$/')
		->and(is_file($this->exportPath . '/index.html'))->toBeTrue();
});

it('leaves the combined export statistics alone when no export ran', function () {
	graph_export();

	$stats = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'] ?? '', "'stats_export'") !== false;
	});

	expect($stats)->toBeEmpty();
});

it('counts no graphs when the previous run of the export is still active', function () {
	$export = gexport_test_local_export($this->exportPath, ['export_pid' => getmypid()]);

	expect(run_export($export))->toBe(0)
		->and(is_dir($this->exportPath))->toBeFalse();
});

it('skips a theme or font asset that is missing from the Cacti install (#59)', function () {
	mkdir($this->exportPath);

	expect(gexport_copy_asset($this->exportPath . '/no-such-asset.css', $this->exportPath . '/copy.css'))->toBeFalse()
		->and(is_file($this->exportPath . '/copy.css'))->toBeFalse();
});

it('copies an asset that exists', function () {
	mkdir($this->exportPath);
	file_put_contents($this->exportPath . '/asset.css', 'body {}');

	expect(gexport_copy_asset($this->exportPath . '/asset.css', $this->exportPath . '/copy.css'))->toBeTrue()
		->and(file_get_contents($this->exportPath . '/copy.css'))->toBe('body {}');
});

it('lists every allowed tree in the navigation when All Trees is selected', function () {
	mkdir($this->exportPath);

	$export = gexport_test_local_export($this->exportPath, [
		'export_presentation' => 'tree',
		'graph_tree'          => '0',
	]);

	tree_site_export($export, $this->exportPath);

	expect($GLOBALS['__test_allowed_tree_calls'])->toHaveCount(1)
		->and($GLOBALS['__test_allowed_tree_calls'][0]['sql_where'])->toBe('');
});

it('limits the navigation to the selected trees', function () {
	mkdir($this->exportPath);

	$export = gexport_test_local_export($this->exportPath, [
		'export_presentation' => 'tree',
		'graph_tree'          => '3,8',
	]);

	tree_site_export($export, $this->exportPath);

	expect($GLOBALS['__test_allowed_tree_calls'][0]['sql_where'])->toBe('gt.id IN(3,8)');
});

it('exports nothing when the tree selection holds no valid id', function () {
	$export = gexport_test_local_export($this->exportPath, [
		'export_presentation' => 'tree',
		'graph_tree'          => 'invalid',
	]);

	expect(export_graphs($export, $this->exportPath))->toBe(0);

	tree_site_export($export, $this->exportPath);

	expect($GLOBALS['__test_allowed_tree_calls'])->toBeEmpty()
		->and($GLOBALS['__test_allowed_graph_calls'])->toBeEmpty();
});

it('exports nothing when the selected sites have no devices', function (string $sites) {
	gexport_test_mock_db('db_fetch_cell', 'FROM host WHERE site_id', '');

	$export = gexport_test_local_export($this->exportPath, ['graph_site' => $sites]);

	expect(export_graphs($export, $this->exportPath))->toBe(0)
		->and($GLOBALS['__test_allowed_graph_calls'])->toBeEmpty();
})->with([
	'selected sites' => ['5'],
	'All Sites'      => ['0'],
	'no valid site'  => ['invalid'],
]);

it('limits a site export to the devices of the selected sites', function () {
	gexport_test_mock_db('db_fetch_cell', 'WHERE site_id IN(5)', '10,11');

	$export = gexport_test_local_export($this->exportPath, ['graph_site' => '5']);

	export_graphs($export, $this->exportPath);

	expect($GLOBALS['__test_allowed_graph_calls'][0]['sql_where'])->toBe('gl.host_id IN(10,11)');
});

it('finishes the graph page when the graph has no RRAs', function () {
	mkdir($this->exportPath . '/graphs', 0777, true);

	export_graph_files(gexport_test_local_export($this->exportPath), 0, $this->exportPath, 42);

	expect(file_get_contents($this->exportPath . '/graph_42.html'))->toEndWith('</table>');
});

it('saves the SSH private key path under its database column name', function () {
	gexport_config_arrays();

	$fields = $GLOBALS['fields_export_edit'];

	expect($fields)->toHaveKey('export_private_key_path')
		->and($fields)->not->toHaveKey('export_private_index_path')
		->and($fields['export_private_key_path']['value'])->toBe('|arg1:export_private_key_path|')
		->and($fields['export_timing']['array'])->toHaveKey($fields['export_timing']['default']);
});
