<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * 3.0 security hardening: transfer command arguments, remote option
 * injection, the Tree/Site id lists placed in SQL, theme names used in paths,
 * POST-only state changes, the FTP password field, and escaping of every
 * label written into the exported website.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	gexport_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']           = [];
	$GLOBALS['__test_request']            = [];
	$GLOBALS['__test_allowed_trees']      = [];
	$GLOBALS['__test_allowed_graphs']     = [];
	$GLOBALS['__test_graph_templates']    = [];
	$GLOBALS['__test_dq_indexes']         = [];
	$GLOBALS['__test_graph_rras']         = [];
	$GLOBALS['__test_rrd_graphs']         = [];
	unset($GLOBALS['__test_graph_title']);

	$this->exportPath = realpath(sys_get_temp_dir()) . '/gexport-hardening-' . uniqid();
	mkdir($this->exportPath . '/graphs', 0777, true);
});

afterEach(function () {
	delTree($this->exportPath);
});

function gexport_test_export(array $overrides = []): array {
	return array_merge([
		'id'                    => 9,
		'name'                  => 'Export',
		'export_type'           => 'rsync',
		'export_args'           => '-zav',
		'export_host'           => 'backup.example.com',
		'export_user'           => 'cacti',
		'export_directory'      => '/srv/graphs',
		'export_presentation'   => 'tree',
		'export_effective_user' => 0,
		'export_expand_hosts'   => 'on',
		'export_theme'          => 'modern',
		'export_thumbs'         => 'on',
		'export_pid'            => 0,
		'graph_tree'            => '0',
		'graph_site'            => '0',
		'graph_columns'         => 2,
		'graph_perpage'         => 20,
		'graph_thumbnails'      => '',
		'graph_height'          => 100,
		'graph_width'           => 300,
	], $overrides);
}

/**
 * Applies a pattern the way Cacti's form_input_validate() does.
 */
function gexport_test_form_accepts(string $pattern, string $value): bool {
	return preg_match('/' . $pattern . '/', $value) === 1;
}

it('accepts only the offered Export Methods and Command Arguments on save', function () {
	$types = gexport_choice_regex(gexport_export_types());
	$args  = gexport_choice_regex(array_keys(gexport_export_args_choices()));

	expect(gexport_test_form_accepts($types, 'ftp_nc'))->toBeTrue()
		->and(gexport_test_form_accepts($types, 'xftp'))->toBeFalse()
		->and(gexport_test_form_accepts($types, 'local; id'))->toBeFalse()
		->and(gexport_test_form_accepts($args, '-avpro --delete-excluded'))->toBeTrue()
		->and(gexport_test_form_accepts($args, '-zav; touch /tmp/pwned'))->toBeFalse()
		->and(gexport_test_form_accepts($args, '-e "sh -c id" -zav'))->toBeFalse();
});

it('accepts host names and IPv4 and IPv6 addresses as the Remote Host but not options', function (string $host, bool $accepted) {
	expect(gexport_test_form_accepts(gexport_host_regex(), $host))->toBe($accepted);
})->with([
	'host name'        => ['backup.example.com', true],
	'IPv4'             => ['192.0.2.10', true],
	'IPv6 loopback'    => ['::1', true],
	'IPv4 mapped IPv6' => ['::ffff:192.0.2.1', true],
	'IPv6'             => ['2001:db8::10', true],
	'bracketed IPv6'   => ['[2001:db8::10]', true],
	'ssh option'       => ['-oProxyCommand=id', false],
	'shell syntax'     => ['host;id', false],
	'space'            => ['host name', false],
]);

it('keeps only integer ids in a Tree or Site selection', function () {
	expect(gexport_sanitize_id_list(['3', '8', '3']))->toBe('3,8')
		->and(gexport_sanitize_id_list('3,abc,8'))->toBe('3,8')
		->and(gexport_sanitize_id_list('1) OR (1=1'))->toBe('')
		->and(gexport_sanitize_id_list(['0']))->toBe('0')
		->and(gexport_sanitize_id_list([['3'], '4']))->toBe('4')
		->and(gexport_sanitize_id_list(null))->toBe('');
});

