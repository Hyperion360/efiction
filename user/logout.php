<?php
if(!defined("_LOGOUTCHECK")) exit( );
	define("_BASEDIR", "");
	include("config.php");
	// Maintenance fork (3.5.89 port): the hardened starter, matching
	// header.php (the remember-me pair itself is cleared by the sitekey
	// sweep below).
	require_once(__DIR__.'/../includes/security_cookies.php');
	ef_security_start_session();
	// Maintenance fork (3.5.91 port): the remember-me token is revoked
	// server-side - its digest is deleted from the devices table
	// (upstream's logout queries the prefix because the constants are
	// not loaded here). The sitekey sweep below still clears every
	// cookie this site set, so the client is clean either way.
	require_once(_BASEDIR."includes/account_security.php");
	$efLogoutSettings = ef_account_db('SELECT tableprefix FROM '.$settingsprefix.'fanfiction_settings WHERE sitekey = ?', array($sitekey), true);
	if(isset($efLogoutSettings[0])) ef_account_device_forget($efLogoutSettings[0]['tableprefix'], $sitekey);
	else ef_account_clear_legacy($sitekey);
	foreach ($_SESSION as $VarName => $Value)  { 
		if(substr($VarName, 0, strlen($sitekey)) == $sitekey) {
			if(strpos($VarName, "skin")) continue;
			$_SESSION[$VarName] = "";
			unset($_SESSION[$VarName]);
			unset($_COOKIE[$VarName]);
			setcookie($VarName, '', time() - 1000, '/', '', '' );
		}
	} 
	foreach ($_COOKIE as $VarName => $Value)  {
		if(substr($VarName, 0, strlen($sitekey)) == $sitekey) {
			unset($_COOKIE[$VarName]);
			setcookie($VarName, "", time() - 1000, '/', '', '' );
		}
	}
	// Maintenance fork: rotate the session id on logout so the
	// pre-authentication id cannot be replayed after the session variables
	// are cleared.
	session_regenerate_id(true);
require_once("header.php");
//make a new TemplatePower object
if(file_exists("$skindir/default.tpl")) $tpl = new TemplatePower( "$skindir/default.tpl" );
else $tpl = new TemplatePower("default_tpls/default.tpl");
if(file_exists("$skindir/listings.tpl")) $tpl->assignInclude( "listings", "./$skindir/listings.tpl" );
else $tpl->assignInclude( "listings", "./default_tpls/listings.tpl" );
include("includes/pagesetup.php");

$output .= write_message(_ACTIONSUCCESSFUL);
$tpl->assign("output", $output);
$tpl->printToScreen( );
exit( );
?>