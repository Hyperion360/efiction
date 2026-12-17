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

if(!defined("_LOGINCHECK")) exit( );
	if(isset($_POST['submit']) && preg_match("!^[a-z0-9_ ]{3,30}$!i", $_POST['penname'])) {
		define("_BASEDIR", "");
		include_once("config.php");
		$settings = dbquery("SELECT tableprefix, maintenance, sitekey, debug FROM ".$settingsprefix."fanfiction_settings WHERE sitekey = '".$sitekey."'");
		list($tableprefix, $maintenance, $sitekey, $debug) = dbrow($settings);
		include_once("includes/queries.php");
		// Maintenance fork (3.5.7 port): the main login defines this; the
		// bridge copy must too for the password helpers below.
		if(!defined("TABLEPREFIX")) define("TABLEPREFIX", $tableprefix);
		// Maintenance fork: brute-force throttle on the existing log table,
		// ported from the main login (no schema change): ten or more failed
		// logins from this address in the last fifteen minutes lock the form
		// for fifteen minutes; the count keys on ef_ip_log_key like the
		// inserts below (INET_ATON is NULL for IPv6).
		list($recentfails) = dbrow(dbquery("SELECT COUNT(*) FROM ".TABLEPREFIX."fanfiction_log WHERE log_type = 'LF' AND log_ip = ".ef_ip_log_key($_SERVER['REMOTE_ADDR'])." AND log_timestamp > (NOW() - INTERVAL 15 MINUTE)"));
		if($recentfails >= 10) {
			require_once("header.php");
			if(file_exists("$skindir/default.tpl")) $tpl = new TemplatePower( "$skindir/default.tpl" );
			else $tpl = new TemplatePower("default_tpls/default.tpl");
			include_once("includes/pagesetup.php");
			$output = write_error("Too many failed sign-in attempts from this address. Try again in fifteen minutes.");
			$tpl->assign("output", $output);
			$tpl->printToScreen( );
			dbclose( );
			exit( );
		}
		$result = dbquery("SELECT *, "._UIDFIELD." as uid FROM "._AUTHORTABLE." LEFT JOIN ".$tableprefix."fanfiction_authorprefs AS ap ON ap.uid = "._UIDFIELD." WHERE "._PENNAMEFIELD." = '".$_POST['penname']."'");
		$passwd = dbassoc($result);
		if(!dbnumrows($result)) {
			// Maintenance fork: failed attempts are counted for the throttle.
			dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_log (`log_action`, `log_uid`, `log_ip`, `log_type`, `log_timestamp`) VALUES('failed login', '0', ".ef_ip_log_key($_SERVER['REMOTE_ADDR']).", 'LF', NOW())");
		}
		if($maintenance && $passwd['level'] < 0) {
			header("Location: maintenance.php");
			exit( );
		}
		// Maintenance fork (3.5.7 port): verify accepts bcrypt or legacy md5
		// and upgrades the row transparently; the cookie/session salt derives
		// from the post-upgrade stored hash. The remember-me cookies now set
		// only after verification (upstream set them before the check, and the
		// arithmetic salt was a TypeError on PHP 8).
		$storedpassword = $passwd['password'];
		if($passwd['level'] == -1) {
			require_once("header.php");
			//make a new TemplatePower object
			if(file_exists("$skindir/default.tpl")) $tpl = new TemplatePower( "$skindir/default.tpl" );
			else $tpl = new TemplatePower("default_tpls/default.tpl");
			include_once("includes/corefunctions.php");
			accessDenied( );
		}
		if(ef_verify_password($_POST['password'], $storedpassword)) {
			// Maintenance fork (3.5.91 port): the account security helpers
			// (device revoke below) load with the same early bootstrap as
			// the password helpers.
			require_once("includes/account_security.php");
			// Maintenance fork (3.5.7 port): the upgrade only touches
			// eFiction's own authors table, compare-and-swap so a row that
			// changed mid-request is never overwritten, and the salt derives
			// from whatever is actually stored after the attempt.
			if(ef_password_needs_upgrade($storedpassword) && ef_native_authortable() && ef_ensure_password_column()) {
				$newhash = ef_hash_password($_POST['password']);
				dbquery("UPDATE ".TABLEPREFIX."fanfiction_authors SET password = '".escapestring($newhash)."' WHERE uid = '".$passwd['uid']."' AND password = '".escapestring($storedpassword)."'");
				$rerow = dbassoc(dbquery("SELECT "._PASSWORDFIELD." as password FROM "._AUTHORTABLE." WHERE "._UIDFIELD." = '".$passwd['uid']."'"));
				if($rerow && !empty($rerow['password'])) {
					// Maintenance fork (3.5.91 port): mirrors user/login.php -
					// the upgrade consumes devices and reset links bound to
					// the old credentials.
					if($rerow['password'] !== $storedpassword) ef_account_revoke_credentials((int)$passwd['uid'], $passwd['email'], $storedpassword);
					$storedpassword = $rerow['password'];
				}
			}
			$salt = ef_session_salt($passwd['email'], $storedpassword);
			// Maintenance fork (3.5.91 port): mirrors user/login.php - the
			// remember-me pair is retired for the devices token.
			$forgotDevice = ef_account_device_forget(TABLEPREFIX, $sitekey);
			unset($_SESSION[$sitekey."_restored_device"]);
			if($forgotDevice && !empty($_POST['cookiecheck'])) ef_account_device_issue($sitekey, array('uid' => $passwd['uid'], 'email' => $passwd['email'], 'password' => $storedpassword));
			if(!isset($_SESSION)) session_start( );
			// Maintenance fork: rotate the session id on privilege change so a
			// planted session id cannot survive login (mirrors user/login.php).
			session_regenerate_id(true);
			$_SESSION[$sitekey."_useruid"] = $passwd['uid'];
			$_SESSION[$sitekey."_salt"] = $salt;
		}

		else {
			// Maintenance fork: failed attempts are counted for the throttle.
			dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_log (`log_action`, `log_uid`, `log_ip`, `log_type`, `log_timestamp`) VALUES('failed login', '0', ".ef_ip_log_key($_SERVER['REMOTE_ADDR']).", 'LF', NOW())");
			require_once("header.php");
			//make a new TemplatePower object
			if(file_exists("$skindir/default.tpl")) $tpl = new TemplatePower( "$skindir/default.tpl" );
			else $tpl = new TemplatePower("default_tpls/default.tpl");
			include_once("includes/pagesetup.php");
			$output .= "<div id=\"pagetitle\">"._MEMBERLOGIN."</div>";
			$output .= "<div style='text-align: center;'>"._WRONGPASSWORD."</div>";
			$tpl->assign("output", $output);
			$tpl->printToScreen( );
			dbclose( );
			exit( );
		}
	}
	else if(!isMEMBER) {
		$output .= "<div id=\"pagetitle\">"._MEMBERLOGIN."</div>";
		$output .= "<div style=\"width: 250px; margin: 0 auto; text-align: center;\"><form method=\"POST\" enctype=\"multipart/form-data\" action=\"user.php?action=login".(isset($_GET['sid']) && isNumber($_GET['sid']) ? "&amp;sid=".$_GET['sid'] : "")."\">
		<div class=\"label\" style=\"float: left;  width: 30%; text-align: right;\"><label for=\"penname\">"._PENNAME.":</label></div><INPUT type=\"text\" class=\"textbox\" name=\"penname\" id=\"penname\"><br />
		<div class=\"label\" style=\"float: left; width: 30%; text-align: right;\"><label for=\"pswd\">"._PASSWORD.":</label></div><INPUT type=\"password\" class=\"textbox\" id=\"pswd\" name=\"password\"><br />
		<INPUT type=\"checkbox\" class=\"checkbox\" name=\"cookiecheck\" id=\"cookiecheck\" value=\"1\"><label for=\"cookiecheck\">"._REMEMBERME."</label><br />
		<INPUT type=\"submit\" class=\"button\" name=\"submit\" value=\""._SUBMIT."\">
		</form></div>";
		$linkquery = dbquery("SELECT * from ".TABLEPREFIX."fanfiction_pagelinks WHERE link_name = 'login' OR link_name = 'lostpassword'");
		while($link = dbassoc($linkquery)) {
			if($link['link_access'] && !isMEMBER) continue;
			if($link['link_access'] == 2 && !isADMIN) continue;
			$pagelinks[$link['link_name']] = array("id" => $link['link_id'], "text" => $link['link_text'], "url" => _BASEDIR.$link['link_url'], "link" => "<a href=\"".$link['link_url']."\" title=\"".$link['link_text']."\"".($link['link_target'] ? " target=\"_blank\"" : "").($current == $link['link_name'] ? " id=\"current\"" : "").">".$link['link_text']."</a>");
		}
		$output .= "<div style='text-align: center;'>".$pagelinks['register']['link']." | ".$pagelinks['lostpassword']['link']."</div>";
	}
?>