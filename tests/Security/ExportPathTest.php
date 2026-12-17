<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The export directory is canonicalized before the system and Cacti path
 * checks, and checked before anything is created, copied or deleted.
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

	/*
	 * export_fatal() exits, which would end the run with status 0 part way
	 * through a test. Fail the run instead if a test never reaches afterEach.
	 */
	register_shutdown_function(function () {
		if (!empty($GLOBALS['__gexport_path_test_running'])) {
			fwrite(STDERR, "The export exited during an export path test.\n");

			exit(1);
		}
	});
});

beforeEach(function () {
	gexport_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']            = [];
	$GLOBALS['__test_allowed_trees']       = [];
	$GLOBALS['__test_allowed_graphs']      = [];
	$GLOBALS['__test_allowed_tree_calls']  = [];
	$GLOBALS['__test_allowed_graph_calls'] = [];
	test_set_current_page('');

	$this->basePath = $GLOBALS['config']['base_path'];
	$this->osName   = $GLOBALS['config']['cacti_server_os'];
	$this->work     = realpath(sys_get_temp_dir()) . '/gexport-path-' . uniqid();

	// A stand-in Cacti install, so refusals can be shown to leave it untouched.
	$this->cacti = $this->work . '/cacti';

	mkdir($this->cacti . '/rra', 0777, true);
	mkdir($this->cacti . '/plugins/gexport', 0777, true);
	mkdir($this->cacti . '/include', 0777, true);
	mkdir($this->work . '/exports', 0777, true);

	file_put_contents($this->cacti . '/rra/keep.rrd', 'rrd');
	file_put_contents($this->cacti . '/include/config.php', '<?php');

	$GLOBALS['__gexport_path_test_running'] = true;
});

afterEach(function () {
	$GLOBALS['__gexport_path_test_running'] = false;

	unset($GLOBALS['__test_config_options']['export_type']);

	$GLOBALS['config']['base_path']       = $this->basePath;
	$GLOBALS['config']['cacti_server_os'] = $this->osName;

	foreach (glob($this->work . '/*') ?: [] as $entry) {
		if (is_link($entry)) {
			unlink($entry);
		}
	}

	delTree($this->work);
});

/**
 * Returns a local export definition that writes to the given directory.
 *
 * @param string $path      The Export Directory.
 * @param array  $overrides Columns to replace in the definition.
 *
 * @return array The graph_exports row.
 */
function gexport_test_path_export(string $path, array $overrides = []): array {
	return array_merge([
		'id'                    => 12,
		'name'                  => 'Path Export',
		'enabled'               => 'on',
		'export_type'           => 'local',
		'export_directory'      => $path,
		'export_temp_directory' => '',
		'export_presentation'   => 'preview',
		'export_effective_user' => 0,
		'export_expand_hosts'   => 'off',
		'export_theme'          => 'modern',
		'export_clear'          => 'on',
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
	], $overrides);
}

/**
 * Returns the last_error recorded for an export that was refused.
 *
 * @return string The recorded error, or '' when none was recorded.
 */
function gexport_test_recorded_error(): string {
	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'], 'SET last_error = ?')) {
			return (string) $call['params'][0];
		}
	}

	return '';
}

/**
 * Builds a path that climbs from $from to the file system root with '..'
 * segments and then descends into $to.
 *
 * @param string $from An absolute, canonical directory.
 * @param string $to   An absolute directory.
 *
 * @return string The traversing path.
 */
function gexport_test_climb(string $from, string $to): string {
	return $from . str_repeat('/..', substr_count($from, '/')) . $to;
}

it('refuses an export path that climbs into a system directory, before writing anything', function () {
	$target = gexport_test_climb($this->work . '/exports', '/usr/share');
	$export = gexport_test_path_export($target);

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toBe("Export path '/usr/share' is within a system path '/usr'.  Can not continue.")
		->and(is_dir('/usr/share/js'))->toBeFalse()
		->and(is_dir('/usr/share/graphs'))->toBeFalse();

	$claimed = array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'SET export_pid = ?'));

	expect($claimed)->toBeEmpty();
});

it('refuses an export path that climbs into the Cacti tree, and creates and deletes nothing', function () {
	$GLOBALS['config']['base_path'] = $this->cacti;

	$export = gexport_test_path_export($this->cacti . '/plugins/gexport/../../rra');

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toBe("Export path '" . $this->cacti . "/rra' is potentially within a Cacti system path 'rra'.  Can not continue.")
		->and(file_get_contents($this->cacti . '/rra/keep.rrd'))->toBe('rrd')
		->and(scandir($this->cacti . '/rra'))->toBe(['.', '..', 'keep.rrd']);
});