it('falls back to the modern theme for a theme that is not installed', function () {
	expect(gexport_valid_theme('modern'))->toBe('modern')
		->and(gexport_valid_theme('../../../etc'))->toBe('modern')
		->and(gexport_valid_theme('no_such_theme'))->toBe('modern')
		->and(gexport_valid_theme(['modern']))->toBe('modern');
});

it('refuses remote values that would be read as command options', function () {
	expect(gexport_remote_value_is_safe(''))->toBeTrue()
		->and(gexport_remote_value_is_safe('backup@example.com'))->toBeTrue()
		->and(gexport_remote_value_is_safe('-oProxyCommand=id'))->toBeFalse()
		->and(gexport_remote_value_is_safe("graphs\nid"))->toBeFalse();
});

it('reports why an export definition can not be run', function (array $overrides, string $expected) {
	expect(gexport_export_config_problem(gexport_test_export($overrides)))->toContain($expected);
})->with([
	'unknown method'      => [['export_type' => 'disabled'], 'Export Method is not supported'],
	'injected arguments'  => [['export_args' => '-zav; id'], 'Export Command Arguments'],
	'scp arguments'       => [['export_type' => 'scp', 'export_args' => '-rp -oProxyCommand=id'], 'Export Command Arguments'],
	'option as host'      => [['export_host' => '-oProxyCommand=id'], 'Remote Host'],
	'option as user'      => [['export_type' => 'scp', 'export_args' => '-rp', 'export_user' => '-oProxyCommand=id'], 'User'],
	'option as directory' => [['export_type' => 'ftp_nc', 'export_directory' => '-R'], 'Export Directory'],
	'option as scratch'   => [['export_temp_directory' => '--rsh=sh -c id #'], 'Local Scratch Directory'],
]);

it('runs export definitions that use the offered choices', function () {
	expect(gexport_export_config_problem(gexport_test_export()))->toBe('')
		->and(gexport_export_config_problem(gexport_test_export(['export_type' => 'local', 'export_args' => 'anything', 'export_user' => '-x'])))->toBe('');
});

it('passes the remote directory and the local files to ncftpput as separate arguments', function (bool $passive, string $expected) {
	$ftp = [
		'username'  => 'cacti',
		'password'  => 'pa ss',
		'passive'   => $passive,
		'port'      => '21',
		'server'    => 'ftp.example.com',
		'remotedir' => '/upload',
	];

	expect(gexport_ncftpput_command($ftp, '/tmp/login.cfg'))->toBe($expected);
})->with([
	'active'  => [false, "ncftpput -f '/tmp/login.cfg' -R -V -r 1 -P '21' '/upload' ."],
	'passive' => [true, "ncftpput -f '/tmp/login.cfg' -R -V -r 1 -F -P '21' '/upload' ."],
]);

it('keeps the private key and the source as separate scp arguments when the port is blank', function () {
	$export = gexport_test_export([
		'export_type'             => 'scp',
		'export_args'             => '-rp',
		'export_private_key_path' => '/keys/id_ed25519',
		'export_port'             => '',
	]);

	expect(gexport_scp_command($export, '/tmp/scratch'))
		->toBe("scp -rp -i '/keys/id_ed25519' -- '/tmp/scratch/.' 'cacti@backup.example.com:/srv/graphs' 2>&1");
});

it('quotes the scp key and port and ends the options before the paths', function () {
	$export = gexport_test_export([
		'export_type'             => 'scp',
		'export_args'             => '-rp',
		'export_private_key_path' => '/keys/id_ed25519',
		'export_port'             => '2222',
		'export_user'             => '',
	]);

	expect(gexport_scp_command($export, '/tmp/scratch'))
		->toBe("scp -rp -i '/keys/id_ed25519' -P '2222' -- '/tmp/scratch/.' 'backup.example.com:/srv/graphs' 2>&1");
});

