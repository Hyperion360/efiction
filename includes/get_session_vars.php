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
// Get session variables from session or remember-me device data.
// Maintenance fork (3.5.91 port): the remember-me cookie pair (_useruid and
// _salt, both derived from database values) is retired. A login with the
// remember-me checkbox now issues a random token in a single cookie; its
// sha256 digest lives in fanfiction_account_devices with a 30-day
// server-side expiry, bound to a credential hash of email+password so any
// password or email change consumes the device. The pair's cookies are
// expired wherever they are still seen. Database-derived values can no
// longer forge a login cookie; the session salt check stays as the
// in-session validity proof.
require_once(_BASEDIR."includes/account_security.php");
ef_account_clear_legacy($sitekey);
$efSessionUid = (int)($_SESSION[$sitekey.'_useruid'] ?? 0);
$efSessionSalt = $_SESSION[$sitekey.'_salt'] ?? null;
$efRememberCookie = $_COOKIE[$sitekey.'_remember'] ?? null;
$efRestoredDevice = $_SESSION[$sitekey.'_restored_device'] ?? null;
$efDevice = null;
$efDeviceDigest = null;
if(ef_account_is_stock() && !defined('USERUID')) {
	if($efSessionUid && ef_account_token_valid($efRestoredDevice)) $efDeviceDigest = $efRestoredDevice;
	elseif(!$efSessionUid && ef_account_token_valid($efRememberCookie)) $efDeviceDigest = hash('sha256', $efRememberCookie);
	if($efDeviceDigest !== null) $efDevice = ef_account_device_lookup($sitekey, $efDeviceDigest);
}
$efAccountUid = $efSessionUid ?: (int)($efDevice['uid'] ?? 0);
if($efAccountUid && !defined('USERUID')) {
	$userdata = dbassoc(dbquery("SELECT ap.*, "._UIDFIELD." as uid, "._PENNAMEFIELD." as penname, "._EMAILFIELD." as email, "._PASSWORDFIELD." as password FROM "._AUTHORTABLE." LEFT JOIN ".TABLEPREFIX."fanfiction_authorprefs as ap ON ap.uid = "._UIDFIELD." WHERE "._UIDFIELD." = '".(int)$efAccountUid."'"));
	$efValidDevice = $userdata && $efDevice && (int)$efDevice['uid'] === $efAccountUid
		&& hash_equals($efDevice['credential'], ef_account_credential($userdata['email'], $userdata['password']));
	$efValidSession = $userdata && is_string($efSessionSalt) && hash_equals(ef_session_salt($userdata['email'], $userdata['password']), $efSessionSalt)
		&& ($efRestoredDevice === null || $efValidDevice);
	if($userdata && (int)($userdata['level'] ?? 0) !== -1 && ($efSessionUid ? $efValidSession : ($efValidDevice && session_regenerate_id(true)))) {
		if(!$efSessionUid) {
			// Device promotion: the session carries the proof from here on,
			// and the same device can no longer restore a second session.
			$_SESSION[$sitekey.'_useruid'] = $efAccountUid;
			$_SESSION[$sitekey.'_salt'] = ef_session_salt($userdata['email'], $userdata['password']);
			$_SESSION[$sitekey.'_device'] = $_SESSION[$sitekey.'_restored_device'] = $efDeviceDigest;
		}
		define("USERUID", $userdata['uid']);
		define("USERPENNAME", $userdata['penname']);
		// the following line fixes missing authorpref rows
		if(empty($userdata['userskin'])) dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_authorprefs(uid, userskin, storyindex, sortby, tinyMCE) VALUES('".$userdata['uid']."', '$defaultskin', '$displayindex', '$defaultsort', '$tinyMCE')");
		if(!isset($_SESSION[$sitekey."_skin"]) && !empty($userdata['userskin'])) $siteskin = $userdata['userskin'];
		else if(isset($_SESSION[$sitekey."_skin"])) $siteskin = $_SESSION[$sitekey."_skin"];
		else $siteskin = $defaultskin;
		define("uLEVEL", (int)($userdata['level'] ?? 0));
		define("isADMIN", uLEVEL > 0 ? true : false);
		define("isMEMBER", true);
		if(empty($_SESSION[$sitekey."_agecontsent"])) $ageconsent = $userdata['ageconsent'] ?? false;
		else $ageconsent = $_SESSION[$sitekey."_agecontsent"];
	}
}
if(!defined('USERUID')) {
	unset($_SESSION[$sitekey.'_useruid'], $_SESSION[$sitekey.'_salt'], $_SESSION[$sitekey.'_device'], $_SESSION[$sitekey.'_restored_device']);
	if($efRememberCookie !== null) ef_account_cookie($sitekey, '_remember', '', time() - 86400);
}
unset($efSessionUid, $efSessionSalt, $efRememberCookie, $efRestoredDevice, $efDevice, $efDeviceDigest, $efAccountUid, $efValidDevice, $efValidSession);
if(!defined("USERUID")) define("USERUID", 0);
if(!defined("USERPENNAME")) define("USERPENNAME", false);
if(!defined("uLEVEL")) define("uLEVEL", 0);
if(!defined("isMEMBER")) define("isMEMBER", false);
if(!defined("isADMIN")) define("isADMIN", false);
if(empty($siteskin)) $siteskin = $defaultskin;

?>