it('refuses a new export directory under the Cacti tree reached through ..', function () {
	$GLOBALS['config']['base_path'] = $this->cacti;

	$export = gexport_test_path_export($this->work . '/exports/../cacti/include/site');

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toContain("Export path '" . $this->cacti . "/include/site' is potentially within a Cacti system path 'include'")
		->and(file_exists($this->cacti . '/include/site'))->toBeFalse()
		->and(scandir($this->cacti . '/include'))->toBe(['.', '..', 'config.php']);
});

it('refuses .. in the part of the path that does not exist yet', function () {
	$export = gexport_test_path_export($this->work . '/exports/new/../../cacti/rra');

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toContain('can not be resolved to a directory')
		->and(file_exists($this->work . '/exports/new'))->toBeFalse()
		->and(file_get_contents($this->cacti . '/rra/keep.rrd'))->toBe('rrd');
});

it('refuses a symbolic link that points into a protected directory', function () {
	$GLOBALS['config']['base_path'] = $this->cacti;

	symlink($this->cacti . '/rra', $this->work . '/graphs-link');

	$export = gexport_test_path_export($this->work . '/graphs-link');

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toContain("Export path '" . $this->cacti . "/rra' is potentially within a Cacti system path 'rra'")
		->and(scandir($this->cacti . '/rra'))->toBe(['.', '..', 'keep.rrd']);
});

it('refuses a symbolic link that resolves nowhere, since mkdir() would follow it', function () {
	symlink($this->work . '/missing/target', $this->work . '/dangling');

	$export = gexport_test_path_export($this->work . '/dangling/site');

	expect(run_export($export))->toBe(0)
		->and(gexport_test_recorded_error())->toContain('can not be resolved to a directory')
		->and(file_exists($this->work . '/missing'))->toBeFalse();
});

it('accepts a linked export directory whose real path only resembles a protected name', function () {
	mkdir($this->work . '/catalog/logs-archive', 0777, true);
	symlink($this->work . '/catalog/logs-archive', $this->work . '/graphs-link');

	$export = gexport_test_path_export($this->work . '/graphs-link', ['export_clear' => '']);

	run_export($export);

	expect(gexport_test_recorded_error())->toBe('')
		->and(is_file($this->work . '/catalog/logs-archive/index.html'))->toBeTrue();
});

it('refuses a path in a protected Cacti directory that is itself a link, in either form', function () {
	mkdir($this->work . '/archive', 0777, true);
	symlink($this->work . '/archive', $this->cacti . '/log');

	expect(check_cacti_paths($this->cacti, $this->work . '/archive/site'))
		->toBe("Export path '" . $this->work . "/archive/site' is potentially within a Cacti system path 'log'.  Can not continue.")
		->and(check_cacti_paths($this->cacti, $this->cacti . '/log/site'))
		->toBe("Export path '" . $this->cacti . "/log/site' is potentially within a Cacti system path 'log'.  Can not continue.");
});

it('checks system paths against their resolved forms, and leaves linked home directories usable', function (string $path, string $expected) {
	$root = $this->work . '/root';

	// /etc and /home are links, as on macOS (/private/etc) and FreeBSD (/usr/home)
	mkdir($root . '/private/etc', 0777, true);
	mkdir($root . '/usr/home/cacti', 0777, true);
	mkdir($root . '/var/logs', 0777, true);
	symlink($root . '/private/etc', $root . '/etc');
	symlink($root . '/usr/home', $root . '/home');

	$path     = str_replace('ROOT', $root, $path);
	$expected = $expected === '' ? '' : "Export path '" . $path . "' is within a system path '" . $expected . "'.  Can not continue.";

	expect(check_system_paths($path, $root))->toBe($expected);
})->with([
	'resolved /etc'         => ['ROOT/private/etc/graphs', '/etc'],
	'home below /usr'       => ['ROOT/usr/home/cacti/graphs', ''],
	'rest of /usr'          => ['ROOT/usr/share/graphs', '/usr'],
	'similar name'          => ['ROOT/var/logs/graphs', ''],
	'protected directory'   => ['ROOT/var/log', '/var/log'],
]);

