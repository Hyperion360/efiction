<?php
// Session cookie policy, ported from official eFiction 3.5.89 (their
// includes/security_cookies.php; GPL v2, same lineage). The session cookie
// is httponly and Lax and gains Secure when the request itself is HTTPS;
// sessions run in strict mode so a client cannot choose its own session
// id. Pure function definitions, like upstream's original: header.php
// loads this before the language file defines _CHARSET. The fork's
// 3.5.89-era remember-pair helper (ef_security_remember) is retired by the
// 3.5.91 port: the remember-me contract moved to the device token in
// includes/account_security.php.
function ef_security_https() {
	// A TLS terminator must set HTTPS through trusted web-server
	// configuration. Client-controlled forwarding headers are deliberately
	// ignored.
	return in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), array('on', '1'), true);
}

function ef_security_start_session() {
	if(session_status() === PHP_SESSION_ACTIVE) return true;
	$params = session_get_cookie_params();
	$params['secure'] = $params['secure'] || ef_security_https();
	$params['httponly'] = true;
	$params['samesite'] = 'Lax';
	return session_start(array(
		'use_cookies' => 1, 'use_only_cookies' => 1, 'use_strict_mode' => 1, 'use_trans_sid' => 0,
		'cookie_lifetime' => $params['lifetime'], 'cookie_path' => $params['path'],
		'cookie_domain' => $params['domain'], 'cookie_secure' => $params['secure'],
		'cookie_httponly' => $params['httponly'], 'cookie_samesite' => $params['samesite'],
	));
}
