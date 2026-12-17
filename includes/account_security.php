<?php
// Stock account security: one-time password-reset links and remember-me
// device tokens, ported from official eFiction 3.5.91 (their
// includes/account_security.php; GPL v2, same lineage). Fork adaptations,
// under the same stance as ef_ensure_password_column: the three tables are
// created idempotently at the first write (the installer creates them on
// fresh installs, update.php offers the step to an admin), and a host that
// denies CREATE degrades safely - the reset flow refuses with a message
// instead of ever mailing a password again, and remember-me quietly stays
// session-only. A bridge (non-stock author table) never enters the new
// flow: ef_account_is_stock() gates both features.
require_once __DIR__.'/account_security_schema.php';
require_once __DIR__.'/security_cookies.php';

function ef_account_is_stock() {
    return defined('TABLEPREFIX') && defined('_AUTHORTABLE') && _AUTHORTABLE === TABLEPREFIX.'fanfiction_authors as author'
        && defined('_UIDFIELD') && _UIDFIELD === 'author.uid' && defined('_EMAILFIELD') && _EMAILFIELD === 'author.email'
        && defined('_PASSWORDFIELD') && _PASSWORDFIELD === 'author.password';
}

// Fork seam: create the storage idempotently (CREATE TABLE IF NOT EXISTS,
// then upstream's column probes). Cached per request. Returns false when
// the schema cannot be created or verified (denied CREATE, no connection).
if(!function_exists("ef_ensure_account_security_tables")) {
function ef_ensure_account_security_tables() {
	static $ok = null;
	if($ok !== null) return $ok;
	global $dbconnect;
	$ok = ef_account_security_schema($dbconnect, defined("TABLEPREFIX") ? TABLEPREFIX : '', true);
	return $ok;
}
}

// Read-only probe for update.php: the admin form must not run DDL just
// by being rendered; creation happens on the POST (or lazily at the
// first real use).
if(!function_exists("ef_account_security_tables_present")) {
function ef_account_security_tables_present() {
	global $dbconnect;
	return ef_account_security_schema($dbconnect, defined("TABLEPREFIX") ? TABLEPREFIX : '', false);
}
}

function ef_account_site_id($sitekey) { return hash('sha256', $sitekey); }
function ef_account_credential($email, $password) {
    // Length-prefixed so ("a@b", "cpw") and ("a", "b@cpw") hash differently.
    return hash('sha256', strlen((string)$email).':'.$email.$password);
}

// A missing migration or unavailable database must not turn a password login
// into a fatal error, expose SQL, or enable any older cookie/recovery path.
function ef_account_db($sql, array $args, $rows = false) {
    global $dbconnect;
    $stmt = null;
    try {
        if (!($dbconnect instanceof mysqli)) return false;
        $stmt = $dbconnect->prepare($sql);
        if (!$stmt || ($args && !$stmt->bind_param(str_repeat('s', count($args)), ...$args)) || !$stmt->execute()) return false;
        if (!$rows) return $stmt->affected_rows;
        $result = $stmt->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : false;
    } catch (Throwable $e) { return false; }
    finally { if ($stmt) $stmt->close(); }
}

function ef_account_token_valid($token) {
    return is_string($token) && strlen($token) === 64 && ctype_xdigit($token) && strtolower($token) === $token;
}

function ef_account_cookie($sitekey, $suffix, $value, $expires) {
    $name = $sitekey.$suffix;
    if ($value === '') unset($_COOKIE[$name]);
    return !headers_sent() && setcookie($name, $value, array('expires' => $expires, 'path' => '/',
        'secure' => ef_security_https() || (bool)ini_get('session.cookie_secure'), 'httponly' => true, 'samesite' => 'Lax'));
}

function ef_account_clear_legacy($sitekey) {
    // The pre-3.5.91 remember-me pair (_useruid/_salt) is retired wherever
    // it is seen; the devices token replaced it.
    foreach (array('_useruid', '_salt') as $suffix) {
        if (isset($_COOKIE[$sitekey.$suffix])) ef_account_cookie($sitekey, $suffix, '', time() - 86400);
    }
}

