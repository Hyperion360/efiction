<?php
/**
 * Runtime compatibility probes for the eFiction maintenance fork.
 * Run: php -d zend.assertions=1 -d assert.exception=1 tests/compat/runtime.php
 * Exits non-zero on the first failure list it prints.
 */
define('_CHARSET', 'UTF-8');
$root = dirname(__DIR__, 2);
require $root . '/includes/corefunctions.php';
// 3.5.91 port: the pure account-security helpers (token shape, credential
// hash). The file also defines DB-backed helpers; nothing here calls those.
require $root . '/includes/account_security.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    if ($cond) {
        echo "ok: $label\n";
    } else {
        $fails++;
        echo "FAIL: $label\n";
    }
}

check('php 8.3 floor', PHP_VERSION_ID >= 80300);
check('corefunctions api present', function_exists('search') && function_exists('replace_naughty') && function_exists('find_naughty') && function_exists('validEmail'));

// Page bootstrap: the word-masking path must run and keep its exact legacy output.
global $words;
$words = array('bad');
check('word masking', replace_naughty('bad') === 'b**');

// Multibyte record: replace_naughty is byte oriented. The kept prefix is the
// first BYTE (not the first character) and the pad length is the BYTE length
// (not the character count): baüd (4 chars, 5 bytes) becomes b**** (5 bytes).
// Words whose first byte is multibyte never match at all in the byte-mode
// regexes. This records the legacy byte output so the PHP 8 offset fix
// cannot silently change it.
$words = array("ba\xC3\xBCd"); // baüd in UTF-8
$masked = replace_naughty("ba\xC3\xBCd");
$expected = "b****"; // first byte plus stars up to the byte length (5)
check('multibyte legacy byte behavior unchanged', $masked === $expected);

// descript(): the on*-attribute strip must remove every event handler
// (including onerror/onfocus/onclick in any case) while PRESERVING tags
// whose attribute values merely start with an on-word. The unanchored
// pattern collapsed <a title="only once"> entirely (review finding).
// 3.5.78 port: the vectors their attribute rebuilder closes that plain
// scheme filters miss - control characters inside the scheme, data: URLs
// carrying markup - plus the safe cases that must keep working.
check('descript blocks control-character-obfuscated script urls',
    strpos(descript('<a href="jav&#9;ascript:alert(1)">x</a>'), 'ascript:') === false
        && strpos(descript("<a href=\"jav\tascript:alert(1)\">x</a>"), 'ascript:') === false);
check('descript blocks data: urls carrying markup, keeps safe image data',
    strpos(descript('<a href="data:text/html,<script>alert(1)</script>">x</a>'), 'data:text/html') === false
        && strpos(descript('<img src="data:image/png;base64,iVBOR">'), 'data:image/png') !== false);
check('descript blocks entity-encoded schemes and srcdoc',
    strpos(descript('<a href="&#106;avascript:alert(1)">x</a>'), 'avascript:') === false
        && strpos(descript('<iframe srcdoc="<script>alert(1)</script>">'), 'srcdoc') === false);
check('descript keeps ordinary links and text untouched',
    strpos(descript('<a href="https://example.com/page">ok</a> and plain words'), 'https://example.com/page') !== false);

check('descript strips onerror handler', strpos(descript('<img src=x onerror=alert(1)>'), 'onerror') === false);
check('descript strips spaced onclick', strpos(descript('<a ONCLICK ="x()">y</a>'), 'ONCLICK') === false);
check('descript strips xmlns', strpos(descript('<span xmlns="http://x">z</span>'), 'xmlns') === false);
check('descript preserves on-word attribute values', descript('<a title="only once">text</a>') === '<a title="only once">text</a>');
check('descript preserves on-word hrefs', strpos(descript('<a href="once.php">link</a>'), 'once.php') !== false);
check('descript leaves prose untouched', descript('Consider the onclick handler') === 'Consider the onclick handler');

// ef_password_* helpers: hash format, verify, upgrade detection, session salt.
$pw_hash = ef_hash_password('swordfish');
check('ef_hash_password produces bcrypt', is_string($pw_hash) && strncmp($pw_hash, '$2y$', 4) === 0 && strlen($pw_hash) === 60);
check('ef_verify_password accepts md5 legacy and bcrypt',
    ef_verify_password('swordfish', md5('swordfish'))
    && ef_verify_password('swordfish', ef_hash_password('swordfish'))
    && !ef_verify_password('wrong', md5('swordfish'))
    && !ef_verify_password('wrong', ef_hash_password('swordfish')));
check('ef_password_needs_upgrade detects only md5',
    ef_password_needs_upgrade(md5('x')) === true
        && ef_password_needs_upgrade(ef_hash_password('x')) === false
        && ef_password_needs_upgrade('0') === false);
