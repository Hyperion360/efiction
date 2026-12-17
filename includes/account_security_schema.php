<?php
// Stock account security storage (one-time reset links, remember-me
// devices, reset rate buckets), ported from official eFiction 3.5.91
// (their includes/account_security_schema.php; GPL v2, same lineage).
// DDL is only run by the installer, the fork's update.php form, and the
// fork's lazy ef_ensure_account_security_tables() - never on public reads.
function ef_account_security_table($prefix, $name) {
    return '`'.str_replace('`', '``', $prefix).'fanfiction_account_'.$name.'`';
}

function ef_account_security_schema($connection, $prefix, $install = false) {
    if (!($connection instanceof mysqli)) return false;
    $tables = array(
        'devices' => array('site, token, uid, credential, expires', '
            site CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, uid INT UNSIGNED NOT NULL,
            credential CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, expires BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (site, token), KEY by_uid (uid), KEY expiry (expires)'),
        'resets' => array('site, token, uid, credential, expires', '
            site CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, uid INT UNSIGNED NOT NULL,
            credential CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, expires BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (site, uid), UNIQUE KEY by_token (site, token), KEY by_uid (uid), KEY expiry (expires)'),
        'reset_limits' => array('rate_key, bucket, attempts', '
            rate_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            bucket BIGINT UNSIGNED NOT NULL, attempts SMALLINT UNSIGNED NOT NULL,
            PRIMARY KEY (rate_key, bucket), KEY expiry (bucket)'),
    );
    try {
        foreach ($tables as $name => list($columns, $definition)) {
            $table = ef_account_security_table($prefix, $name);
            if ($install && !$connection->query("CREATE TABLE IF NOT EXISTS $table ($definition) ENGINE=InnoDB")) return false;
            $r = $connection->query("SELECT $columns FROM $table LIMIT 0");
            if (!$r) return false;
            $r->free();
        }
        return true;
    } catch (Throwable $e) { return false; }
}