function ef_account_clear_session($sitekey) {
    // Match complete stock keys, not a prefix that can match another archive.
    foreach (array('_useruid', '_salt', '_device', '_restored_device', '_ageconsent',
        '_agecontsent', '_warned', '_viewed', '_digit', '_ef4_token', '_efu_token') as $suffix) {
        unset($_SESSION[$sitekey.$suffix]);
    }
}

function ef_account_device_lookup($sitekey, $digest) {
    $rows = ef_account_db('SELECT uid, credential FROM '.ef_account_security_table(TABLEPREFIX, 'devices').
        ' WHERE site = ? AND token = ? AND expires > ?', array(ef_account_site_id($sitekey), $digest, time()), true);
    return $rows[0] ?? null;
}

function ef_account_device_forget($prefix, $sitekey) {
    $digests = array();
    $cookie = $_COOKIE[$sitekey.'_remember'] ?? null;
    $session = $_SESSION[$sitekey.'_device'] ?? null;
    if (ef_account_token_valid($cookie)) $digests[] = hash('sha256', $cookie);
    if (ef_account_token_valid($session)) $digests[] = $session;
    $ok = true;
    foreach (array_unique($digests) as $digest) {
        $ok = (ef_account_db('DELETE FROM '.ef_account_security_table($prefix, 'devices').' WHERE site = ? AND token = ?',
            array(ef_account_site_id($sitekey), $digest)) !== false) && $ok;
    }
    if ($cookie !== null || $session !== null) ef_account_cookie($sitekey, '_remember', '', time() - 86400);
    unset($_SESSION[$sitekey.'_device']);
    ef_account_clear_legacy($sitekey);
    return $ok;
}

function ef_account_device_issue($sitekey, array $account) {
    if (!ef_account_is_stock()) return false;
    if (!ef_ensure_account_security_tables()) return false;
    $table = ef_account_security_table(TABLEPREFIX, 'devices');
    $token = bin2hex(random_bytes(32));
    $digest = hash('sha256', $token);
    $site = ef_account_site_id($sitekey);
    $expires = time() + 30 * 86400;
    ef_account_db("DELETE FROM $table WHERE expires <= ? LIMIT 100", array(time()));
    if (ef_account_db("INSERT INTO $table (site, token, uid, credential, expires) VALUES (?, ?, ?, ?, ?)",
        array($site, $digest, $account['uid'], ef_account_credential($account['email'], $account['password']), $expires)) !== 1) return false;
    if (!ef_account_cookie($sitekey, '_remember', $token, $expires)) {
        ef_account_db("DELETE FROM $table WHERE site = ? AND token = ?", array($site, $digest));
        return false;
    }
    $_SESSION[$sitekey.'_device'] = $digest;
    return true;
}

// Delete across site keys when a stock author table is shared. Verification
// also checks the current credentials, including on stores without this schema.
function ef_account_revoke_credentials($uid, $email, $password) {
    if (!ef_account_is_stock()) return;
    foreach (array('devices', 'resets') as $name) {
        ef_account_db('DELETE FROM '.ef_account_security_table(TABLEPREFIX, $name).' WHERE uid = ? AND credential = ?',
            array($uid, ef_account_credential($email, $password)));
    }
}

function ef_account_reset_limit($identity, $maximum) {
    $table = ef_account_security_table(TABLEPREFIX, 'reset_limits');
    $bucket = intdiv(time(), 900);
    $key = hash('sha256', SITEKEY.'|'.$identity);
    // One atomic counter update across workers, including across PHP sessions.
    $affected = ef_account_db("INSERT INTO $table (rate_key, bucket, attempts) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE attempts = IF(attempts < ?, attempts + 1, attempts)", array($key, $bucket, $maximum));
    ef_account_db("DELETE FROM $table WHERE bucket < ? LIMIT 100", array($bucket - 2));
    return $affected === 1 || $affected === 2;
}