it('refuses parents of system directories and shared top-level directories', function (string $path, string $expected) {
	$root = $this->work . '/root';

	mkdir($root . '/usr/home', 0777, true);
	mkdir($root . '/var/log', 0777, true);
	mkdir($root . '/opt', 0777, true);
	symlink($root . '/usr/home', $root . '/home');

	expect(check_system_paths(str_replace('ROOT', $root, $path), $root))->toBe(str_replace('ROOT', $root, $expected));
})->with([
	'parent of /var/log' => ['ROOT/var', "Export path 'ROOT/var' is a parent folder of the system path '/var/lib'.  Can not continue."],
	'/opt itself'        => ['ROOT/opt', "Export path 'ROOT/opt' is the shared directory '/opt'.  Can not continue."],
	'resolved /home'     => ['ROOT/usr/home', "Export path 'ROOT/usr/home' is the shared directory '/home'.  Can not continue."],
	'below /opt'         => ['ROOT/opt/graphs', ''],
]);

it('exempts home directories only where /home resolves into /usr', function () {
	$root = $this->work . '/root';

	mkdir($root . '/etc/homes/cacti', 0777, true);
	symlink($root . '/etc/homes', $root . '/home');

	expect(check_system_paths($root . '/etc/homes/cacti', $root))
		->toBe("Export path '" . $root . "/etc/homes/cacti' is within a system path '/etc'.  Can not continue.");
});

it('exports to a normal path that does not exist yet', function () {
	$export = gexport_test_path_export($this->work . '/exports/./site/', ['export_clear' => '']);

	run_export($export);

	expect(gexport_test_recorded_error())->toBe('')
		->and(is_file($this->work . '/exports/site/index.html'))->toBeTrue()
		->and(is_dir($this->work . '/exports/site/graphs'))->toBeTrue();
});

it('clears the previous contents of a normal export directory', function () {
	mkdir($this->work . '/exports/site');
	file_put_contents($this->work . '/exports/site/stale.html', 'old');

	$export = gexport_test_path_export($this->work . '/exports/site');

	run_export($export);

	expect(gexport_test_recorded_error())->toBe('')
		->and(file_exists($this->work . '/exports/site/stale.html'))->toBeFalse()
		->and(is_file($this->work . '/exports/site/index.html'))->toBeTrue();
});

it('canonicalizes export paths', function (string $path, string $expected) {
	$work = $this->work;

	symlink($work . '/exports', $work . '/exports-link');

	expect(gexport_canonical_path(str_replace('WORK', $work, $path)))->toBe(str_replace('WORK', $work, $expected));
})->with([
	'existing'                => ['WORK/exports', 'WORK/exports'],
	'existing through ..'     => ['WORK/cacti/../exports', 'WORK/exports'],
	'new below existing'      => ['WORK/exports/a/b', 'WORK/exports/a/b'],
	'dot and trailing slash'  => ['WORK/exports/./a/', 'WORK/exports/a'],
	'link resolved'           => ['WORK/exports-link/a', 'WORK/exports/a'],
	'.. in the new part'      => ['WORK/exports/a/../b', ''],
	'blank'                   => ['  ', ''],
]);

it('refuses an export path that is too short', function () {
	expect(gexport_check_export_path('/x'))->toBe([
		'path'    => '/x',
		'problem' => "Export path '/x' is not long enough.  Export can not continue.",
	]);
});

it('checks the Cacti paths', function (string $path, string $expected) {
	test_set_config_option('export_type', 'local');

	expect(check_cacti_paths('/opt/cacti', $path))->toBe($expected);
})->with([
	'outside'          => ['/srv/graphs', ''],
	'similar names'    => ['/srv/catalog/logs', ''],
	'other directory'  => ['/opt/cacti/exports', ''],
	'system directory' => ['/opt/cacti/log/site', "Export path '/opt/cacti/log/site' is potentially within a Cacti system path 'log'.  Can not continue."],
	'cli directory'    => ['/opt/cacti/cli', "Export path '/opt/cacti/cli' is potentially within a Cacti system path 'cli'.  Can not continue."],
	'api directory'    => ['/opt/cacti/api', "Export path '/opt/cacti/api' is potentially within a Cacti system path 'api'.  Can not continue."],
	'mibs directory'   => ['/opt/cacti/mibs/x', "Export path '/opt/cacti/mibs/x' is potentially within a Cacti system path 'mibs'.  Can not continue."],
	'web root'         => ['/opt/cacti', "Export path '/opt/cacti' is the Cacti web root.  Can not continue."],
	'parent'           => ['/opt', "Export path '/opt' is a parent folder from the Cacti web root.  Can not continue."],
]);