// Adversarial-review finding: crafted password[] POST fields must never
// reach md5()/password_hash()/password_verify(), which TypeError on arrays
// (a remotely triggerable HTTP 500 on the login form).
check('password helpers tolerate array-typed input without fatals',
    ef_verify_password(array('x'), md5('x')) === false
        && is_string(ef_hash_password(array('x')))
        && ef_verify_password(array('x'), ef_hash_password('swordfish')) === false);
$pw_stored = ef_hash_password('swordfish');
check('ef_session_salt derives from stored hash',
    ef_session_salt('a@b.c', $pw_stored) === md5('a@b.c' . $pw_stored)
    && ef_session_salt('a@b.c', md5('swordfish')) === md5('a@b.c' . md5('swordfish')));

// 3.5.91 port: the account-security pure helpers. Only 64 lowercase hex is
// a device or reset token, and the credential hash is length-prefixed so
// split points of "emailpassword" can never collide.
check('ef_account_token_valid accepts only 64 lowercase hex',
    ef_account_token_valid(str_repeat('ab', 32))
    && !ef_account_token_valid(str_repeat('AB', 32))
    && !ef_account_token_valid(str_repeat('ab', 31) . 'g')
    && !ef_account_token_valid(str_repeat('ab', 16))
    && !ef_account_token_valid("'; DROP TABLE x")
    && !ef_account_token_valid(null)
    && !ef_account_token_valid(123));
check('ef_account_credential is length-prefixed and stable',
    ef_account_credential('a@b.c', 'pw') === ef_account_credential('a@b.c', 'pw')
    && ef_account_credential('a@b.c', 'pw') !== ef_account_credential('a', 'b@cpw')
    && ef_account_credential('a@b.c', 'pw') === hash('sha256', '5:a@b.cpw'));
check('ef_account_site_id binds storage to the site key',
    ef_account_site_id('k1') === hash('sha256', 'k1') && ef_account_site_id('k1') !== ef_account_site_id('k2'));

// Forward compatibility: if a future official release (or a future PHP
// PASSWORD_DEFAULT) stores argon2id hashes, ef_verify_password already
// adjudicates them via password_verify and never flags them for md5 upgrade.
if (defined('PASSWORD_ARGON2ID')) {
    $argon = password_hash('swordfish', PASSWORD_ARGON2ID);
    check('ef_verify_password accepts argon2id without upgrade flag',
        ef_verify_password('swordfish', $argon) && !ef_verify_password('wrong', $argon)
        && ef_password_needs_upgrade($argon) === false);
} else {
    check('argon2id unavailable on this runtime (skipped, pinned by CI)', true);
}

// Login salt: the four salt sites must use string concatenation. Arithmetic
// addition on strings is a TypeError on PHP 8, which broke login and the
// remember-me cookie.
$email = 'user@example.com';
$hash = str_repeat('a', 32);
$typeError = false;
try {
    md5($email + $hash);
} catch (TypeError $e) {
    $typeError = true;
}
check('arithmetic salt is a TypeError on php 8 (documents the old bug)', $typeError);
check('concatenated salt is the md5 of the joined strings', md5($email . $hash) === md5('user@example.com' . str_repeat('a', 32)));
foreach (array('user/login.php', 'includes/get_session_vars.php') as $f) {
    $src = file_get_contents($root . '/' . $f);
    check("$f uses no arithmetic md5 salt", preg_match('/md5\([^)]*\+[^)]*\)/', $src) !== 1);
}

// Adversarial-review findings, pinned at source level (the harness drives
// the main copies end to end; the default-bridge copies must carry the same
// gates): the bridge's uid cookie passes isNumber before SQL, and the
// bridge's lost-password escapes the email and never seeds mt_srand.
$bridgeSession = file_get_contents($root . '/bridges/default/get_session_vars.php');
check('bridge session bootstrap carries the device contract',
    strpos($bridgeSession, 'ef_account_device_lookup($sitekey, $efDeviceDigest)') !== false
        && strpos($bridgeSession, 'ef_account_clear_legacy($sitekey)') !== false
        && strpos($bridgeSession, '_COOKIE[$sitekey."_useruid"]') === false);
$bridgeLost = file_get_contents($root . '/bridges/default/lostpassword.php');
check('bridge lost-password carries the reset-link flow',
    strpos($bridgeLost, 'ef_account_reset_issue($account)') !== false
        && strpos($bridgeLost, 'ef_account_is_stock()') !== false
        && strpos($bridgeLost, "md5(\$pass)") === false
        && strpos($bridgeLost, "SET password='\$encryppass'") === false);
