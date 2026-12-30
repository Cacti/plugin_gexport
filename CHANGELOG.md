# ChangeLog

--- develop ---

* issue#126: Keep the remote export directory readable for the web server after an rsync or scp export; since 3.0.1 it was given mode 0700
* security#131: When the method, host, port or user of an FTP or FTPS export changes, its password has to be entered again; the stored one is kept only for the same connection
* security#131: Host names of up to 255 characters are stored, and a value that does not fit in its database column is refused instead of being shortened
* issue#131: Show the Password field for the FTP method that uses ncftpput

--- 3.0.2 ---

* issue#123: Show one picker per Tree and Site field in the export editor

--- 3.0.1 ---

* security#116: Canonicalize the export directory before the system and Cacti path checks, and check it before anything is written; Clear Directory now empties only the checked directory, and the staging clean-up removes links without following them
* security#116: Pass the NcFTP password in a private login file instead of on the ncftpput command line
* security#116: Compare the export directory with the protected system and Cacti directories as whole path segments and in their resolved forms, refuse parent folders of system directories, shared top-level directories such as `/home` and `/tmp`, whole drives and shares, and the home directory of the user running the export (for example `/var/www` itself where that is the web user's home), protect more Cacti directories and the `Program Files (x86)` and `ProgramData` Windows directories, and keep home directories usable where `/home` resolves into `/usr`
* security#116: Stage each run of a remote export in a new directory with a random name and mode 0700, check that it belongs to the user running the export, and remove it when the run ends; staging directories left by earlier versions or by runs that were stopped are removed
* issue#116: Stage FTP and FTPS exports in the system temporary directory when the `TEMP` environment variable is not set, instead of at the file system root
* issue#116: Record an NcFTP export as failed when its login file can not be written or ncftpput reports an error

--- 3.0 ---