it('checks the system paths', function (string $path, string $expected) {
	expect(check_system_paths($path))->toBe($expected);
})->with([
	'outside'      => ['/srv/graphs', ''],
	'unix'         => ['/var/log/graphs', "Export path '/var/log/graphs' is within a system path '/var/log'.  Can not continue."],
	'windows name' => ['C:\\Windows\\graphs', "Export path 'C:\\Windows\\graphs' is within a system path 'windows'.  Can not continue."],
	'program x86'  => ['C:\\Program Files (x86)\\Cacti', "Export path 'C:\\Program Files (x86)\\Cacti' is within a system path 'program files (x86)'.  Can not continue."],
	'programdata'  => ['D:/ProgramData/graphs', "Export path 'D:/ProgramData/graphs' is within a system path 'programdata'.  Can not continue."],
	'network share'=> ['\\\\host\\c$\\Windows\\x', "Export path '\\\\host\\c$\\Windows\\x' is within a system path 'windows'.  Can not continue."],
	'drive root'   => ['D:\\', "Export path 'D:\\' is a drive, share or users directory.  Can not continue."],
	'share root'   => ['//host/graphs', "Export path '//host/graphs' is a drive, share or users directory.  Can not continue."],
	'users'        => ['C:/Users', "Export path 'C:/Users' is a drive, share or users directory.  Can not continue."],
	'below users'  => ['C:/Users/cacti/graphs', ''],
	'windows-like' => ['/srv/windows-shares', ''],
	'not at root'  => ['D:/exports/windows', ''],
]);

it('stages each export type in its own directory', function (array $overrides, string $os, string $expected) {
	$GLOBALS['config']['cacti_server_os'] = $os;

	$temp = getenv('TEMP');

	// TEMP is usually unset on Linux; it must not decide where staging goes
	putenv('TEMP');

	try {
		$export = gexport_test_path_export('/srv/graphs', $overrides);

		expect(gexport_export_directory($export))->toBe(str_replace('SYSTEMP', rtrim(sys_get_temp_dir(), '/'), $expected));
	} finally {
		putenv($temp === false ? 'TEMP' : 'TEMP=' . $temp);
	}
})->with([
	'local'               => [['export_type' => 'local'], 'unix', '/srv/graphs'],
	'ftp'                 => [['export_type' => 'ftp'], 'unix', 'SYSTEMP/cacti-ftp-temp-12'],
	'ftps'                => [['export_type' => 'sftp'], 'unix', 'SYSTEMP/cacti-ftp-temp-12'],
	'ncftp'               => [['export_type' => 'ftp_nc'], 'unix', '/tmp/cacti-ftp-temp-12'],
	'rsync'               => [['export_type' => 'rsync'], 'unix', '/tmp/cacti-rsync-temp-12'],
	'scp'                 => [['export_type' => 'scp'], 'unix', '/tmp/cacti-scp-temp-12'],
	'scp on windows'      => [['export_type' => 'scp'], 'win32', 'SYSTEMP/cacti-scp-temp-12'],
	'local scratch'       => [['export_type' => 'rsync', 'export_temp_directory' => "/scratch/ \n"], 'unix', '/scratch/cacti-rsync-temp-12'],
]);

it('deletes only through the canonical path', function () {
	mkdir($this->work . '/exports/site');
	file_put_contents($this->work . '/exports/site/keep.html', 'keep');
	symlink($this->work . '/exports/site', $this->work . '/site-link');

	expect(delTree($this->work . '/site-link', true))->toBeFalse()
		->and(delTree($this->work . '/exports/../exports/site', true))->toBeFalse()
		->and(delTree($this->work . '/exports/missing', true))->toBeFalse()
		->and(file_get_contents($this->work . '/exports/site/keep.html'))->toBe('keep')
		->and(delTree($this->work . '/exports/site', true))->toBe(0)
		->and(scandir($this->work . '/exports/site'))->toBe(['.', '..']);
});