// The account tables are created at the first write. An anonymous view of
// the lost-password form runs no DDL: the gate on the lazy creation waits
// for a POST, in the main copy and in the default-bridge copy alike.
$lostSrc = file_get_contents($root . '/user/lostpassword.php');
check('lost-password creates its tables on a POST, never on an anonymous view',
    strpos($lostSrc, 'if($isPost && !ef_ensure_account_security_tables())') !== false
        && strpos($bridgeLost, 'if($isPost && !ef_ensure_account_security_tables())') !== false
        && strpos($lostSrc, "if(!ef_ensure_account_security_tables())") === false);
$bridgeLogin = file_get_contents($root . '/bridges/default/login.php');
check('bridge login remembers through the device token only',
    strpos($bridgeLogin, 'ef_account_device_forget(TABLEPREFIX, $sitekey)') !== false
        && strpos($bridgeLogin, 'setcookie($sitekey."_useruid"') === false);
// Item 64 (official 3.5.82/3.5.83/3.5.84 ports): search wildcards are
// literal (explicit ESCAPE '!' clauses), full-text search reads only
// validated chapter text through EXISTS, unknown modes are refused, and
// the category dropdown endpoint escapes the reflected element name.
$searchSrc = file_get_contents($root . '/search.php');
check('search escapes LIKE wildcards with an explicit escape char',
    substr_count($searchSrc, "ESCAPE '!'") >= 6
        && strpos($searchSrc, 'array("!" => "!!", "%" => "!%", "_" => "!_")') !== false);
check('fulltext search is EXISTS over validated chapter text',
    strpos($searchSrc, 'chapter.validated > 0 AND chapter.storytext LIKE') !== false
        && strpos($searchSrc, 'in_array($searchtype, array("title", "summary", "penname", "advanced", "fulltext"), true)') !== false);
$catSrc = file_get_contents($root . '/includes/categorylist.php');
$charSrc = file_get_contents($root . '/includes/characterlist.php');
check('characterlist mirrors the endpoint treatment and escapes the element parameter',
    strpos($charSrc, "preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*\$/D', \$_GET['element'])") !== false
        && strpos($charSrc, 'addslashes($_GET') !== false
        && strpos($charSrc, "escapestring(\$sitekey)") !== false
        && strpos($charSrc, "preg_match('/^[A-Za-z0-9_-]+\$/D', \$settings['language'])") !== false
        && strpos($charSrc, "\$action = '';") !== false
        && strpos($charSrc, "header('X-Content-Type-Options: nosniff')") !== false
        && strpos($charSrc, 'Content-Type: text/javascript') !== false
        && strpos($charSrc, 'urlencode(str_replace($find') !== false);

check('categorylist validates the element parameter and JSON-encodes it (3.5.88 port)',
    strpos($catSrc, "preg_match('/^(?:[A-Za-z_][A-Za-z0-9_.-]*|[0-9]+)\$/D', \$_GET['element'])") !== false
        && strpos($catSrc, 'ef_category_json($element)') !== false);
check('categorylist sends nosniff, escapes the sitekey, and tolerates old schemas',
    strpos($catSrc, "header('X-Content-Type-Options: nosniff')") !== false
        && strpos($catSrc, "escapestring(\$sitekey)") !== false
        && strpos($catSrc, "SHOW COLUMNS FROM ") !== false
        && strpos($catSrc, "in_array('leveldown', \$ef_has)") !== false
        && strpos($catSrc, "\$action = '';") !== false
        && strpos($catSrc, 'urlencode(ef_category_name(stripslashes(') !== false
        && strpos($catSrc, 'urlencode(ef_category_utf8(') === false);

// Item 66 (official 3.5.85-3.5.88 port): category fields follow a
// storage/rendering policy of their own. The engine intersects allowed_tags
// with a static safe-element list, so a permissive site setting must not
// resurrect executable markup.
require_once $root . '/includes/category_helpers.php';
global $allowed_tags;
$allowed_tags = '<b><i><img><script><a>';
check('category name is plain text: tags stripped after entity-decode',
    ef_category_name('&lt;script&gt;alpha &lt;b&gt;beta') === 'alpha beta');
check('category label renders a stored dirty name escaped and tag-free',
    ef_category_label('<img src=x onerror=alert(1)> A &amp; B \\\\') === 'A &amp; B \\');
check('category image accepts a plain filename',
    ef_category_image('cat-icon.png') === 'cat-icon.png');
check('category image rejects traversal, absolute paths, control chars and quotes',
    ef_category_image('../../config.php') === ''
        && ef_category_image('/etc/passwd') === ''
        && ef_category_image("a\tx.png") === ''
        && ef_category_image('a"b.png') === ''
        && ef_category_image('a?b.png') === '');
