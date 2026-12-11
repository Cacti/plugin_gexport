<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The NcFTP export passes the FTP password in a private login file rather
 * than on the ncftpput command line, and names the remote directory and the
 * files to upload as separate arguments.
 *
 * A stand-in ncftpput placed first on PATH records its arguments and the
 * login file it was given, so the real command line is what is checked.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	$GLOBALS['__test_cacti_log'] = [];

	$this->cwd  = getcwd();
	$this->path = getenv('PATH');
	$this->work = realpath(sys_get_temp_dir()) . '/gexport-ncftp-test-' . uniqid();
	$this->log  = $this->work . '/ncftpput.json';

	mkdir($this->work . '/bin', 0777, true);
	mkdir($this->work . '/stage/graphs', 0777, true);
	file_put_contents($this->work . '/stage/index.html', 'index');

	$fake = <<<'FAKE'
<?php
$args  = array_slice($argv, 1);
$index = array_search('-f', $args, true);
$file  = $index === false ? '' : $args[$index + 1];

clearstatcache();

file_put_contents(getenv('GEXPORT_NCFTP_LOG'), json_encode([
	'args'     => $args,
	'cwd'      => getcwd(),
	'file'     => $file,
	'mode'     => $file === '' ? 0 : fileperms($file) & 0777,
	'dir_mode' => $file === '' ? 0 : fileperms(dirname($file)) & 0777,
	'owner'    => $file === '' ? -1 : fileowner($file),
	'contents' => $file === '' ? '' : file_get_contents($file),
]));

exit((int) getenv('GEXPORT_NCFTP_EXIT'));
FAKE;

	file_put_contents($this->work . '/bin/ncftpput', '#!' . PHP_BINARY . "\n" . $fake);
	chmod($this->work . '/bin/ncftpput', 0700);

	putenv('PATH=' . $this->work . '/bin:' . $this->path);
	putenv('GEXPORT_NCFTP_LOG=' . $this->log);

	$GLOBALS['aFtpExport'] = [
		'server'    => 'ftp.example.com',
		'remotedir' => '/upload',
		'port'      => '21',
		'username'  => 'cacti',
		'password'  => 'pa ss#$w0rd',
		'passive'   => true,
	];
});

afterEach(function () {
	chdir($this->cwd);
	putenv('PATH=' . $this->path);
	putenv('GEXPORT_NCFTP_LOG');
	putenv('GEXPORT_NCFTP_EXIT');

	delTree($this->work);
});

it('keeps the password off the ncftpput command line', function () {
	expect(export_ftp_ncftpput_execute($this->work . '/stage'))->toBe('');

	$run = json_decode((string) file_get_contents($this->log), true);

	expect($run['args'])->not->toContain('-p')
		->and(implode(' ', $run['args']))->not->toContain('pa ss#$w0rd')
		->and($run['args'])->toContain('-f')
		->and($run['args'])->not->toContain('ftp.example.com');
});

it('writes a 0600 login file owned by the poller user in a private directory, and removes it', function () {
	export_ftp_ncftpput_execute($this->work . '/stage');

	$run = json_decode((string) file_get_contents($this->log), true);

	expect($run['contents'])->toBe("host ftp.example.com\nuser cacti\npass pa ss#\$w0rd\n")
		->and($run['mode'])->toBe(0600)
		->and($run['dir_mode'])->toBe(0700)
		->and($run['owner'])->toBe(getmyuid())
		->and(dirname($run['file']))->toStartWith(rtrim(sys_get_temp_dir(), '/') . '/gexport-ncftp-')
		->and(file_exists($run['file']))->toBeFalse()
		->and(file_exists(dirname($run['file'])))->toBeFalse();
});

it('names the remote directory and the files to upload as separate arguments', function () {
	export_ftp_ncftpput_execute($this->work . '/stage');

	$run = json_decode((string) file_get_contents($this->log), true);

	expect(array_slice($run['args'], 2))->toBe(['-R', '-V', '-r', '1', '-F', '-P', '21', '/upload', '.'])
		->and($run['cwd'])->toBe($this->work . '/stage');
});

it('does not run ncftpput when a login value holds a line break', function () {
	$GLOBALS['aFtpExport']['password'] = "secret\nhost elsewhere.example.com";

	expect(export_ftp_ncftpput_execute($this->work . '/stage'))->toContain('Unable to write the ncftpput login file')
		->and(export_ftp_ncftpput_execute($this->work . '/missing'))->toBe('Export directory does not exist for ncftpput.')
		->and(file_exists($this->log))->toBeFalse()
		->and(glob(rtrim(sys_get_temp_dir(), '/') . '/gexport-ncftp-*/login.cfg') ?: [])->toBeEmpty();
});

it('reports an ncftpput failure so the run is recorded as failed', function (string $code, string $expected) {
	putenv('GEXPORT_NCFTP_EXIT=' . $code);

	expect(export_ftp_ncftpput_execute($this->work . '/stage'))->toBe($expected);
})->with([
	'transfer failed' => ['3', 'Ncftpput returned: Transfer failed.'],
	'unknown code'    => ['42', 'Ncftpput returned: Unknown error 42.'],
]);