it('builds the rsync command with the ssh key, port and remote pruning', function () {
	$export = gexport_test_export([
		'export_private_key_path' => '/keys/id_ed25519',
		'export_port'             => '2222',
		'export_sanitize_remote'  => 'on',
	]);

	expect(gexport_rsync_command($export, '/tmp/scratch'))
		->toBe("rsync -q -zav --delete-delay --prune-empty-dirs -e 'ssh -i '\\''/keys/id_ed25519'\\'' -p '\\''2222'\\''' -- '/tmp/scratch/.' 'cacti@backup.example.com:/srv/graphs' 2>&1");
});

it('builds the rsync command without an ssh option when no key or port is set', function () {
	$export = gexport_test_export([
		'export_private_key_path' => '',
		'export_port'             => '',
		'export_sanitize_remote'  => '',
	]);

	expect(gexport_rsync_command($export, '/tmp/scratch'))
		->toBe("rsync -q -zav -- '/tmp/scratch/.' 'cacti@backup.example.com:/srv/graphs' 2>&1");
});

it('reports why an rsync or scp transfer can not start', function () {
	$key = $this->exportPath . '/id_test';
	file_put_contents($key, 'key');

	$base = gexport_test_export(['export_host' => '192.0.2.10', 'export_port' => '', 'export_private_key_path' => '']);

	expect(gexport_ssh_transfer_problem($base, 'SCP'))->toBe('')
		->and(gexport_ssh_transfer_problem(array_merge($base, ['export_private_key_path' => $key]), 'SCP'))->toBe('')
		->and(gexport_ssh_transfer_problem(array_merge($base, ['export_private_key_path' => $key . '.missing']), 'SCP'))->toBe('ssh Private Key file does not exist.')
		->and(gexport_ssh_transfer_problem(array_merge($base, ['export_host' => 'no-such-host.invalid']), 'SSH'))->toBe("Hostname 'no-such-host.invalid' can not be resolved to an IP Address.")
		->and(gexport_ssh_transfer_problem(array_merge($base, ['export_port' => '22x']), 'SSH'))->toBe("SSH port '22x' must be numeric.");
});

it('reports an ssh private key the poller can not read', function () {
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$this->markTestSkipped('root can read any file');
	}

	$key = $this->exportPath . '/id_locked';
	file_put_contents($key, 'key');
	chmod($key, 0);

	$export = gexport_test_export(['export_host' => '192.0.2.10', 'export_port' => '', 'export_private_key_path' => $key]);

	try {
		expect(gexport_ssh_transfer_problem($export, 'SCP'))->toBe('ssh Private Key file is not readable.');
	} finally {
		chmod($key, 0600);
	}
});

it('records the problem and runs nothing when an export can not be run safely', function () {
	$export = gexport_test_export(['export_args' => '-zav; touch /tmp/pwned']);

	expect(run_export($export))->toBe(0);

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'] ?? '', 'status = 2') !== false;
	}));

	expect($updates)->toHaveCount(1)
		->and($updates[0]['params'])->toBe(['Export Command Arguments are not one of the supported choices.  Please choose one and save the Graph Export.', 9]);
});

it('only treats POST requests as state changing', function () {
	$method = $_SERVER['REQUEST_METHOD'] ?? null;

	try {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$get                       = gexport_is_post_request();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$post                      = gexport_is_post_request();
	} finally {
		if ($method === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}
	}

	expect($get)->toBeFalse()->and($post)->toBeTrue();
});

/**
 * The stored connection of an export, with changes.
 *
 * @param array<string, mixed> $changes The changed columns.
 *
 * @return array<string, mixed>
 */
function gexport_test_connection(array $changes = []): array {
	return $changes + ['export_type' => 'sftp', 'export_host' => 'web.example.com', 'export_port' => '', 'export_user' => 'publisher', 'export_password' => 'stored-secret'];
}