check('category JSON embedding emits no raw angle brackets',
    strpos(ef_category_json('</script><script>'), '</') === false
        && strpos(ef_category_json('</script><script>'), '<script') === false);
check('category description drops script tags even when allowed_tags permits them, content renders inert',
    strpos(ef_category_description('<script>alert(1)</script>text'), '<script') === false
        && strpos(ef_category_description('<script>alert(1)</script>text'), 'alert(1)') !== false);
check('category description drops event handlers and javascript: links',
    strpos(ef_category_description('<img src="https://x/i.png" onerror="alert(1)">'), 'onerror') === false
        && strpos(ef_category_description('<a href="javascript:alert(1)">c</a>'), 'javascript:') === false);
check('category description keeps mailto and safe style, drops expression style',
    ($GLOBALS['allowed_tags'] = '<b><i><img><a><span>') !== false
        && strpos(ef_category_description('<a href="mailto:x@y.z">m</a>'), 'mailto:x@y.z') !== false
        && strpos(ef_category_description('<span style="color:red">s</span>'), 'color:red') !== false
        && strpos(ef_category_description('<span style="width:expression(alert(1))">s</span>'), 'expression') === false
        && ($GLOBALS['allowed_tags'] = '<b><i><img><script><a>') !== false);
check('category description re-escapes entity-decoded text',
    ef_category_description('&lt;b&gt;') === '&lt;b&gt;');
check('category description keeps safe configured markup and balances tags',
    strpos(ef_category_description('<b>bold</b><i>italic'), '<b>bold</b><i>italic</i>') !== false
        && strpos(ef_category_description('<img src="https://x/i.png" alt="p">'), '<img src="https://x/i.png" alt="p">') !== false);
check('category description balances deep nesting exactly (stack counter, not the quadratic scan)',
    ef_category_description(str_repeat('<b>', 50) . 'deep' . str_repeat('</b>', 50))
        === str_repeat('<b>', 50) . 'deep' . str_repeat('</b>', 50)
        && ef_category_description('<b><i>x</b>y</i>') === '<b><i>x</i></b>y');
$admCatSrc = file_get_contents($root . '/admin/categories.php');
check('admin categories stores name/description/image through the policy, image never raw',
    strpos($admCatSrc, 'escapestring(ef_category_name(') !== false
        && strpos($admCatSrc, 'escapestring(ef_category_description(') !== false
        && strpos($admCatSrc, 'escapestring(ef_category_image(') !== false
        && strpos($admCatSrc, "\$_POST['image'].\"'") === false
        && strpos($admCatSrc, 'ef_category_label($cat1') !== false
        && strpos($admCatSrc, 'ef_category_h(stripslashes($cat1[\'description\']))') !== false);
check('admin category statements carry no raw request interpolation',
    strpos($admCatSrc, "\$_POST['parentcatid'].\"'") === false
        && strpos($admCatSrc, "\$_POST['catid'].\"'") === false
        && strpos($admCatSrc, "\$_POST['orderafter'].\"'") === false
        && strpos($admCatSrc, "'\$_POST[parentcatid]'") === false
        && strpos($admCatSrc, "'\$_GET[cat]'") === false
        && strpos($admCatSrc, "\$_GET['cat'].\"'") === false
        && strpos($admCatSrc, "relevelcategory(\$_GET['cat']") === false);
check('admin category edit refuses id mismatches and ghost parents, scopes shifts',
    strpos($admCatSrc, "\$movevalid = (\$catid > 0 && \$cat_id > 0 && \$catid === \$cat_id);") !== false
        && strpos($admCatSrc, "if(!\$parentresult || !isset(\$parentresult['leveldown'])) \$parentcatid = -1;") !== false
        && strpos($admCatSrc, "displayorder < \$displayorder AND parentcatid = '\$oldparent'") !== false
        && strpos($admCatSrc, "displayorder < \$oldorder AND parentcatid = '\$oldparent'") !== false
        && strpos($admCatSrc, "FIND_IN_SET('\$catid', catid)") !== false
        && strpos($admCatSrc, "FIND_IN_SET(catid, '\$catid')") === false);
