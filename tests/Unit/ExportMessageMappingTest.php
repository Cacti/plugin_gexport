<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the rsync/scp exit-code-to-message translators in
 * functions.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

it('maps rsync success', function () {
	expect(export_rsync_get_message(0))->toBe('Success');
});

it('maps known rsync error codes', function () {
	expect(export_rsync_get_message(23))->toBe('Partial transfer due to error');
	expect(export_rsync_get_message(35))->toBe('Timeout waiting for daemon connection');
});

it('maps unknown rsync error codes with the code appended', function () {
	expect(export_rsync_get_message(999))->toBe('Unknown error 999');
});

it('maps scp success', function () {
	expect(export_scp_get_message(0))->toBe('Operation was successful');
});

it('maps known scp error codes', function () {
	expect(export_scp_get_message(6))->toBe('File does not exist');
	expect(export_scp_get_message(74))->toBe('Connection failed');
});

dataset('gexport rsync exit codes', [
	[0, 'Success'],
	[1, 'Syntax or usage error'],
	[2, 'Protocol incompatibility'],
	[3, 'Errors selecting input/output files, dirs'],
	[4, 'Requested action not supported: an attempt was made to manipulate 64-bit files on a platform that cannot support them; or an option was specified that is supported by the client and not by the server.'],
	[5, 'Error starting client-server protocol'],
	[6, 'Daemon unable to append to log-file'],
	[10, 'Error in socket I/O'],
	[11, 'Error in file I/O'],
	[12, 'Error in rsync protocol data stream'],
	[13, 'Errors with program diagnostics'],
	[14, 'Error in IPC code'],
	[20, 'Received SIGUSR1 or SIGINT'],
	[21, 'Some error returned by waitpid()'],
	[22, 'Error allocating core memory buffers'],
	[23, 'Partial transfer due to error'],
	[24, 'Partial transfer due to vanished source files'],
	[25, 'The --max-delete limit stopped deletions'],
	[30, 'Timeout in data send/receive'],
	[35, 'Timeout waiting for daemon connection'],
]);

it('translates every rsync exit code', function (int $code, string $message) {
	expect(export_rsync_get_message($code))->toBe($message);
})->with('gexport rsync exit codes');

dataset('gexport scp exit codes', [
	[0, 'Operation was successful'],
	[1, 'General error in file copy'],
	[2, 'Destination is not directory, but it should be'],
	[3, 'Maximum symlink level exceeded'],
	[4, 'Connecting to host failed.'],
	[5, 'Connection broken'],
	[6, 'File does not exist'],
	[7, 'No permission to access file.'],
	[8, 'General error in sftp protocol'],
	[9, 'File transfer protocol mismatch'],
	[10, 'No file matches a given criteria'],
	[65, 'Host not allowed to connect'],
	[66, 'General error in ssh protocol'],
	[67, 'Key exchange failed'],
	[68, 'Reserved'],
	[69, 'MAC error'],
	[70, 'Compression error'],
	[71, 'Service not available'],
	[72, 'Protocol version not supported'],
	[73, 'Host key not verifiable'],
	[74, 'Connection failed'],
	[75, 'Disconnected by application'],
	[76, 'Too many connections'],
	[77, 'Authentication cancelled by user'],
	[78, 'No more authentication methods available'],
	[79, 'Invalid user name'],
]);

it('translates every scp exit code', function (int $code, string $message) {
	expect(export_scp_get_message($code))->toBe($message);
})->with('gexport scp exit codes');
