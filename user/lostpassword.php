<?php
// ----------------------------------------------------------------------
// eFiction 3.2
// Copyright (c) 2007 by Tammy Keefer
// Valid HTML 4.01 Transitional
// Based on eFiction 1.1
// Copyright (C) 2003 by Rebecca Smallwood.
// http://efiction.sourceforge.net/
// ----------------------------------------------------------------------
// LICENSE
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License (GPL)
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// To read the license please visit http://www.gnu.org/copyleft/gpl.html
// ----------------------------------------------------------------------

if(!defined("_CHARSET")) exit( );
// Maintenance fork (3.5.91 port): emailed passwords become one-time reset
// links. The token is stored as a sha256 digest in
// fanfiction_account_resets, bound to a credential hash of email+password,
// so any password or email change consumes it, and it expires after 30
// minutes. The old flow mailed a new password and wrote it before the
// member acted, so anyone who knew an address could lock that member out.
if(isMEMBER) accessDenied( );
require_once(_BASEDIR."includes/account_security.php");
require_once(_BASEDIR."includes/security_urls.php");

$output = "<div id=\"pagetitle\">"._LOSTPASSWORD."</div>";
// A bridge (non-stock author table) never enters the new flow: its account
// lives in another service, so the member is pointed there instead.
if(!ef_account_is_stock()) {
	$output .= write_message("Use the password recovery form for the service that manages your account, or contact the archive administrator.");
	return;
}
$resetForm = "user.php?action=lostpassword";
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
// Fork decision (same stance as ef_ensure_password_column): the storage is
// created at the first write, never by an anonymous view of the form. On a
// host that denies CREATE the reset is refused with a clear message; the
// fork never falls back to mailing a new password. update.php offers the
// table step to the administrator.
if($isPost && !ef_ensure_account_security_tables()) {
	$output .= write_error("Password resets are temporarily unavailable: the archive's database user cannot create the reset tables. Please contact the archive administrator.");
	return;
}
$token = $isPost ? ($_POST['reset_token'] ?? null) : ($_GET['reset'] ?? null);
// No proxy headers are trusted; the address feeds the rate buckets only.
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$generic = "If the address is eligible, we will email a password reset link. Check your inbox or contact the archive administrator.";
$invalid = "This password reset link is invalid, expired, or already used. Request a new link.";

if($isPost && !ef_csrf_verify()) {
	$output .= write_error(_NOTAUTHORIZED);
	return;
}
if($token !== null) {
	if(!ef_account_token_valid($token)) { $output .= write_error($invalid); return; }
	if($isPost) {
		if(!ef_account_reset_limit('redeem:ip:'.$ip, 30) || !ef_account_reset_limit('redeem:token:'.$token, 8)) {
			$output .= write_error($invalid);
			return;
		}
		$plain = $_POST['password'] ?? null;
		if(!is_string($plain) || strlen($plain) < 8 || strlen($plain) > 72 || strpos($plain, "\0") !== false || $plain !== ($_POST['password2'] ?? null)) {
			$output .= write_error('Use matching passwords of 8 to 72 bytes.');
		} elseif(ef_account_reset_apply($token, $plain)) {
			$output .= write_message('Your password has been changed. <a href="user.php?action=login">Log in</a> with the new password.');
			return;
		} else {
			$output .= write_error($invalid);
			return;
		}
	}
	// GET only displays a form; link scanners cannot consume a reset.
	$output .= '<form method="post" action="'.$resetForm.'">'.ef_csrf_field().
		'<input type="hidden" name="reset_token" value="'.$token.'">'.
		'<label>New password <input type="password" name="password" autocomplete="new-password" required></label><br>'.
		'<label>Confirm new password <input type="password" name="password2" autocomplete="new-password" required></label><br>'.
		'<button type="submit">Set password</button></form>';
	return;
}

if($isPost) {
	$output .= write_message($generic);
	$email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
	if(!ef_account_reset_limit('request:ip:'.$ip, 12) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
	if(!ef_account_reset_limit('request:email:'.strtolower($email), 3)) return;
	// Only the configured archive URL is trusted, never the request Host.
	$base = ef_security_site_base($ef_security_site_url ?? $url ?? '');
	if($base === null || !ef_ensure_password_column()) return;
	$accounts = ef_account_reset_account($email);
	if(!$accounts || count($accounts) !== 1) return;
	$account = $accounts[0];
	if(!ef_account_reset_limit('request:uid:'.$account['uid'], 3)) return;
	$token = ef_account_reset_issue($account);
	if($token === null) return;
	include("includes/emailer.php");
	$link = $base.'/'.$resetForm.'&reset='.$token;
	$result = sendemail($account['penname'], $account['email'], $sitename, $siteemail, 'Password reset link',
		"Open this one-time link within 30 minutes to choose a new password:\n\n".$link.
		"\n\nIf you did not request a reset, you can ignore this email. Your password has not changed.");
	// A link whose mail did not leave the building must not stay redeemable.
	if(!$result) ef_account_reset_remove($token);
	// Maintenance fork: the LP audit rows keep the shape the fork's log
	// always had. The old COUNT-based per-address throttle is retired here;
	// the bucket table above limits requests and redemptions instead, so
	// the two limiters never fight.
	dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_log (`log_action`, `log_uid`, `log_ip`, `log_type`, `log_timestamp`) VALUES('password reset', '".(int)$account['uid']."', ".ef_ip_log_key($ip).", 'LP', NOW())");
	if($logging)
		dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_log (`log_action`, `log_uid`, `log_ip`, `log_type`) VALUES('".escapestring(sprintf(_LOG_LOST_PASSWORD, $account['penname'], $account['uid'], ($result ? _YES : _NO)))."', '".(int)$account['uid']."', ".ef_ip_log_key($ip).", 'LP')");
	return;
}
$output .= '<form method="post" action="'.$resetForm.'">'.ef_csrf_field().
	'<label>'._ENTEREMAIL.' <input type="email" name="email" autocomplete="email" required></label> '.
	'<button type="submit">'._SUBMIT.'</button></form>';