$brwSrc = file_get_contents($root . '/includes/browsecategories.php');
check('browsecategories twin endpoint mirrors the 3.5.88 categorylist treatment',
    strpos($brwSrc, "header('X-Content-Type-Options: nosniff')") !== false
        && strpos($brwSrc, 'Content-Type: text/javascript') !== false
        && strpos($brwSrc, "preg_match('/^(?:[A-Za-z_][A-Za-z0-9_.-]*|[0-9]+)\$/D', \$_GET['element'])") !== false
        && strpos($brwSrc, 'ef_category_json($element)') !== false
        && strpos($brwSrc, "escapestring(\$sitekey)") !== false
        && strpos($brwSrc, "echo \"var el = '\".\$_GET['element']") === false
        && strpos($brwSrc, 'urlencode(ef_category_name(stripslashes(') !== false
        && strpos($brwSrc, 'urlencode(ef_category_utf8(') === false
        && strpos($brwSrc, 'htmlentities(str_replace($find') === false
        && strpos($brwSrc, "addslashes(ef_category_name(stripslashes((string)\$char['charname'])))") !== false
        && strpos($brwSrc, "SHOW COLUMNS FROM ") !== false
        && strpos($brwSrc, "\$action = '';") !== false
        && strpos($brwSrc, "preg_match('/^[A-Za-z0-9_-]+\$/D', \$settings['language'])") !== false);
$pgsSrc = file_get_contents($root . '/includes/pagesetup.php');
check('pagesetup global category, character and class lists render through the policy',
    strpos($pgsSrc, "ef_category_label(\$cat['category'])") !== false
        && strpos($pgsSrc, 'stripslashes($cat[\'category\'])') === false
        && strpos($pgsSrc, "ef_category_h(ef_category_name(stripslashes(\$char['charname'])))") !== false
        && strpos($pgsSrc, "ef_category_h(ef_category_name(stripslashes(\$class['class_name'])))") !== false
        && strpos($pgsSrc, 'category_helpers.php') !== false);
check('category admin delete path uses array_diff',
    strpos($admCatSrc, 'array_diff($cats, array($catid))') !== false
        && strpos($admCatSrc, 'array_dif(') === false);
check('category utf8 fast path is byte-identical under UTF-8',
    ef_category_utf8("caf\xC3\xA9") === "caf\xC3\xA9");
check('category utf8 converts legacy charset labels',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -r ' . escapeshellarg('define("_CHARSET", "ISO-8859-1"); require $argv[1]."/includes/category_helpers.php"; echo ef_category_utf8("caf\xE9");') . ' ' . escapeshellarg($root))
        === "caf\xC3\xA9");
$blkCatSrc = file_get_contents($root . '/blocks/categories/categories.php');
$brwCatSrc = file_get_contents($root . '/browse/categories.php');
check('categories block and browse render through the policy',
    strpos($blkCatSrc, 'ef_category_label($categories[\'category\'])') !== false
        && strpos($blkCatSrc, 'ef_category_description(stripslashes($categories[\'description\']))') !== false
        && strpos($brwCatSrc, 'ef_category_label($cats[\'category\'])') !== false
        && strpos($brwCatSrc, 'ef_category_h("$skindir/images/".$cats[\'image\'])') !== false
        && strpos($brwCatSrc, 'ef_category_description(stripslashes($cats[\'description\']))') !== false);
$revresSrc = file_get_contents($root . '/user/revres.php');
check('review responses require the session token (3.5.83 port)',
    strpos($revresSrc, 'ef_csrf_verify()') !== false
        && strpos($revresSrc, 'ef_csrf_field( )') !== false);

// Item 70 (official 3.5.89 port): contact/report mail follows a
// whitelist-and-escape policy, session and remember-me cookies carry the
// hardened flag set, and news comment deletion requires the POST token.
require_once $root . '/includes/security_urls.php';
require_once $root . '/includes/security_cookies.php';
check('report path whitelist accepts stock endpoints only',
    ef_security_report_path('viewstory.php?sid=12') === 'viewstory.php?sid=12'
        && ef_security_report_path('reviews.php?reviewid=3') === 'reviews.php?reviewid=3'
        && ef_security_report_path('series.php?seriesid=8') === 'series.php?seriesid=8'
        && ef_security_report_path('modules/challenges/challenges.php?chalid=5') === 'modules/challenges/challenges.php?chalid=5'
        && ef_security_report_path('viewstory.php?sid=1&x=2') === null
        && ef_security_report_path("viewstory.php?sid=' OR 1=1--") === null
        && ef_security_report_path('https://evil.example/') === null
        && ef_security_report_path('admin.php?action=members') === null
        && ef_security_report_path(str_repeat('x', 101)) === null
        && ef_security_report_path(array('viewstory.php?sid=1')) === null);