it('removes a link from the staging directory without emptying its target', function () {
	mkdir($this->work . '/stage/graphs', 0777, true);
	file_put_contents($this->work . '/stage/graphs/a.png', 'png');
	symlink($this->cacti . '/rra', $this->work . '/stage/graphs/rra-link');

	$export = gexport_test_path_export('/srv/graphs', ['export_temp_directory' => $this->work]);

	export_post_ftp_upload($export, $this->work . '/stage');

	expect(file_exists($this->work . '/stage'))->toBeFalse()
		->and(scandir($this->cacti . '/rra'))->toBe(['.', '..', 'keep.rrd']);
});

it('creates a fresh staging directory with a random name and mode 0700', function () {
	$first  = gexport_create_staging_directory($this->work . '/scratch', 'cacti-rsync-temp-12');
	$second = gexport_create_staging_directory($this->work . '/scratch', 'cacti-rsync-temp-12');

	expect($first['problem'])->toBe('')
		->and($first['path'])->toMatch('#/scratch/cacti-rsync-temp-12-[0-9a-f]{16}$#')
		->and($second['path'])->not->toBe($first['path'])
		->and(fileperms($first['path']) & 0777)->toBe(0700)
		->and(fileperms($this->work . '/scratch') & 0777)->toBe(0700);
});

it('refuses a staging directory that is not owned by the user running the export', function () {
	$staging = gexport_create_staging_directory($this->work, 'cacti-scp-temp-12', getmyuid() + 1);

	expect($staging['problem'])->toBe("Staging directory '" . $staging['path'] . "' is not a directory owned by the user running the export.  Export can not continue.");
});

it('refuses to stage an export when the user running it can not be determined', function () {
	expect(gexport_create_staging_directory($this->work, 'cacti-scp-temp-12', -1))->toBe([
		'path'    => '',
		'problem' => 'Unable to determine the user running the export, so its staging directory can not be checked.  Export can not continue.',
	])->and(glob($this->work . '/cacti-scp-temp-12-*'))->toBe([]);
});

it('finds the user running the export without the POSIX functions', function () {
	expect(gexport_effective_uid(false))->toBe(posix_geteuid())
		->and(gexport_effective_uid())->toBe(posix_geteuid());
});

it('refuses a staging directory that can not be created', function () {
	file_put_contents($this->work . '/scratch', '');

	expect(gexport_create_staging_directory($this->work . '/scratch', 'cacti-scp-temp-12'))->toBe([
		'path'    => '',
		'problem' => "Unable to create a staging directory in '" . $this->work . "/scratch'.  Export can not continue.",
	]);
});

it('does not use a directory placed at the old fixed staging name, and removes its own', function () {
	symlink($this->work . '/exports', $this->work . '/cacti-ftp-temp-12');

	$export = gexport_test_path_export('/upload', [
		'export_type'           => 'ftp_nc',
		'export_host'           => 'ftp.example.com',
		'export_user'           => 'cacti',
		'export_password'       => "secret\nline",
		'export_port'           => '21',
		'export_passive'        => 'on',
		'export_temp_directory' => $this->work,
	]);

	run_export($export);

	expect(scandir($this->work . '/exports'))->toBe(['.', '..'])
		->and(glob($this->work . '/cacti-ftp-temp-12-*'))->toBe([]);
});

it('records an NcFTP export as failed when the login file can not be written', function () {
	$export = gexport_test_path_export('/upload', [
		'export_type'           => 'ftp_nc',
		'export_host'           => 'ftp.example.com',
		'export_user'           => 'cacti',
		'export_password'       => "secret\nhost elsewhere.example.com",
		'export_port'           => '21',
		'export_passive'        => 'on',
		'export_temp_directory' => $this->work,
	]);

	run_export($export);

	$status = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => preg_match('/status\s*=\s*[02]/', $call['sql']) === 1));

	expect(gexport_test_recorded_error())->toContain('Unable to write the ncftpput login file')
		->and(end($status)['sql'])->toContain('status = 2');
});

it('refuses the home directory of the user running the export', function () {
	$home = posix_getpwuid(posix_geteuid())['dir'];

	expect(check_system_paths($home))->toContain('Can not continue.')
		->and(check_system_paths($home . '/cacti-graphs-' . uniqid()))->not->toContain('home directory of the user');
});