it('keeps the stored FTP password when the secret field is left blank', function () {
	$stored = gexport_test_connection();

	expect(gexport_submitted_password($stored, $stored, 'gexport_test_secret_reader'))->toBe('stored-secret')
		->and(gexport_submitted_password($stored, ['export_port' => null] + $stored, 'gexport_test_secret_reader'))->toBe('stored-secret');

	$GLOBALS['__test_request']['export_password'] = 'new-secret';

	expect(gexport_submitted_password($stored, $stored, 'gexport_test_secret_reader'))->toBe('new-secret')
		->and(gexport_submitted_password($stored, [], 'gexport_test_secret_reader'))->toBe('new-secret');
});

it('asks for the FTP password again when the connection changes', function (array $changes, bool $required) {
	$stored = gexport_test_connection();
	$save   = gexport_test_connection($changes);

	$save['export_password'] = gexport_submitted_password($save, $stored, 'gexport_test_secret_reader');

	expect($save['export_password'])->toBe('')
		->and(gexport_password_required($save, $stored, 'gexport_test_secret_reader'))->toBe($required);

	$GLOBALS['__test_request']['export_password'] = 'entered';

	$save['export_password'] = gexport_submitted_password($save, $stored, 'gexport_test_secret_reader');

	expect($save['export_password'])->toBe('entered')
		->and(gexport_password_required($save, $stored, 'gexport_test_secret_reader'))->toBeFalse();
})->with([
	'method'                      => [['export_type' => 'ftp'], true],
	'method with ncftpput'        => [['export_type' => 'ftp_nc'], true],
	'host'                        => [['export_host' => 'other.example.com'], true],
	'port'                        => [['export_port' => '2121'], true],
	'user'                        => [['export_user' => 'other'], true],
	'anonymous login'             => [['export_user' => ''], false],
	'method without a password'   => [['export_type' => 'rsync'], false],
	'method without a connection' => [['export_type' => 'local'], false],
]);

it('does not ask for a password that is not stored, was removed or is still used', function () {
	$stored = gexport_test_connection();

	expect(gexport_password_required(['export_password' => ''] + $stored, ['export_password' => ''] + $stored, 'gexport_test_secret_reader'))->toBeFalse()
		->and(gexport_password_required($stored, $stored, 'gexport_test_secret_reader'))->toBeFalse()
		->and(gexport_password_required(['export_password' => ''] + $stored, [], 'gexport_test_secret_reader'))->toBeFalse();

	$GLOBALS['__test_request']['export_password_clear'] = 'on';

	expect(gexport_password_required(gexport_test_connection(['export_host' => 'other.example.com', 'export_password' => '']), $stored, 'gexport_test_secret_reader'))->toBeFalse();
});

/**
 * The columns of graph_exports as the database reports them, with changes.
 *
 * @param array<string, string> $changes The types that differ from the definition.
 *
 * @return void
 */
function gexport_test_column_types(array $changes = []): void {
	require_once(dirname(__DIR__, 2) . '/includes/database.php');

	$types = $changes + array_column(gexport_graph_exports_table_data()['columns'], 'type', 'name');

	$GLOBALS['__test_column_types'] = ['graph_exports' => array_map(fn (string $type): array => ['type' => $type], $types)];
}

it('checks a value against the column in the database, also before the upgrade widened it', function () {
	gexport_test_column_types(['export_host' => 'varchar(64)']);

	expect(gexport_too_long_fields(['export_host' => str_repeat('h', 64)]))->toBe([])
		->and(gexport_too_long_fields(['export_host' => str_repeat('h', 65)]))->toBe(['export_host' => 64])
		->and(gexport_too_long_fields(['export_host' => str_repeat('h', 255)]))->toBe(['export_host' => 64]);
});

it('names the fields whose value does not fit in its column', function () {
	gexport_test_column_types();

	$widths = ['name' => 64, 'export_directory' => 255, 'export_temp_directory' => 255, 'export_host' => 255, 'export_port' => 5, 'export_user' => 40, 'export_password' => 64, 'export_private_key_path' => 255];
	$save   = array_map(fn (int $width): string => str_repeat("\u{e9}", $width), $widths);

	expect(gexport_too_long_fields($save + ['id' => 7, 'graph_max' => '2000', 'enabled' => 'on', 'not_a_column' => str_repeat('a', 999)]))->toBe([]);

	foreach ($widths as $column => $width) {
		expect(gexport_too_long_fields([$column => $save[$column] . 'x'] + $save))->toBe([$column => $width]);
	}
});