check('site base accepts http(s) origins and rejects everything else',
    ef_security_site_base('https://archive.example/fanfic') === 'https://archive.example/fanfic'
        && ef_security_site_base('http://archive.example/') === 'http://archive.example'
        && ef_security_site_base('http://archive.example:8080/sub') === 'http://archive.example:8080/sub'
        && ef_security_site_base('javascript:alert(1)') === null
        && ef_security_site_base("https://ex.example/\"' onmouseover='x") === null
        && ef_security_site_base('ftp://archive.example/') === null
        && ef_security_site_base('https://ex.example/<script>') === null
        && ef_security_site_base('https://ex.example/"onmouseover="x') === null
        && ef_security_site_base(array('https://ok.example')) === null);
check('security html escapes quotes and angle brackets',
    ef_security_html('a"b<c>&d') === 'a&quot;b&lt;c&gt;&amp;d');
// The session/cookie helpers change interpreter state (headers); probe
// them in a fresh process, the same way the charset probe above does.
$sessionProbe = 'require $argv[1]."/includes/security_cookies.php";'
    . 'if(!ef_security_start_session()) { echo "no"; exit(1); }'
    . '$p = session_get_cookie_params();'
    . 'echo ($p["httponly"] === true && $p["samesite"] === "Lax" && ini_get("session.use_strict_mode") === "1" && ini_get("session.use_trans_sid") === "0") ? "yes" : "no";';
check('hardened session starter applies the cookie flag set',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($sessionProbe) . ' ' . escapeshellarg($root)) === 'yes');
// 3.5.91 port: the remember-me contract is the device token. The cookie
// setter lives in account_security.php (DB-backed issuance is pinned by
// security.php over HTTP); the probe pins the clear semantics and the
// legacy-pair expiry in a fresh process.
$deviceProbe = 'require $argv[1]."/includes/account_security.php";'
    . '$_COOKIE = array("k_useruid" => "stale", "k_salt" => "stale", "k_remember" => "tok");'
    . '$_SESSION = array("k_device" => "digest");'
    . 'ef_account_clear_legacy("k");'
    . '$legacyGone = !isset($_COOKIE["k_useruid"]) && !isset($_COOKIE["k_salt"]);'
    . '$_SESSION["k_device"] = "digest";'
    . 'ef_account_clear_session("k");'
    . '$sessionGone = !isset($_SESSION["k_device"]) && !isset($_SESSION["k_useruid"]) && !isset($_SESSION["k_salt"]);'
    . 'echo ($legacyGone && $sessionGone) ? "yes" : "no";';
check('device contract clears the legacy pair and the device session keys',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($deviceProbe) . ' ' . escapeshellarg($root)) === 'yes');
$cookiesSrc = file_get_contents($root . '/includes/security_cookies.php');
$deviceCookieSrc = file_get_contents($root . '/includes/account_security.php');
check('session and device cookies carry the hardened flag set',
    strpos($cookiesSrc, "'cookie_httponly' => \$params['httponly']") !== false
        && strpos($cookiesSrc, "'cookie_samesite' => \$params['samesite']") !== false
        && strpos($cookiesSrc, "'use_strict_mode' => 1") !== false
        && strpos($cookiesSrc, "'use_trans_sid' => 0") !== false
        && strpos($deviceCookieSrc, "'secure' => ef_security_https()") !== false
        && strpos($deviceCookieSrc, "'httponly' => true") !== false
        && strpos($deviceCookieSrc, "'samesite' => 'Lax'") !== false);
$contactSrc = file_get_contents($root . '/contact.php');
check('contact mail embeds only whitelisted escaped origins',
    strpos($contactSrc, "ef_security_report_path(\$_POST['reportpage']") !== false
        && strpos($contactSrc, 'ef_security_site_base($ef_security_site_url)') !== false
        && strpos($contactSrc, 'nl2br(ef_security_html($comments))') !== false
        && strpos($contactSrc, "\$url.\"/\".\$_POST['reportpage']") === false
        && strpos($contactSrc, "descript(\$_GET['url'])") === false);
$headerSrc = file_get_contents($root . '/header.php');
check('header starts sessions through the hardened starter',
    strpos($headerSrc, 'ef_security_start_session()') !== false
        && strpos($headerSrc, "ini_set('session.cookie_httponly'") === false);
$loginSrc = file_get_contents($root . '/user/login.php');
check('login remembers through the device token only',
    strpos($loginSrc, 'ef_account_device_forget(TABLEPREFIX, $sitekey)') !== false
        && strpos($loginSrc, "ef_account_device_issue(\$sitekey, array('uid' => \$passwd['uid']") !== false
        && strpos($loginSrc, 'setcookie($sitekey."_useruid"') === false
        && strpos($loginSrc, 'setcookie($sitekey."_salt"') === false
        && strpos($loginSrc, 'ef_account_revoke_credentials((int)$passwd[\'uid\'], $passwd[\'email\'], $storedpassword)') !== false);