it('removes staging directories that earlier runs left behind', function () {
	mkdir($this->work . '/cacti-rsync-temp-12/graphs', 0777, true);
	mkdir($this->work . '/cacti-rsync-temp-12-0123456789abcdef');
	mkdir($this->work . '/cacti-rsync-temp-12-fedcba9876543210');
	mkdir($this->work . '/cacti-rsync-temp-120');
	mkdir($this->work . '/cacti-rsync-temp-12-backup');
	touch($this->work . '/cacti-rsync-temp-12-backup', time() - 2 * 86400);
	touch($this->work . '/cacti-rsync-temp-12-0123456789abcdef', time() - 2 * 86400);
	symlink($this->work . '/exports', $this->work . '/cacti-scp-temp-12');
	file_put_contents($this->work . '/exports/keep.html', 'keep');

	gexport_remove_stale_staging($this->work, 'cacti-rsync-temp-12');
	gexport_remove_stale_staging($this->work, 'cacti-scp-temp-12');

	expect(file_exists($this->work . '/cacti-rsync-temp-12'))->toBeFalse()
		->and(file_exists($this->work . '/cacti-rsync-temp-12-0123456789abcdef'))->toBeFalse()
		->and(is_dir($this->work . '/cacti-rsync-temp-12-fedcba9876543210'))->toBeTrue()
		->and(is_dir($this->work . '/cacti-rsync-temp-120'))->toBeTrue()
		->and(is_dir($this->work . '/cacti-rsync-temp-12-backup'))->toBeTrue()
		->and(file_get_contents($this->work . '/exports/keep.html'))->toBe('keep');
});

it('removes the staging directory of an rsync export when the run ends', function () {
	$path = getenv('PATH');

	mkdir($this->work . '/bin');
	file_put_contents($this->work . '/bin/rsync', "#!/bin/sh\nexit 0\n");
	chmod($this->work . '/bin/rsync', 0700);
	putenv('PATH=' . $this->work . '/bin:' . $path);

	try {
		$export = gexport_test_path_export('/srv/graphs', [
			'export_type'             => 'rsync',
			'export_args'             => '-zav',
			'export_host'             => '127.0.0.1',
			'export_user'             => 'cacti',
			'export_port'             => '',
			'export_private_key_path' => '',
			'export_sanitize_remote'  => '',
			'export_temp_directory'   => $this->work . '/scratch',
		]);

		run_export($export);
	} finally {
		putenv('PATH=' . $path);
	}

	expect(gexport_test_recorded_error())->toBe('')
		->and(scandir($this->work . '/scratch'))->toBe(['.', '..']);
});

it('leaves the remote directory readable after an rsync or scp export', function (string $type, string $args) {
	$path = getenv('PATH');
	$umask = umask(0022); // NOSONAR: fix the temporary test environment; restore it in finally.

	try {
		mkdir($this->work . '/bin');
		mkdir($this->work . '/remote');
		// CI removes the execute bit from the plugin's files, so the script is started through sh.
		file_put_contents($this->work . '/bin/' . $type, "#!/bin/sh\nexec sh " . escapeshellarg(dirname(__DIR__) . '/fixtures/remote-transfer.sh') . " \"\$@\"\n");
		chmod($this->work . '/bin/' . $type, 0700);
		putenv('GEXPORT_TRANSFER_MODE_FILE=' . $this->work . '/staging-mode');
		putenv('GEXPORT_TRANSFER_REMOTE_ROOT=' . $this->work . '/remote');
		putenv('PATH=' . $this->work . '/bin:' . $path);

		$export = gexport_test_path_export('/srv/graphs', [
			'export_type'             => $type,
			'export_args'             => $args,
			'export_host'             => '127.0.0.1',
			'export_user'             => 'cacti',
			'export_port'             => '',
			'export_private_key_path' => '',
			'export_sanitize_remote'  => '',
			'export_temp_directory'   => $this->work . '/scratch',
		]);

		run_export($export);
	} finally {
		umask($umask);
		putenv('GEXPORT_TRANSFER_MODE_FILE');
		putenv('GEXPORT_TRANSFER_REMOTE_ROOT');
		putenv('PATH=' . $path);
	}

	clearstatcache();

	expect(gexport_test_recorded_error())->toBe('')
		->and(is_dir($this->work . '/remote/graphs'))->toBeTrue()
		->and(fileperms($this->work . '/remote') & 0777)->toBe(0755)
		->and(file_get_contents($this->work . '/staging-mode'))->toStartWith('drwx------')
		->and(scandir($this->work . '/scratch'))->toBe(['.', '..']);
})->with([
	'rsync' => ['rsync', '-zav'],
	'scp'   => ['scp', '-rp'],
]);