function ef_account_reset_account($email) {
    return ef_account_db('SELECT author.uid, author.penname, author.email, author.password FROM '._AUTHORTABLE.
        ' LEFT JOIN '.TABLEPREFIX.'fanfiction_authorprefs ap ON ap.uid = author.uid'.
        ' WHERE author.email = ? AND COALESCE(ap.level, 0) <> -1 LIMIT 2', array($email), true);
}

function ef_account_reset_digest($token) { return hash('sha256', $token); }

function ef_account_reset_issue(array $account) {
    if (!ef_account_is_stock()) return null;
    $table = ef_account_security_table(TABLEPREFIX, 'resets');
    $token = bin2hex(random_bytes(32));
    ef_account_db("DELETE FROM $table WHERE expires <= ? LIMIT 100", array(time()));
    $affected = ef_account_db("INSERT INTO $table (site, uid, token, credential, expires) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE token = VALUES(token), credential = VALUES(credential), expires = VALUES(expires)",
        array(ef_account_site_id(SITEKEY), $account['uid'], ef_account_reset_digest($token),
            ef_account_credential($account['email'], $account['password']), time() + 1800));
    return ($affected === 1 || $affected === 2) ? $token : null;
}

function ef_account_reset_remove($token) {
    ef_account_db('DELETE FROM '.ef_account_security_table(TABLEPREFIX, 'resets').' WHERE site = ? AND token = ?',
        array(ef_account_site_id(SITEKEY), ef_account_reset_digest($token)));
}

function ef_account_reset_apply($token, $plain) {
    // Fork adaptation: the fork's ef_ensure_password_column() replaces
    // upstream's ef_password_column_ok() check - the reset can also widen
    // the column lazily, and a host that denies the ALTER refuses the reset
    // instead of ever storing a truncated hash.
    if (!ef_account_is_stock() || !ef_account_token_valid($token) || !is_string($plain)
        || strlen($plain) < 8 || strlen($plain) > 72 || strpos($plain, "\0") !== false
        || !ef_ensure_password_column()) return false;
    $table = ef_account_security_table(TABLEPREFIX, 'resets');
    $prefs = TABLEPREFIX.'fanfiction_authorprefs';
    $site = ef_account_site_id(SITEKEY);
    $digest = ef_account_reset_digest($token);
    $rows = ef_account_db("SELECT author.uid, author.email, author.password, r.credential FROM "._AUTHORTABLE.
        " JOIN $table r ON r.uid = author.uid LEFT JOIN $prefs ap ON ap.uid = author.uid
        WHERE r.site = ? AND r.token = ? AND r.expires > ? AND COALESCE(ap.level, 0) <> -1", array($site, $digest, time()), true);
    $account = $rows[0] ?? null;
    if (!$account || !hash_equals($account['credential'], ef_account_credential($account['email'], $account['password']))) return false;
    $newHash = password_hash($plain, PASSWORD_DEFAULT);
    if (!is_string($newHash)) return false;
    // Stock authors can still be MyISAM. Change the password only if the token
    // AND the exact old credentials still match, in one conditional statement.
    // The credential change itself consumes the token, even if cleanup fails.
    $changed = ef_account_db('UPDATE '._AUTHORTABLE." JOIN $table r ON r.uid = author.uid
        LEFT JOIN $prefs ap ON ap.uid = author.uid SET author.password = ?
        WHERE r.site = ? AND r.token = ? AND r.expires > ? AND r.credential = ? AND COALESCE(ap.level, 0) <> -1
        AND author.uid = ? AND BINARY author.email = ? AND BINARY author.password = ?",
        array($newHash, $site, $digest, time(), $account['credential'], $account['uid'], $account['email'], $account['password']));
    if ($changed !== 1) return false;
    ef_account_revoke_credentials($account['uid'], $account['email'], $account['password']);
    return true;
}
