<?php
// Session and remember-me cookie policy, ported from official eFiction
// 3.5.89 (their includes/security_cookies.php; GPL v2, same lineage).
// The session cookie is httponly and Lax and gains Secure when the request
// itself is HTTPS; sessions run in strict mode so a client cannot choose
// its own session id. The remember-me pair carries the same flags. Pure
// function definitions, like upstream's original: header.php loads this
// before the language file defines _CHARSET.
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

function ef_security_remember($sitekey, $uid = '', $salt = '') {
	// An empty uid clears the pair: a login without the remember-me
	// checkbox retires any cookies an earlier visit left behind.
	$remember = $uid !== '';
	$params = array('expires' => $remember ? time() + 30 * 86400 : time() - 86400,
		'path' => '/', 'domain' => '', 'secure' => ef_security_https() || (bool)ini_get('session.cookie_secure'),
		'httponly' => true, 'samesite' => 'Lax');
	foreach(array('_useruid' => (string)$uid, '_salt' => $salt) as $suffix => $value) {
		$name = $sitekey.$suffix;
		if($remember) $_COOKIE[$name] = $value;
		else unset($_COOKIE[$name]);
		setcookie($name, $value, $params);
	}
}