check('session bootstrap reads the device token, not the legacy pair',
    strpos(file_get_contents($root . '/includes/get_session_vars.php'), 'ef_account_device_lookup($sitekey, $efDeviceDigest)') !== false
        && strpos(file_get_contents($root . '/includes/get_session_vars.php'), 'ef_account_clear_legacy($sitekey)') !== false
        && strpos(file_get_contents($root . '/includes/get_session_vars.php'), '_COOKIE[$sitekey."_useruid"]') === false
        && strpos(file_get_contents($root . '/user/logout.php'), 'ef_account_device_forget(') !== false);
check('user and logout pages start sessions through the hardened starter',
    strpos(file_get_contents($root . '/user.php'), 'ef_security_start_session()') !== false
        && strpos(file_get_contents($root . '/user/logout.php'), 'ef_security_start_session()') !== false
        && strpos(file_get_contents($root . '/user/logout.php'), 'session_regenerate_id(true)') !== false);
$newsSrc = file_get_contents($root . '/news.php');
$adminNewsSrc = file_get_contents($root . '/admin/news.php');
check('news comment deletion is a tokened POST bounded to the posted pair',
    strpos($newsSrc, "isset(\$_POST['delete_comment'])") !== false
        && strpos($newsSrc, 'ef_csrf_verify()') !== false
        && strpos($newsSrc, "isset(\$_GET['del'])") === false
        && strpos($newsSrc, 'ef_csrf_post_link(') !== false
        && strpos($newsSrc, "AND nid = '\$deleteNid' LIMIT 1") !== false
        && strpos($newsSrc, "AND comments > 0 LIMIT 1") !== false);
check('news pages reference uLEVEL, never the case-variant constant',
    strpos($newsSrc, 'uLevel') === false
        && strpos($adminNewsSrc, 'uLevel') === false);
check('characterlist validates the catid list and queries a plain IN',
    strpos($charSrc, "is_string(\$_GET['catid'])") !== false
        && strpos($charSrc, "catid IN (\".implode(',', \$catid)") !== false
        && strpos($charSrc, 'FIND_IN_SET') === false);
// The skin switcher rebuilt its redirect URL from raw GET values inside a
// JavaScript string (a quote broke out into script on every page); the
// shoutbox and poll form actions carried the same reflection for the raw
// query string. Found by the report-form probes of this round.
check('block query-string reflections are escaped',
    strpos(file_get_contents($root . '/blocks/skinchange/skinchange.php'), "addslashes(htmlspecialchars((string)\$key, ENT_QUOTES))") !== false
        && strpos(file_get_contents($root . '/blocks/shoutbox/shoutbox.php'), "htmlspecialchars(\$_SERVER['QUERY_STRING'], ENT_QUOTES)") !== false
        && strpos(file_get_contents($root . '/blocks/poll/poll.php'), "htmlspecialchars(\$_SERVER['QUERY_STRING'], ENT_QUOTES)") !== false);

// The poll block installer runs when an administrator adds the block
// (admin/blocks.php includes blocks/<name>/init.php on the tokened
// add-block POST), so the file must execute cleanly and load its storage
// helpers. A require line naming an undefined constant instead of a string
// would fatal PHP 8 mid-install.
$pollInitProbe = 'define("_CHARSET", "UTF-8"); define("TABLEPREFIX", "fanfiction_");'
    . 'function dbquery($q) { return true; } function dbrow($r) { return array(1); }'
    . 'function dbassoc($r) { return array("Type" => "mediumtext", "Null" => "YES"); }'
    . 'function accessDenied() { exit(2); }'
    . 'include $argv[1]."/blocks/poll/init.php";'
    . 'echo function_exists("ef_poll_upgrade_schema") ? "yes" : "no";';
check('poll block installer loads its storage helpers',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($pollInitProbe) . ' ' . escapeshellarg($root)) === 'yes');

// Item 63 (upstream efiction3-mod issue #11): the series rating UPDATE
// must gate on the rating aggregate, not the text-review count, or
// rate-only submissions never count toward the series rating.
$seriesreviewsSrc = file_get_contents($root . '/includes/seriesreviews.php');
check('series rating update gates on the rating aggregate',
    strpos($seriesreviewsSrc, "if(\$totalreviews !== null)") !== false
        && strpos($seriesreviewsSrc, "if(\$totalcount) \$update") === false);

check('bridge lost-password never seeds mt_srand',
    strpos($bridgeLost, 'mt_srand') === false);