it('reads the submitted FTP password on Cacti versions without secret fields', function () {
	$GLOBALS['__test_request']['export_password'] = 'typed';

	$stored = gexport_test_connection();

	expect(gexport_submitted_password(gexport_test_connection(['export_host' => 'other.example.com']), $stored, 'gexport_test_no_such_reader'))->toBe('typed')
		->and(gexport_password_required(gexport_test_connection(['export_host' => 'other.example.com', 'export_password' => '']), $stored, 'gexport_test_no_such_reader'))->toBeFalse();
});

it('connects with TLS for the FTPS method and with plain FTP only for FTP', function (string $type, string $expected) {
	global $aFtpExport;

	$export = gexport_test_export([
		'export_type'     => $type,
		'export_port'     => '',
		'export_password' => '',
		'export_passive'  => '',
	]);

	export_pre_ftp_upload($export);

	expect($aFtpExport['type'])->toBe($expected);
})->with([
	'FTPS'  => ['sftp', 'sftp'],
	'FTP'   => ['ftp', 'ftp'],
]);

it('uses ftp_ssl_connect() for the sftp transport and ftp_connect() for ftp', function () {
	$source = plugin_test_read_source('includes/functions.php');
	$start  = strpos($source, 'function export_ftp_php_execute(');
	$body   = substr($source, $start, strpos($source, "\nfunction ", $start + 1) - $start);

	expect($body)->toContain('$stFtpType = $aFtpExport[\'type\'];')
		->and($body)->toMatch("/case 'ftp':\s+\\\$oFtpConnection = ftp_connect\(/")
		->and($body)->toMatch("/case 'sftp':\s+\\\$oFtpConnection = ftp_ssl_connect\(/");
});

it('draws the FTP password as a secret field and labels FTPS honestly', function () {
	$GLOBALS['config']['library_path'] = sys_get_temp_dir() . '/gexport-test-lib-stub';

	if (!is_dir($GLOBALS['config']['library_path'])) {
		mkdir($GLOBALS['config']['library_path'], 0777, true);
	}

	file_put_contents($GLOBALS['config']['library_path'] . '/database.php', "<?php\n");
	file_put_contents($GLOBALS['config']['library_path'] . '/functions.php', "<?php\n");
	test_set_current_page('');

	gexport_config_arrays();

	$fields = $GLOBALS['fields_export_edit'];

	expect($fields['export_password']['secret'])->toBeTrue()
		->and($fields['export_password']['form_id'])->toBe('|arg1:id|')
		->and($fields['export_type']['array']['sftp'])->toBe('FTPS (FTP over TLS)');
});

it('escapes tree, branch, device, template and data query labels in the exported site', function () {
	$GLOBALS['__test_allowed_trees']   = [['id' => 3, 'name' => 'Tree']];
	$GLOBALS['__test_allowed_graphs']  = [['local_graph_id' => 5]];
	$GLOBALS['__test_graph_templates'] = [['id' => 4, 'name' => '<i>template</i>']];
	$GLOBALS['__test_dq_indexes']      = ['eth0' => '<img src=x onerror=alert(1)>'];

	gexport_test_mock_db('db_fetch_cell_prepared', 'SELECT name FROM graph_tree', '<b>tree</b>');
	gexport_test_mock_db('db_fetch_cell_prepared', 'SELECT description FROM host', '<script>device</script>');
	gexport_test_mock_db('db_fetch_cell_prepared', 'SELECT count(*)', 0);
	gexport_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'AND host_id = 0') !== false && $params === [3, 0];
	}, [['id' => 11, 'title' => '<u>branch</u>']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'host_grouping_type') !== false && $params === [3, 0];
	}, [['host_id' => 20, 'host_grouping_type' => 1], ['host_id' => 21, 'host_grouping_type' => 2]]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'FROM snmp_query AS sq', [['id' => 9, 'name' => '<i>query</i>']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_local AS gl', [['snmp_index' => 'eth0']]);

	$export = gexport_test_export();

	tree_site_export($export, $this->exportPath);

	$html = file_get_contents($this->exportPath . '/index.html');

	expect($html)->toContain('&lt;b&gt;tree&lt;/b&gt;')
		->toContain('&lt;u&gt;branch&lt;/u&gt;')
		->toContain('&lt;script&gt;device&lt;/script&gt;')
		->toContain('&lt;i&gt;template&lt;/i&gt;')
		->toContain('&lt;i&gt;query&lt;/i&gt;')
		->toContain('&lt;img src=x onerror=alert(1)&gt;')
		->toContain('var theme="modern";')
		->not->toContain('<script>device')
		->not->toContain('<img src=x');
});