* security: Accept only the offered Export Command Arguments for RSYNC and SCP. The value was placed on the command line unquoted, so a user with the Graph Export realm could run commands as the poller user
* security: Refuse a Remote Host, User, Export Directory or Local Scratch Directory that starts with `-` or contains control characters, which rsync, scp and ncftpput would read as an option such as `-oProxyCommand` or `--rsh`, and end the rsync and scp options with `--` before the source and destination
* security: Check each export definition before it runs, so one saved by an earlier version or changed in the database cannot reach a transfer command; the problem is recorded as the export's last error and the remaining exports still run
* security: Accept Save and the bulk actions only as POST requests, so Cacti's CSRF token is always checked and a crafted link can no longer change or run an export
* security: Keep only integer ids in the Tree and Site selections when saving, and wherever they are placed in an SQL `IN()` list; a selection with no valid id, or selected sites without devices, now exports nothing instead of every graph the Effective User may view
* security: Escape tree, branch, device, site, template and data query names, data query index values, graph titles and RRA names in the exported website
* security: Escape export, site, tree and user names and the last error message in the Graph Exports console
* security: Connect with TLS for the FTPS export method, which was labelled SFTP but connected with plain FTP, and label it "FTPS (FTP over TLS)". PHP's FTP extension does not verify the server's certificate or host name, so FTPS protects against passive eavesdropping only; use SCP or RSYNC with a known host key where an on-path attacker is a concern
* security: Stop writing the stored FTP password into the edit page on Cacti versions that support secret password fields; leave the field blank to keep it
* security: Use only installed Cacti themes in file paths, graph rendering and the exported page script
* security: Validate the Export Method, Presentation, Timing, Expand Devices and schedule fields against their allowed values, and require a numeric Effective User
* security: Note in the README that the Export Cacti Graphs Settings realm amounts to administrator access
* security: Add a version-safe CSP nonce (`plugin_gexport_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class, and move the filter selects' inline onChange handlers into the ready block, so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive; see the README for the one-time `applySkin()` snippet needed when running Cacti below 1.2.31
* issue#58: Write the combined `stats_export` value that Cacti's `ss_export()` script server function reads, so the Export statistics graph no longer shows zero
* issue#59: Skip theme and font files that distribution packages, such as Debian and Ubuntu, leave out, instead of logging PHP warnings on every export
* issue#96: Include hosts from every selected tree in tree exports, without pulling in non-device graphs or truncating long host lists
* issue#101: Bind the gexport text domain to every translation call, JSON-encode the translated strings embedded in JavaScript, fix the hi-IN plural forms, he-IL bidi characters and vi-VN entities, and remove the orphan `hi.mo` and `ka.mo` catalogs
* issue: Save the SSH Private Key Path, which the edit form submitted under a different name, so it was never stored, and pass the key to scp as its own argument when Remote Port is blank
* issue: Show the enable prompt for Enable and the disable prompt for Disable on the confirmation page, and fix the markup of the Enable page's Continue button
* issue: Build the exported navigation for every allowed tree when All Trees is selected; it was empty
* issue: Finish and close each exported graph's page when the graph has no RRAs
* issue: Pass the remote directory and the local files to `ncftpput` as separate arguments; FTP NC exports joined them and never transferred anything
* issue: Default a new export's Timing Method to Hourly, one of the values the dropdown offers
* issue: Fix the fatal ``PRIMARY KEY (`Array`)`` error that stopped the plugin tables being created on a fresh install on Cacti 1.2.29-1.2.31
* issue: Fix the fatal error when a non-empty remote FTP directory was sanitized before upload; the recursive call named the non-existent `ftp_rmdirr()`
* issue: Fix `gexport_calc_next_start()` returning an undefined value for an unrecognized or disabled export timing setting
* issue: Fix `write_branch_conf()` writing to an undefined json file path for an unrecognized branch type
* issue: Handle a missing or invalid bulk action and a missing database row in the bulk actions, Export Now and the edit page
* issue: Use PHP 8.2 syntax; the plugin now requires PHP 8.2 or later and Cacti 1.2.29 or later
* issue: Refresh the README's release and source compatibility, installation guidance and source-checked behavior
* feature: Add Ukrainian, Bosnian, Croatian, Serbian and 15 African locale catalogs
* feature: Show the filter toolbar actions as buttons
* feature: Add a `manifest.json` and an upgrade-time file prune that removes files earlier versions shipped and the development-only `tests/` tree, refuses any path outside the plugin directory, and logs anything it cannot remove
* dev: Move `functions.php` and `gexport_security.php` into `includes/` and load every file with `require`/`require_once` so a missing file fails fast
* dev: Move all schema management into `includes/database.php` and manage the `graph_exports` and `graph_exports_tasks` tables through Cacti's plugin table API, creating them with `api_plugin_db_table_create()` and refreshing them with `db_update_table()` from one shared definition
* dev: Add a Pest test suite with security, unit and integration coverage, PHPStan level 8 typing and PHPDoc for every function
* dev: Measure CI coverage with xdebug and enforce patch coverage of changed lines
* dev: Pin the CI database image, shared test dependencies and GitHub Actions, disable persisted checkout credentials, limit workflow permissions and runtime, and test PHP 8.2 through 8.6
* dev: Validate translations and the POT template in CI, and fail CI when the Cacti log is missing, unreadable or contains errors
* dev: Normalize line endings to LF and move contributor guidance to `AGENTS.md`

--- 2.1 ---

* issue#54: CMDPHP PHP ERROR WARNING
* issue#55: PNG not readable

--- 2.0 ---

* issue#37: Empty site variable may cause errors to appear
* issue#38: Searching for graph exports does not work with some international characters
* issue#39: error in functions.php
* issue#40: graph_max set to 0 does not allow any exports
* issue#41: Additional logging in export_graphs function
* issue#44: Cacti Log Warning
* issue#46: Graphs not rendering on Cacti 1.2.15
* issue: Internationalization issues on console
* issue: Updating gexport to support Cacti 1.2.15+

--- 1.4.2 ---

* issue#37: Empty site variable may cause errors to appear
* issue#38: Searching for graph exports does not work with some international characters

--- 1.4.1 ---

* issue: Corrects column naming issue introduced in 1.4

--- 1.4 ---

* feature: Added option to clear final directory
* feature: Added option to disable thumbnail creation
* feature: Added standard error messages for RSYNC and SCP calls
* feature: Added command arguments as drop done selection for RSYNC and SCP
* feature: Now multi-threaded (when threads > 0)
* issue: output from exec calls not handled properly
* issue: Fix up db checks to correctly identify upgrades required
* issue: Clear system cache before file checks
* issue: Too many logs, alter logging level for some messages

--- 1.3 ---

* issue#21: Remove ftp_delete warning
* issue: resolving issues with site export

--- 1.2 ---

* issue#12: jquery.storageapi.js not found

--- 1.1 ---

* issue#4: undefined index in site export
* issue#5: export user too narrow
* issue#6: export ftp does not function
* issue#7: rmdir warnings when performing cleanup
* issue: update text domains for i18n

--- 1.0 ---

* Initial Release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