// Mail encoding: PHPMailer 6.12 (vendored, 3.5.7 port) encodeFile runs on
// PHP 8 — the old 5.x bundle called get/set_magic_quotes_runtime.
require_once $root . '/includes/phpmailer/PHPMailer-6.12.0/src/PHPMailer.php';
$tmp = tempnam(sys_get_temp_dir(), 'efmail');
$payload = "attachment payload \xC3\xA4\n";
file_put_contents($tmp, $payload);
$mail = new PHPMailer\PHPMailer\PHPMailer(true);
$m = new ReflectionMethod('PHPMailer\PHPMailer\PHPMailer', 'encodeFile');
$m->setAccessible(true);
$encoded = $m->invoke($mail, $tmp, 'base64');
check('phpmailer encodeFile runs on php 8', base64_decode($encoded) === $payload);
unlink($tmp);
$pm = file_get_contents($root . '/includes/phpmailer/PHPMailer-6.12.0/src/PHPMailer.php');
check('phpmailer has no removed magic-quote calls', strpos($pm, 'get_magic_quotes_runtime') === false && strpos($pm, 'set_magic_quotes_runtime') === false);
check('phpmailer is the vendored 6.12.0 release', strpos(file_get_contents($root . '/includes/phpmailer/PHPMailer-6.12.0/VERSION'), '6.12.0') !== false);

// Version check (admin/versioncheck.php): the feed at efiction.org serves
// a trailing newline, so the untrimmed fetch never equaled $version and even
// a current install reported an update; a refused host made the fopen
// fallback fatal on PHP 8 (feof on false). Probe the page in a fresh process
// with curl disabled and both stream wrappers stubbed, the same way the
// session probe isolates header state.
$vcStub = 'error_reporting(0); define("_CHARSET", "utf-8"); $version = "3.5.90"; $output = "";'
    . 'function write_message($t) { return $t; }'
    . 'define("_VERSIONCHECK", "Version Check"); define("_RUNNINGVERSION", "running"); define("_CURRENTVERSION", "current "); '
    . 'define("_UPDATEVERSION", "need to update"); define("_UPTODATE", "up to date"); define("_VERSIONNOTALLOWED", "check unavailable");';
$vcFetchProbe = $vcStub
    . 'class probe_version_stream { private $buf = ""; private $pos = 0; public $context;'
    . ' public function stream_open($path, $mode, $options, &$opened) { $this->buf = "3.5.90\n"; return true; }'
    . ' public function stream_read($n) { $c = substr($this->buf, $this->pos, $n); $this->pos += strlen($c); return $c; }'
    . ' public function stream_eof() { return $this->pos >= strlen($this->buf); }'
    . ' public function stream_close() { } public function stream_stat() { return array(); } }'
    . 'stream_wrapper_unregister("http"); stream_wrapper_unregister("https");'
    . 'stream_wrapper_register("http", "probe_version_stream"); stream_wrapper_register("https", "probe_version_stream");'
    . 'require $argv[1]."/admin/versioncheck.php";'
    . 'echo (strpos($output, "3.5.90") !== false && strpos($output, "up to date") !== false && strpos($output, "need to update") === false) ? "yes" : "no";';
check('versioncheck trims the feed newline and reports up to date',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init -r ' . escapeshellarg($vcFetchProbe) . ' ' . escapeshellarg($root)) === 'yes');
$vcRefuseProbe = $vcStub
    . 'class probe_version_stream { public $context;'
    . ' public function stream_open($path, $mode, $options, &$opened) { return false; }'
    . ' public function stream_read($n) { return ""; }'
    . ' public function stream_eof() { return true; }'
    . ' public function stream_close() { } public function stream_stat() { return array(); } }'
    . 'stream_wrapper_unregister("http"); stream_wrapper_unregister("https");'
    . 'stream_wrapper_register("http", "probe_version_stream"); stream_wrapper_register("https", "probe_version_stream");'
    . 'require $argv[1]."/admin/versioncheck.php";'
    . 'echo (strpos($output, "check unavailable") !== false && strpos($output, "need to update") === false) ? "yes" : "no";';
check('versioncheck survives a refused feed host on php 8',
    shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init -r ' . escapeshellarg($vcRefuseProbe) . ' ' . escapeshellarg($root)) === 'yes');
$vcSrc = file_get_contents($root . '/admin/versioncheck.php');
check('versioncheck guards both fetch paths and fetches the feed over https',
    strpos($vcSrc, 'is_string($content) ? trim($content)') !== false
        && strpos($vcSrc, 'if ($location)') !== false
        && strpos($vcSrc, 'trim($buffer)') !== false
        && substr_count($vcSrc, 'https://efiction.org/version.txt') === 2
        && strpos($vcSrc, 'http://www.efiction.org/version.txt') === false);

if ($fails) {
    fwrite(STDERR, "$fails failure(s)\n");
    exit(1);
}
echo "runtime ok\n";
