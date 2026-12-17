<?php
// Poll tally-storage helpers, ported from official eFiction 3.5.91 (their
// blocks/poll/results.php; GPL v2, same lineage). Only the storage seam is
// carried: the live-vote counting, rendering, and CSRF treatment stay the
// fork's own (admin.php verifies the token on every admin POST).
if(!defined("_CHARSET")) exit( );

// The live votes table may be MyISAM: serialize close vs cast by poll,
// without relying on rollback or LOCK TABLES privileges. The lock is
// connection-scoped. Guarded like the fork's other helpers because the
// poll block and the poll admin both load this file.
if(!function_exists("ef_poll_with_lock")) {
function ef_poll_with_lock($id, $action) {
	global $dbname;
	$name = 'ef-poll-'.sha1($dbname.':'.TABLEPREFIX.':'.(int)$id);
	$lock = dbrow(dbquery("SELECT GET_LOCK('$name', 5)"));
	if((int)($lock[0] ?? 0) !== 1) return false;
	try { return $action(); }
	finally { dbquery("SELECT RELEASE_LOCK('$name')"); }
}
}

// Widen poll_results to MEDIUMTEXT on the first staff close/create or block
// initialization, never on public reads, so a long-running poll's tally
// vector is no longer truncated by the legacy varchar(250) column.
// Idempotent; legacy zero dates are copied without coercion and the
// connection's sql_mode is restored afterwards (3.5.x tables carry
// zero-date defaults that a strict-mode rebuild would reject).
if(!function_exists("ef_poll_upgrade_schema")) {
function ef_poll_upgrade_schema() {
	return ef_poll_with_lock(0, function() {
		$table = TABLEPREFIX.'fanfiction_poll';
		$result = dbassoc(dbquery("SHOW COLUMNS FROM `$table` WHERE Field = 'poll_results'"));
		$end = dbassoc(dbquery("SHOW COLUMNS FROM `$table` WHERE Field = 'poll_end'"));
		if(!$result || !$end) return false;
		$changes = array();
		if(!in_array(strtolower($result['Type']), array('mediumtext', 'longtext'), true)) $changes[] = 'MODIFY poll_results MEDIUMTEXT NULL';
		if($end['Null'] !== 'YES') $changes[] = 'MODIFY poll_end DATETIME NULL DEFAULT NULL';
		if(!$changes) return true;
		// Copy legacy zero dates without coercing them; restore the connection's mode.
		$mode = dbrow(dbquery('SELECT @@SESSION.sql_mode'));
		if(!$mode || !dbquery("SET SESSION sql_mode = ''")) return false;
		try { return (bool)dbquery("ALTER TABLE `$table` ".implode(', ', $changes)); }
		finally { dbquery("SET SESSION sql_mode = '".escapestring($mode[0])."'"); }
	});
}
}
