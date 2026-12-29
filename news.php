<?php
// ----------------------------------------------------------------------
// Copyright (c) 2007 by Tammy Keefer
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

$current = "news";

include ("header.php");

if(file_exists("$skindir/default.tpl")) $tpl = new TemplatePower( "$skindir/default.tpl" );
else $tpl = new TemplatePower("default_tpls/default.tpl");

include("includes/pagesetup.php");


if(isset($_REQUEST['nid'])) $nid = $_REQUEST['nid'];
if(!isset($nid) || !isNumber($nid)) $nid = false;
$cid = isset($_REQUEST['cid']) && isNumber($_REQUEST['cid']) ? $_REQUEST['cid'] : false;

if($nid) {

	$output .= "<div id=\"pagetitle\">"._NEWS."</div>";
	// Maintenance fork (3.5.92 port): upstream saved any posted cid with no
	// login, staff or token check, so a signed-out visitor could rewrite any
	// comment. Members post while comments are on; only the staff shown the
	// Edit link may change one, and both need the session token.
	if(isset($_POST['submit']) && !isset($_POST['delete_comment']))
	{
		if(!isMEMBER || !ef_csrf_verify() || !isset($_POST['comment']) || !is_string($_POST['comment'])) { http_response_code(403); accessDenied(); }
		$cid = isset($_POST['cid']) && is_string($_POST['cid']) && isNumber($_POST['cid']) ? (int)$_POST['cid'] : false;
		if($cid ? !(isADMIN && uLEVEL < 4) : !$newscomments) { http_response_code(403); accessDenied(); }
		$comment = escapestring(descript(format_story(replace_naughty(strip_tags($_POST['comment'], $allowed_tags)))));
		if(!$cid) {
			$insert = dbquery("INSERT INTO ".TABLEPREFIX."fanfiction_comments (nid, uid, comment, time) VALUES ('$nid', '".USERUID."', '$comment', now())");
			if($insert) dbquery("UPDATE ".TABLEPREFIX."fanfiction_news SET comments = comments + 1 WHERE nid = '$nid' LIMIT 1");
		}
		else {
			dbquery("UPDATE ".TABLEPREFIX."fanfiction_comments SET comment = '$comment' WHERE cid = '$cid' AND nid = '$nid' LIMIT 1");
		}
		unset($comment);
	}
	// Maintenance fork (3.5.89 port): comment deletion moved off the GET
	// link (a drive-by image tag could delete comments as the visiting
	// admin) onto a tokened POST form. The DELETE is bounded to the posted
	// pair, and the counter cannot drop below zero.
	if(($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['delete_comment'])) {
		if(!isADMIN || uLEVEL >= 4 || !ef_csrf_verify()) { http_response_code(403); accessDenied(); }
		$deleteCid = isset($_POST['cid']) && is_string($_POST['cid']) && isNumber($_POST['cid']) ? (int)$_POST['cid'] : 0;
		$deleteNid = isset($_POST['nid']) && is_string($_POST['nid']) && isNumber($_POST['nid']) ? (int)$_POST['nid'] : 0;
		if($deleteCid <= 0 || $deleteNid <= 0) { http_response_code(403); accessDenied(); }
		dbquery("DELETE FROM ".TABLEPREFIX."fanfiction_comments WHERE cid = '$deleteCid' AND nid = '$deleteNid' LIMIT 1");
		if($GLOBALS['dbconnect']->affected_rows === 1) dbquery("UPDATE ".TABLEPREFIX."fanfiction_news SET comments = comments - 1 WHERE nid = '$deleteNid' AND comments > 0 LIMIT 1");
		unset($_POST['submit']);
	}
	$newsquery = dbquery("SELECT n.*, UNIX_TIMESTAMP(n.time) as date FROM ".TABLEPREFIX."fanfiction_news as n WHERE n.nid = '$nid' LIMIT 1");
	$stories = dbassoc($newsquery);
	if(file_exists("./$skindir/newsbox.tpl"))
		$news = new TemplatePower( "./$skindir/newsbox.tpl" );
	else $news = new TemplatePower( "./default_tpls/newsbox.tpl" );
	$news->prepare( );	
	//create a new number_row block
	$news->newBlock("newsbox");

	//assign values
	$news->assign("newstitle"   , stripslashes($stories['title']) );
	$news->assign("newsstory"   , descript(format_story($stories['story'])) );
	$news->assign("newsauthor", stripslashes($stories['author']) );
	$news->assign("newsid", $stories['nid']);
	$news->assign("oddeven", "odd");
	$news->assign("skindir", $skindir);
	$news->assign("newsdate", date("$dateformat $timeformat", $stories['date']) );
	if($newscomments)
		$news->assign("newscomments", "<a href=\"news.php?action=newsstory&amp;nid=".$stories['nid']."\">".$stories['comments']." "._COMMENTS."</a>");
	if(isADMIN && uLEVEL < 4) 
		$news->assign("adminoptions", "<a href=\"admin.php?action=news&amp;form=".$stories['nid']."\">"._EDIT."</a> | <a href=\"admin.php?action=news&amp;delete=".$stories['nid']."\">"._DELETE."</a>");
	$output .= $news->getOutputContent( );

	$cquery = dbquery("SELECT COUNT(cid) FROM ".TABLEPREFIX."fanfiction_comments WHERE nid = '$nid'");
	list($ccount) = dbrow($cquery);
	if($ccount) {
		$query2 = dbquery("SELECT c.*, "._PENNAMEFIELD." as penname, UNIX_TIMESTAMP(c.time) as date FROM ".TABLEPREFIX."fanfiction_comments as c LEFT JOIN "._AUTHORTABLE." ON c.uid = "._UIDFIELD." WHERE c.nid = '$nid' ORDER BY time LIMIT $offset, $itemsperpage");
		$output .= "<div class=\"sectionheader\">"._COMMENTS."</div>";
		if(file_exists("$skindir/comments.tpl")) $c = new TemplatePower( "$skindir/comments.tpl" );
		else $c = new TemplatePower( "default_tpls/comments.tpl" );
		$c->prepare( );
		$count = 0;
		while($comments = dbassoc($query2)) {
			$c->newBlock("commentbox");
			$c->assign("comment", descript(format_story(strip_tags((string)$comments['comment'], $allowed_tags))));
			$c->assign("uname", $comments['penname']);
			$c->assign("date", date("$dateformat $timeformat", $comments['date']));
			if(isADMIN && uLEVEL < 4)
				$c->assign("adminoptions", "<div class='adminoptions'><span class='label'>"._ADMINOPTIONS.":</span> [<a href=\"news.php?action=newsstory&amp;edit=".(int)$comments['cid']."&amp;nid=$nid\">"._EDIT."</a>] [".ef_csrf_post_link("news.php?action=newsstory&nid=$nid", _DELETE, array('cid' => (int)$comments['cid'], 'nid' => $nid, 'delete_comment' => 1))."]</div>");
			$c->assign("oddeven", ($count % 2 ? "odd" : "even"));
			$count++;
		}
		$output .= $c->getOutputContent( );
		if($ccount > $itemsperpage) $output .= build_pagelinks("news.php?nid=$nid&amp;", $ccount, $offset);
	}
	if(isMEMBER) {
		$output .= "<form method=\"POST\" enctype=\"multipart/form-data\" action=\"news.php?action=newsstory&amp;nid=$nid\">";
		$comment = "";
		if(isADMIN && uLEVEL < 4 && isset($_GET['edit']) && is_string($_GET['edit']) && isNumber($_GET['edit'])) {
			$editing = dbassoc(dbquery("SELECT cid, comment FROM ".TABLEPREFIX."fanfiction_comments WHERE cid = '".(int)$_GET['edit']."' AND nid = '$nid' LIMIT 1"));
			if($editing) {
				$comment = htmlspecialchars((string)$editing['comment'], ENT_QUOTES | ENT_SUBSTITUTE, "ISO-8859-1");
				$output .= "<input type=\"hidden\" name=\"cid\" value=\"".(int)$editing['cid']."\">";
			}
		}
		$output .= ef_csrf_field();
		$output .= "<table align=\"center\"><tr><td><strong>"._PENNAME.":</strong></td><td>".USERPENNAME."<INPUT type=\"hidden\" name=\"uname\" value=\"".USERPENNAME."\"></td></tr>
		<tr><td><b>"._COMMENTS.":</b></td><td><TEXTAREA name=\"comment\" cols=\"35\" rows=\"6\">$comment</TEXTAREA></td></tr>
		<tr><td><INPUT type=\"hidden\" name=\"nid\" value=\"$nid\"><INPUT name=\"submit\" id=\"submit\" type=\"submit\" value=\""._SUBMIT."\"></td></tr></table></form>";
	}
	$tpl->assign("output", $output);
}
else {
	$output .= "<div id=\"pagetitle\">"._NEWS."</div>";
	if(file_exists("./$skindir/newsbox.tpl"))
		$news = new TemplatePower( "./$skindir/newsbox.tpl" );
	else $news = new TemplatePower( "./default_tpls/newsbox.tpl" );
	$news->prepare( );
	$cquery = dbquery("SELECT count(nid) FROM ".TABLEPREFIX."fanfiction_news");
	list($count) = dbrow($cquery);
	$newsquery = dbquery("SELECT n.*, UNIX_TIMESTAMP(n.time) as date FROM ".TABLEPREFIX."fanfiction_news as n ORDER BY n.time DESC LIMIT $offset, $itemsperpage");
	$counter = 0;
	while($stories = dbassoc($newsquery)) {

		//create a new number_row block
		$news->newBlock("newsbox");
		
		//assign values
		$news->assign("newstitle"   , $stories['title']);
		$news->assign("newsstory"   , descript(nl2br($stories['story'])) );
		$news->assign("newsauthor", $stories['author']);
		$news->assign("newsdate", date("$dateformat $timeformat", $stories['date']) );
		$news->assign("newsid", $stories['nid']);
		$news->assign("skindir", $skindir);
		if($newscomments)
			$news->assign("newscomments", "<a href=\"news.php?action=newsstory&amp;nid=".$stories['nid']."\">".$stories['comments']." "._COMMENTS."</a>");
		if(isADMIN && uLEVEL < 4)
			$news->assign("adminoptions", "<a href=\"admin.php?action=news&amp;form=".$stories['nid']."\">"._EDIT."</a> | <a href=\"admin.php?action=news&amp;delete=".$stories['nid']."\">"._DELETE."</a>");
		$news->assign("oddeven", ($counter % 2 ? "even" : "odd"));
		$counter++;
	}
	$output .= $news->getOutputContent( );
	if ($count > $itemsperpage) $output .= build_pagelinks("news.php?", $count, $offset);
	$tpl->assign("output", $output);
}

$tpl->printToScreen();
dbclose( );
?>