it('escapes site, device template, graph template and data query labels in the exported site', function () {
	$GLOBALS['__test_allowed_graphs']  = [['local_graph_id' => 5]];
	$GLOBALS['__test_graph_templates'] = [['id' => 4, 'name' => '<i>host template</i>']];
	$GLOBALS['__test_dq_indexes']      = ['1' => '<script>index</script>'];

	gexport_test_mock_db('db_fetch_row_prepared', 'FROM sites', ['id' => 5, 'name' => '<b>site</b>']);
	gexport_test_mock_db('db_fetch_cell_prepared', 'SELECT description FROM host', '<script>device</script>');
	gexport_test_mock_db('db_fetch_assoc_prepared', 'FROM host_template AS dt', [['type' => 'site_dt', 'id' => 2, 'name' => '<i>device template</i>']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'SELECT DISTINCT id AS host_id', [['host_id' => 20, 'host_grouping_type' => '1']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [['type' => 'site_gt', 'id' => 4, 'name' => '<i>graph template</i>']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', '"site_dq" AS type', [['type' => 'site_dq', 'id' => 9, 'name' => '<i>site query</i>']]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'SELECT id FROM host WHERE site_id', [['id' => 20]]);
	gexport_test_mock_db('db_fetch_assoc_prepared', 'ON gl.host_id=h.id', [['host_id' => 20, 'snmp_index' => '1']]);

	$export = gexport_test_export([
		'export_presentation' => 'preview',
		'graph_site'          => '5',
		'export_theme'        => "modern';alert(1);'",
	]);

	tree_site_export($export, $this->exportPath);

	$html = file_get_contents($this->exportPath . '/index.html');

	expect($html)->toContain('&lt;b&gt;site&lt;/b&gt;')
		->toContain('&lt;i&gt;device template&lt;/i&gt;')
		->toContain('&lt;script&gt;device&lt;/script&gt;')
		->toContain('&lt;i&gt;host template&lt;/i&gt;')
		->toContain('&lt;i&gt;graph template&lt;/i&gt;')
		->toContain('&lt;i&gt;site query&lt;/i&gt;')
		->toContain('&lt;script&gt;index&lt;/script&gt;')
		->toContain('var theme="modern";')
		->not->toContain('<script>index')
		->not->toContain('alert(1)');
});

it('escapes the graph title and RRA names on each exported graph page', function () {
	$GLOBALS['__test_graph_title'] = '<script>title</script>';
	$GLOBALS['__test_graph_rras']  = [['id' => 1, 'name' => '<b>Daily</b>', 'timespan' => 86400]];
	test_set_config_option('poller_interval', 300);

	export_graph_files(gexport_test_export(['export_theme' => '../../../tmp']), 0, $this->exportPath, 42);

	$html = file_get_contents($this->exportPath . '/graph_42.html');

	expect($html)->toContain('Graph - &lt;script&gt;title&lt;/script&gt;')
		->toContain('&lt;b&gt;Daily&lt;/b&gt;')
		->not->toContain('<script>')
		->and($GLOBALS['__test_rrd_graphs'])->toHaveCount(3)
		->and(array_unique(array_column($GLOBALS['__test_rrd_graphs'], 'theme')))->toBe(['modern']);
});
