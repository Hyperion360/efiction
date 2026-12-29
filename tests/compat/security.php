<?php
/**
 * Security regression harness for the eFiction maintenance fork.
 *
 * Seeds the preserved 3.5.5 fixture (a known admin, an unvalidated story
 * owned by uid 10 with coauthor uid 11, and unrelated member uid 12) and
 * drives viewstory.php, viewpage.php, and the admin custom page and message
 * forms over session-backed HTTP requests:
 *
 *   - the unpublished story role matrix (guest, owner, coauthor, unrelated
 *     member, admin),
 *   - nonexistent story ids rendering without PHP warnings,
 *   - custom pages containing PHP never executing and never exposing their
 *     source,
 *   - forged admin writes (custom page submit/preview/delete and message
 *     edits) denied without changing rows.
 *
 * Required env: EF_DB_ADMIN_USER (plus optional EF_DB_ADMIN_PASSWORD,
 * EF_DB_HOST, EF_DB_PORT, EF_DB_NAME). Optional: PHP_BIN, MYSQL_BIN.
 * Run: php tests/compat/security.php
 */
$php = getenv('PHP_BIN') ?: PHP_BINARY;
$mysql = getenv('MYSQL_BIN') ?: 'mysql';
$repo = dirname(__DIR__, 2);
$dbHost = getenv('EF_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('EF_DB_PORT') ?: '';
$dbUser = getenv('EF_DB_ADMIN_USER') ?: 'root';
$dbPass = getenv('EF_DB_ADMIN_PASSWORD') ?: '';
$dbName = getenv('EF_DB_NAME') ?: ('efiction_test_sec_' . bin2hex(random_bytes(6)));
if (!preg_match('/^efiction_test_[a-z0-9_]+$/', $dbName)) {
	fwrite(STDERR, "refusing to run: EF_DB_NAME must match ^efiction_test_[a-z0-9_]+\$ (got: $dbName)\n");
	exit(2);
}

$fails = 0;
function check(string $label, bool $cond): void {
	global $fails;
	if ($cond) {
		echo "ok: $label\n";
	} else {
		$fails++;
		echo "FAIL: $label\n";
	}
	fflush(STDOUT);
}
function shell(string $cmd): void {
	fwrite(STDERR, "[" . round(microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'] ?? 0, 1) . "] setup: " . strtok($cmd, " ") . "\n");
	exec($cmd . ' 2>&1', $out, $code);
	if ($code !== 0) {
		fwrite(STDERR, "setup command failed ($code): $cmd\n" . implode("\n", array_slice($out, -5)) . "\n");
		exit(1);
	}
}

$work = sys_get_temp_dir() . '/efiction-sec-' . bin2hex(random_bytes(4));
$web = "$work/web";
mkdir($web, 0777, true);
$marker = "$work/eval-marker";

function cleanup_work(string $work): void {
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
	@rmdir($work);
}

// ---- disposable webroot and database --------------------------------------
shell("cd " . escapeshellarg($repo) . " && tar --exclude='./.git' --exclude='./tests' --exclude='./dist' -cf - . | tar -xf - -C " . escapeshellarg($web));
$mysqlBase = escapeshellarg($mysql)
	. " -h " . escapeshellarg($dbHost)
	. ($dbPort ? " -P " . escapeshellarg($dbPort) : "")
	. " -u " . escapeshellarg($dbUser)
	. ($dbPass !== "" ? " -p" . escapeshellarg($dbPass) : "");
shell($mysqlBase . " -e " . escapeshellarg("DROP DATABASE IF EXISTS `$dbName`; CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"));
shell("gzip -dc " . escapeshellarg("$repo/tests/fixtures/efiction-3.5.5.sql.gz") . " | " . $mysqlBase . " " . escapeshellarg($dbName));
// The fixture's file backed chapters live beside the SQL dump.
shell("cp -R " . escapeshellarg("$repo/tests/fixtures/stories") . " " . escapeshellarg("$web/stories"));

// Fixture config; the web server reaches the database the same way the
// harness does.
$config = str_replace(
	array('%%DBHOST%%', '%%DBNAME%%', '%%DBUSER%%', '%%DBPASS%%'),
	array($dbPort ? "$dbHost:$dbPort" : $dbHost, $dbName, $dbUser, $dbPass),
	(string) file_get_contents("$repo/tests/fixtures/config.php.in")
);
file_put_contents("$web/config.php", $config);
chmod("$web/config.php", 0644);

// Direct database handle for row-state assertions (test database only).
$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort !== "" ? (int) $dbPort : ini_get('mysqli.default_port'));
if ($db->connect_error) {
	fwrite(STDERR, "cannot connect to the test database: {$db->connect_error}\n");
	exit(1);
}
$db->set_charset('utf8mb4');
function row_scalar(mysqli $db, string $sql): ?string {
	$res = $db->query($sql);
	$row = $res ? $res->fetch_row() : null;
	return $row === null ? null : (string) $row[0];
}

// ---- local HTTP server ------------------------------------------------------
$socket = false;
$port = 0;
for ($i = 0; $i < 50 && $socket === false; $i++) {
	$port = random_int(21000, 44000);
	$socket = @socket_create_listen($port);
}
if ($socket === false) { fwrite(STDERR, "could not allocate a port\n"); exit(1); }
socket_close($socket);
$server = proc_open(escapeshellarg($php) . " -S 127.0.0.1:" . $port . " -t " . escapeshellarg($web)
	. " -d display_errors=1 -d error_reporting=E_ALL -d opcache.enable=0 -d opcache.enable_cli=0"
	. " > " . escapeshellarg("$work/server.log") . " 2>&1",
	array(), $serverPipes);
if (!is_resource($server)) { fwrite(STDERR, "could not start the test server\n"); exit(1); }
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 100; $i++) {
	$ch = curl_init("$base/install/install.php");
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_TIMEOUT, 2);
	$probe = curl_exec($ch);
	curl_close($ch);
	if ($probe !== false && $probe !== '') break;
	usleep(100000);
}

function http(string $method, string $url, ?string &$body, ?string &$status, string $jar = '', array $post = array()): void {
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_TIMEOUT, 20);
	if ($jar !== '') {
		curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
		curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
	}
	if ($method === 'POST') {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
	}
	$raw = (string) curl_exec($ch);
	$status = (string) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	curl_close($ch);
	$split = strpos($raw, "\r\n\r\n");
	$body = $split === false ? $raw : substr($raw, $split + 4);
}
function get(string $url, ?string &$body, ?string &$status, string $jar = ''): void {
	http('GET', $url, $body, $status, $jar);
}
function post(string $url, array $fields, ?string &$body, ?string &$status, string $jar = ''): void {
	http('POST', $url, $body, $status, $jar, $fields);
}

// ---- sessions ---------------------------------------------------------------
$guestJar = "$work/jar-guest";
$adminJar = "$work/jar-admin";
$ownerJar = "$work/jar-owner";
$coauthorJar = "$work/jar-coauthor";
$memberJar = "$work/jar-member";
function login(string $jar, string $base, string $penname, string $password): void {
	$body = ''; $status = '';
	post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => $penname, 'password' => $password), $body, $status, $jar);
	if ($status !== '200') { fwrite(STDERR, "login for $penname failed: $status\n"); exit(1); }
}
login($adminJar, $base, 'FixtureAdmin', 'fixturepass123');
login($ownerJar, $base, 'AuthorOwner', 'authorpass123');
login($coauthorJar, $base, 'CoAuthor', 'coauthorpass123');
login($memberJar, $base, 'OtherMember', 'memberpass123');

// ---- 1. unpublished story role matrix ---------------------------------------
// Fixture: story 2 is unvalidated, owned by uid 10 (AuthorOwner), with
// coauthor uid 11 (CoAuthor); uid 12 (OtherMember) is unrelated. Its file
// backed chapter contains "Hidden chapter text preserved fixture."
$hidden = 'Hidden chapter text preserved fixture.';
$denied = 'Access denied. This story has not been validated';

get("$base/viewstory.php?sid=2", $body, $status, $guestJar);
check("guest is denied the unvalidated story", $status === '200' && strpos($body, $denied) !== false && strpos($body, $hidden) === false);

get("$base/viewstory.php?sid=2", $body, $status, $memberJar);
check("unrelated member is denied the unvalidated story", strpos($body, $denied) !== false && strpos($body, $hidden) === false);

get("$base/viewstory.php?sid=2", $body, $status, $ownerJar);
check("owner reads the unvalidated story", strpos($body, 'Unvalidated Fixture Story') !== false && strpos($body, $hidden) !== false);

get("$base/viewstory.php?sid=2", $body, $status, $coauthorJar);
check("coauthor reads the unvalidated story", strpos($body, 'Unvalidated Fixture Story') !== false && strpos($body, $hidden) !== false);

get("$base/viewstory.php?sid=2", $body, $status, $adminJar);
check("admin reads the unvalidated story", strpos($body, 'Unvalidated Fixture Story') !== false && strpos($body, $hidden) !== false);

get("$base/viewstory.php?sid=1", $body, $status, $guestJar);
check("guest reads the validated story", strpos($body, 'Fixture Story') !== false && strpos($body, 'Chapter One text preserved fixture.') !== false);

// Nonexistent story id: rendered safely, no PHP errors, no dereference of a
// missing row.
get("$base/viewstory.php?sid=99999", $body, $status, $guestJar);
check("nonexistent story renders a safe message", strpos($body, 'That story does not exist') !== false);
check("nonexistent story has no PHP errors", !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body));

// The header's markup filter answers a request parameter that carries HTML
// with one fixed English warning. It used to include the whole language
// file to get that line, long before _BASEDIR exists; on PHP 8 the undefined
// constant turned the warning into a fatal page on every page of the site.
foreach (array("$base/index.php?x=%3Cscript%3Ealert(1)%3C%2Fscript%3E", "$base/viewstory.php?sid=1&x=%3Cb%3Ebold%3C%2Fb%3E") as $markupUrl) {
    get($markupUrl, $body, $status, $guestJar);
    check("markup in a request parameter gets the warning and no PHP error (" . basename((string) parse_url($markupUrl, PHP_URL_PATH)) . ")",
        strpos((string) $body, 'A hacking attempt has been detected.') !== false
        && !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice|Uncaught)\b/', (string) $body));
}
// A parameter can arrive as an array (?x[]=1). preg_match() refuses an array
// on PHP 8, and the filter handed each value straight to it, so such an
// address crashed the page; markup inside the array must still be caught.
get("$base/index.php?x%5B%5D=1", $body, $status, $guestJar);
check("an array in a request parameter does not crash the page",
    $status === '200' && !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice|Uncaught|TypeError)\b/', (string) $body));
get("$base/index.php?x%5B%5D=%3Cscript%3Ealert(1)%3C%2Fscript%3E", $body, $status, $guestJar);
check("markup inside an array parameter gets the warning",
    strpos((string) $body, 'A hacking attempt has been detected.') !== false);

// ---- 2. custom pages must not execute stored PHP ----------------------------
// A validated plain page must render exactly as stored.
$db->query("INSERT INTO fanfiction_messages (message_name, message_title, message_text) VALUES ('plainpage', 'Plain Page', '<p>A plain paragraph.</p>')");

// A PHP-bearing page with a marker payload inside the harness work dir.
$payload = '<?php file_put_contents(' . var_export($marker, true) . ', "executed"); ?>ZVISIBLE';
$db->query("INSERT INTO fanfiction_messages (message_name, message_title, message_text) VALUES ('secpage', 'Security Page', '" . $db->real_escape_string($payload) . "')");

@unlink($marker);
get("$base/viewpage.php?page=plainpage", $body, $status, $guestJar);
check("plain custom page renders as stored", strpos($body, 'A plain paragraph.') !== false);

@unlink($marker);
get("$base/viewpage.php?page=secpage", $body, $status, $guestJar);
check("php-bearing page does not execute", !is_file($marker));
check("php-bearing page does not expose its source", strpos((string) $body, 'file_put_contents') === false);
check("php-bearing page does not output the payload text", strpos((string) $body, 'ZVISIBLE') === false);

// ---- 3. admin custom page form: preview, write, delete ----------------------
// Preview a PHP-bearing draft: the eval path in admin/custpages.php must not
// run it either.
@unlink($marker);
post("$base/admin.php?action=custpages&new=1", array(
	'preview' => 'Preview', 'name' => 'secpage2', 'title' => 'Security Preview',
	'text' => $payload,
), $body, $status, $adminJar);
check("admin preview does not execute the draft", !is_file($marker));
check("admin preview does not expose the draft source", strpos((string) $body, 'file_put_contents') === false);

// A forged write without the session token must be denied and change
// nothing. The fixture admin session has no token until the form is fetched.
$rows_before = row_scalar($db, "SELECT COUNT(*) FROM fanfiction_messages");
post("$base/admin.php?action=custpages", array(
	'submit' => 'Submit', 'name' => 'forged', 'title' => 'Forged', 'text' => 'forged text',
), $body, $status, $adminJar);
check("forged custom page POST is denied (403)", $status === '403');
check("forged custom page POST changed no rows", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_messages") === $rows_before);

// The legitimate form flow still works: fetch the form (token), then submit.
get("$base/admin.php?action=custpages&new=1", $body, $status, $adminJar);
if (!preg_match("/name='csrf' value='([0-9a-f]+)'/", (string) $body, $m)) {
	// Token field may be double-quoted; accept either.
	preg_match('/name="csrf" value="([0-9a-f]+)"/', (string) $body, $m);
}
check("custom page form carries a session token", isset($m[1]));
if (isset($m[1])) {
	post("$base/admin.php?action=custpages", array(
		'submit' => 'Submit', 'csrf' => $m[1], 'name' => 'legitpage', 'title' => 'Legit Page', 'text' => '<p>Legit content.</p>',
	), $body, $status, $adminJar);
	check("tokened custom page POST succeeds (200)", $status === '200');
	check("tokened custom page POST inserts the row", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_messages WHERE message_name = 'legitpage'") === '1');
}

// GET delete must be denied; the row survives.
$secpage_id = row_scalar($db, "SELECT message_id FROM fanfiction_messages WHERE message_name = 'secpage'");
get("$base/admin.php?action=custpages&delete=$secpage_id", $body, $status, $adminJar);
check("GET delete of a custom page is denied", strpos((string) $body, 'was deleted') === false);
check("GET delete changed no rows", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_messages WHERE message_id = '$secpage_id'") === '1');

// ---- 4. admin message settings: forged writes and SQL quoting ---------------
// The message editor interpolates $_GET['message'] into its queries and had
// no write token. A forged POST with a quoted message name must not alter
// the row.
$welcome_before = row_scalar($db, "SELECT message_text FROM fanfiction_messages WHERE message_name = 'welcome'");
post("$base/admin.php?action=messages&message=" . rawurlencode("welcome' OR message_name='welcome"), array(
	'submit' => 'Submit', 'text' => 'forged welcome text',
), $body, $status, $adminJar);
check("forged message edit with a quoted name is denied", $status === '403' || strpos((string) $body, 'Forbidden') !== false);
check("forged message edit changed no rows", row_scalar($db, "SELECT message_text FROM fanfiction_messages WHERE message_name = 'welcome'") === $welcome_before);

// The legitimate tokened flow still edits the message.
get("$base/admin.php?action=messages&message=welcome", $body, $status, $adminJar);
if (preg_match("/name='csrf' value='([0-9a-f]+)'/", (string) $body, $m) || preg_match('/name="csrf" value="([0-9a-f]+)"/', (string) $body, $m)) {
	post("$base/admin.php?action=messages&message=welcome", array(
		'submit' => 'Submit', 'csrf' => $m[1], 'text' => 'A new welcome message.',
	), $body, $status, $adminJar);
	check("tokened message edit succeeds", row_scalar($db, "SELECT message_text FROM fanfiction_messages WHERE message_name = 'welcome'") === 'A new welcome message.');
} else {
	check("message edit form carries a session token", false);
}

// Category creation omits catid by design. The authenticated form must save
// sanitized fields without warning about a missing edit-only input.
get("$base/admin.php?action=categories&cat=new", $body, $status, $adminJar);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $categoryCsrf);
check("new category form carries a session token", isset($categoryCsrf[1]));
$categoryFields = array(
    'submit' => 'Submit', 'csrf' => $categoryCsrf[1] ?? '',
    'category' => '<b>Category probe</b>', 'description' => '<p>Safe <b>text</b><img src=x onerror=alert(1)></p>',
    'image' => '../escape.png', 'parentcatid' => '-1', 'orderafter' => '0',
);
$categoryCount = row_scalar($db, "SELECT COUNT(*) FROM fanfiction_categories");
$forgedCategoryFields = $categoryFields;
unset($forgedCategoryFields['csrf']);
post("$base/admin.php?action=categories&cat=new", $forgedCategoryFields, $body, $status, $adminJar);
check("forged category create is denied", $status === '403' && row_scalar($db, "SELECT COUNT(*) FROM fanfiction_categories") === $categoryCount);
post("$base/admin.php?action=categories&cat=new", $categoryFields, $body, $status, $adminJar);
check("new category without edit-only id saves", $status === '200' && row_scalar($db, "SELECT COUNT(*) FROM fanfiction_categories WHERE category = 'Category probe'") === '1');
check("new category without edit-only id has no PHP warnings", !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body));
check("new category strips image traversal", row_scalar($db, "SELECT image FROM fanfiction_categories WHERE category = 'Category probe'") === '');
check("new category strips active description markup", strpos((string) row_scalar($db, "SELECT description FROM fanfiction_categories WHERE category = 'Category probe'"), 'onerror') === false);

// Standalone picker responses are executable JavaScript; hostile query values
// and stored character line breaks must not break that response contract.
$characterLabel = "Two\nLines\rEnd \"quoted\"";
$db->query("INSERT INTO fanfiction_characters (charname, catid, bio) VALUES ('" . $db->real_escape_string($characterLabel) . "', -1, '')");
$characterId = (int) $db->insert_id;
foreach (array('categorylist.php', 'browsecategories.php') as $picker) {
    get("$base/includes/$picker?catid%5B%5D=1&element=" . rawurlencode('";alert(1);//'), $body, $status, $guestJar);
    check("$picker rejects reflected code", $status === '200' && strpos((string) $body, 'var el = "";') !== false && strpos((string) $body, 'alert(1)') === false);
    check("$picker emits no PHP errors for array ids", !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body));
}
get("$base/includes/browsecategories.php?catid=-1&element=characters", $body, $status, $guestJar);
check("character line breaks stay inside a JavaScript string", preg_match('/characters\[\d+\] = new Array\(' . $characterId . ', "Two\\\\nLines\\\\rEnd \\\\"quoted\\\\""\);/', (string) $body) === 1);
$db->query("DELETE FROM fanfiction_characters WHERE charid = $characterId");

// ---- 8. full-codebase QA hardening (2026-10-15) ------------------------------
// Regression checks for the second hardening pass: cookie SQL injection in
// the session bootstrap, the editbio authorization hole, browse.php input
// validation, skin path traversal, the review edit/update IDOR, stored
// script in author responses, and the printable chapter fatal.

// Crafted remember-me cookie: a quote in the uid cookie reached the session
// bootstrap query before the salt comparison, so upstream every page load
// ran attacker SQL. The jar carries the urlencoded quote.
$badCookieJar = "$work/jar-badcookie";
@unlink($badCookieJar);
get("$base/index.php", $body, $status);
file_put_contents($badCookieJar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tfixture355key_useruid\t%27\n");
get("$base/index.php", $body, $status, $badCookieJar);
check("quote-bearing remember-me cookie renders the guest page", $status === '200' && strpos((string) $body, 'A fatal MySQL error') === false);
check("quote-bearing remember-me cookie prints no PHP errors", preg_match('/<(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);

// editbio authorization: upstream appended a not-authorized message but kept
// processing, so any member could reset another account's password.
$ownerHashBefore = row_scalar($db, "SELECT password FROM fanfiction_authors WHERE uid = 10");
post("$base/user.php?action=editbio&uid=10", array(
	'submit' => 'Submit', 'password' => 'takenover 789', 'password2' => 'takenover 789',
	'email' => 'owner@example.com', 'realname' => 'Owner',
), $body, $status, $memberJar);
check("member cannot reset another account's password", row_scalar($db, "SELECT password FROM fanfiction_authors WHERE uid = 10") === $ownerHashBefore);
post("$base/user.php?action=editbio&uid=10%27%20OR%20%271%27%3D%271", array(
	'submit' => 'Submit', 'password' => 'takenover 789', 'password2' => 'takenover 789',
	'email' => 'owner@example.com', 'realname' => 'Owner',
), $body, $status, $memberJar);
check("injected editbio uid changes no password", row_scalar($db, "SELECT password FROM fanfiction_authors WHERE uid = 10") === $ownerHashBefore);

// browse.php: search.php's escapestring/isNumber treatment was missing here.
// A lone trailing quote breaks the LIKE quoting when unescaped (upstream:
// fatal error page); escaped it is a harmless literal. Sidebar blocks list
// story titles on every page, so title-absence is not a usable signal.
get("$base/browse.php?type=titles&searchterm=x%27", $body, $status);
check("browse searchterm quote neither errors nor matches everything", $status === '200' && strpos((string) $body, 'A fatal MySQL error') === false && preg_match('/<(Warning|Fatal error|Deprecated)\b/', (string) $body) !== 1);
post("$base/browse.php?type=titles", array(
	'submit' => 'Go', 'wordlow' => "1' OR '1'='1", 'wordhigh' => '999999',
), $body, $status);
check("browse wordcount bounds are numeric only", $status === '200' && strpos((string) $body, 'A fatal MySQL error') === false);

// Skin path traversal: a skin name containing ../ redirected the skin
// includes out of skins/. A planted directory proves inclusion.
@mkdir("$web/evil", 0777);
file_put_contents("$web/evil/variables.php", "<?php file_put_contents(__DIR__ . '/pwned-marker.txt', 'x'); ");
get("$base/index.php?skin=..%2Fevil", $body, $status);
check("skin traversal does not include outside directories", !file_exists("$web/evil/pwned-marker.txt"));

// Review edit IDOR: upstream updated any review by id with no ownership
// check. Seed one review owned by uid 10 and try to rewrite it as uid 12.
$db->query("INSERT INTO fanfiction_reviews (item, chapid, reviewer, review, rating, date, uid, respond, type) VALUES (1, 0, 'AuthorOwner', 'Original review text.', 0, NOW(), 10, '0', 'ST')");
$reviewid = (string) $db->insert_id;
post("$base/reviews.php?action=edit&reviewid=$reviewid", array(
	'submit' => 'Submit', 'review' => 'Rewritten by intruder.', 'rating' => '5',
), $body, $status, $memberJar);
check("member cannot rewrite another member's review", row_scalar($db, "SELECT review FROM fanfiction_reviews WHERE reviewid = $reviewid") === 'Original review text.');

// Ratings-abuse guard: a logged-in member's repeat submission must revise
// their existing review row, not insert a fresh one and walk the average
// (upstream efiction3-mod issue #8, unfixed in every 3.x line until now).
// chapid-agnostic on purpose: reviews.php resolves the story's first
// chapter when none is posted, and the fixture has exactly one.
$db->query("DELETE FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1");
post("$base/reviews.php?action=add&item=1&type=ST", array(
	'submit' => 'Submit', 'review' => 'First rating from the member.', 'rating' => '2',
), $body, $status, $memberJar);
check("member review stored",
    (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1") === 1);
post("$base/reviews.php?action=add&item=1&type=ST", array(
	'submit' => 'Submit', 'review' => 'Revised rating from the member.', 'rating' => '5',
), $body, $status, $memberJar);
check("repeat rating revises the existing row instead of inserting",
    (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1") === 1
    && (string) row_scalar($db, "SELECT rating FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1") === '5'
    && (string) row_scalar($db, "SELECT review FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1") === 'Revised rating from the member.');
$db->query("DELETE FROM fanfiction_reviews WHERE uid = 12 AND type = 'ST' AND item = 1");

// Author response storage: upstream appended the response without
// strip_tags, so a script tag reached every visitor of the review page.
// The response form is rendered to the review owner on the revres panel.
get("$base/user.php?action=revres&reviewid=$reviewid", $body, $status, $ownerJar);
if (preg_match("/name=[\"']rid[\"'] value=[\"']([0-9]+)[\"']/", (string) $body, $ridMatch)) {
	// 3.5.83 port: the response form carries a session token; a tokenless
	// POST must be refused before anything is stored.
	preg_match("/name=[\"']csrf[\"'] value=[\"']([0-9a-f]{64})[\"']/", (string) $body, $revCsrf);
	post("$base/user.php?action=revres", array(
		'submit' => 'Submit', 'rid' => $ridMatch[1], 'response' => 'tokenless attempt',
	), $body, $status, $ownerJar);
	check("tokenless review response is refused", strpos((string) $body, 'tokenless attempt') === false);
	post("$base/user.php?action=revres", array(
		'submit' => 'Submit', 'rid' => $ridMatch[1], 'response' => '<script>alert(1)</script>harmless words', 'csrf' => $revCsrf[1] ?? '',
	), $body, $status, $ownerJar);
	check("author response stores no script tag", strpos((string) row_scalar($db, "SELECT review FROM fanfiction_reviews WHERE reviewid = " . (int) $ridMatch[1]), '<script>') === false);
} else {
	check("review response form is reachable for the story owner", false);
}

// Printable unvalidated chapter: the fork's chapter access check read a
// variable that had been unset, fatalling on PHP 8. Insert one unvalidated
// chapter into validated story 1 and read it as a guest.
$db->query("INSERT INTO fanfiction_chapters (title, inorder, storytext, validated, sid, uid) VALUES ('QA unvalidated chapter', 99, 'Hidden QA chapter text.', 0, 1, 10)");
get("$base/viewstory.php?action=printable&sid=1&chapter=99", $body, $status, $guestJar);
check("printable unvalidated chapter renders without a PHP fatal", $status === '200' && preg_match('/<(Fatal error|Warning|Deprecated)\b/', (string) $body) !== 1);

// ---- 9. admin-area CSRF gate (2026-10-15, second pass) ------------------------
// admin.php verifies the session token on every POST and its output buffer
// injects the token field into every rendered form; the GET mutations that
// upstream shipped as links are POST forms now. A sacrificial member row
// proves each side.

$db->query("INSERT INTO fanfiction_authors (uid, penname, realname, bio, email, date, password) VALUES (99, 'CsrfTarget', '', '', 'csrftarget@example.com', NOW(), 'x')");
check("csrf sacrificial member exists", row_scalar($db, "SELECT penname FROM fanfiction_authors WHERE uid = 99") === 'CsrfTarget');

// A forged POST (no token) to a destructive panel action is rejected with
// 403 and changes nothing.
post("$base/admin.php?action=members", array('confirm' => 'yes', 'delete' => '99'), $body, $status, $adminJar);
check("forged admin POST is denied (403)", $status === '403');
check("forged admin POST deleted no member", row_scalar($db, "SELECT penname FROM fanfiction_authors WHERE uid = 99") === 'CsrfTarget');

// The upstream GET link no longer executes anything.
get("$base/admin.php?action=members&confirm=yes&delete=99", $body, $status, $adminJar);
check("legacy GET delete link executes nothing", $status === '200' && row_scalar($db, "SELECT penname FROM fanfiction_authors WHERE uid = 99") === 'CsrfTarget');

// Every admin page carries the injected token in its forms (the settings
// panel always renders a large POST form).
get("$base/admin.php?action=settings", $body, $status, $adminJar);
check("admin pages inject the token into forms", preg_match("/name=['\"]csrf['\"] value=['\"][0-9a-f]{64}['\"]/", (string) $body) === 1);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $adminCsrf);

// A tokened POST executes: the sacrificial member is deleted.
if ($adminCsrf) {
	post("$base/admin.php?action=members", array('confirm' => 'yes', 'delete' => '99', 'csrf' => $adminCsrf[1]), $body, $status, $adminJar);
	check("tokened admin POST executes", $status === '200' && row_scalar($db, "SELECT penname FROM fanfiction_authors WHERE uid = 99") === null);
} else {
	check("tokened admin POST executes", false);
}

// The admin-flagged story delete requires the token too.
post("$base/stories.php?action=delete", array('confirmed' => 'yes', 'sid' => '1', 'admin' => '1', 'uid' => '10'), $body, $status, $adminJar);
check("forged admin story delete is denied", row_scalar($db, "SELECT title FROM fanfiction_stories WHERE sid = 1") === 'Fixture Story');

// The validation panel's mutation ignores GET and a forged POST alike
// (adversarial pass: this panel was missed in the first conversion round).
$chapterValidBefore = row_scalar($db, "SELECT validated FROM fanfiction_chapters WHERE chapid = 2");
get("$base/admin.php?action=validate&sid=2&chapid=2&validate=yes", $body, $status, $adminJar);
check("validation GET link publishes nothing", row_scalar($db, "SELECT validated FROM fanfiction_chapters WHERE chapid = 2") === $chapterValidBefore);
post("$base/admin.php?action=validate&sid=2&chapid=2", array('validate' => 'yes'), $body, $status, $adminJar);
check("forged validation POST publishes nothing", $status === '403' && row_scalar($db, "SELECT validated FROM fanfiction_chapters WHERE chapid = 2") === $chapterValidBefore);

// The classifications type delete works through the tokened POST (its
// handler read type_id from GET only after conversion and was a no-op).
$db->query("INSERT INTO fanfiction_classtypes (classtype_id, classtype_title, classtype_name) VALUES (99, 'QA Type', 'qatype')");
if (!empty($adminCsrf)) {
	post("$base/admin.php?action=classifications", array('delete' => 'type', 'type_id' => '99', 'csrf' => $adminCsrf[1]), $body, $status, $adminJar);
	check("tokened classifications type delete executes", $status === '200' && row_scalar($db, "SELECT classtype_name FROM fanfiction_classtypes WHERE classtype_id = 99") === null);
} else {
	check("tokened classifications type delete executes", false);
}

// Lost-password responses no longer distinguish known from unknown mail,
// and the 3.5.91 port replaced the mailed password with a reset link: both
// addresses get the identical generic message, no mail, and no write. The
// POST now also requires the session token, so the form is fetched first.
$postFixGeneric = 'If the address is eligible, we will email a password reset link.';
get("$base/user.php?action=lostpassword", $body, $status, $guestJar);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $lpCsrf);
check("lost-password form carries a session token", isset($lpCsrf[1]));
post("$base/user.php?action=lostpassword", array('submit' => 'Submit', 'csrf' => $lpCsrf[1] ?? '', 'email' => 'nobody@example.com'), $body, $status, $guestJar);
$unknownMail = strpos((string) $body, $postFixGeneric) !== false;
post("$base/user.php?action=lostpassword", array('submit' => 'Submit', 'csrf' => $lpCsrf[1] ?? '', 'email' => 'somebody-else@example.com'), $body, $status, $guestJar);
check("lost-password response is uniform", $unknownMail && strpos((string) $body, $postFixGeneric) !== false);
check("lost-password panel creates its storage tables lazily",
    (int) row_scalar($db, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        . " AND table_name IN ('fanfiction_account_resets', 'fanfiction_account_reset_limits', 'fanfiction_account_devices')") === 3);
// Both probe posts counted toward the rate limit; clear them so later runs
// and the harness's own flows are unaffected.
$db->query("DELETE FROM fanfiction_log WHERE log_type = 'LP' AND log_ip = INET_ATON('127.0.0.1')");

// Login brute-force throttle: ten failures lock the form for this address;
// the lock is then cleared so nothing downstream inherits it.
for ($attempt = 0; $attempt < 10; $attempt++) {
	post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'FixtureAdmin', 'password' => 'wrong password'), $body, $status, $guestJar);
}
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'FixtureAdmin', 'password' => 'fixturepass123'), $body, $status, $guestJar);
check("eleventh attempt is throttled even with the right password", $status === '200' && strpos((string) $body, 'Too many failed sign-in attempts') !== false);
$db->query("DELETE FROM fanfiction_log WHERE log_type = 'LF' AND log_ip = INET_ATON('127.0.0.1')");
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'FixtureAdmin', 'password' => 'fixturepass123'), $body, $status, $guestJar);
check("login works again once the throttle window is cleared", $status === '200' && strpos((string) $body, 'name="pswd"') === false);

// ---- 10. bcrypt upgrade-on-login (3.5.7 port) ---------------------------------
// A legacy md5 row upgrades transparently at login, the same password keeps
// working, and a wrong password is still rejected. The salt assertion is the
// re-login itself: get_session_vars compares md5(email . stored_password)
// unchanged, so a fresh login after the row turned bcrypt proves the salt is
// derived from the stored hash. The remember-me variant proves the cookie
// path on a session-less jar (only the uid/salt pair authenticates).
$upgradeJar = "$work/jar-upgrade";
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123'), $body, $status, $upgradeJar);
check("legacy md5 login upgrades row to bcrypt",
    strncmp((string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'"), '$2y$', 4) === 0);

post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123'), $body, $status, $upgradeJar);
check("bcrypt user re-logins with same password (salt from stored hash)",
    $status === '200' && strpos((string) $body, 'name="pswd"') === false);

post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'not-the-password'), $body, $status, $upgradeJar);
check("wrong password rejected after upgrade",
    strpos((string) $body, "doesn't match the one in our database") !== false);
// Clear the failed attempt so later runs inherit no throttle rows.
$db->query("DELETE FROM fanfiction_log WHERE log_type = 'LF' AND log_ip = INET_ATON('127.0.0.1')");

$cookieJar = "$work/jar-upgrade-cookie";
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123', 'cookiecheck' => '1'), $body, $status, $cookieJar);
// Strip the PHP session cookie so ONLY the device token can authenticate;
// validating then proves the issued token's digest row matches this member
// and that get_session_vars restored the session from it.
$jarLines = file($cookieJar, FILE_IGNORE_NEW_LINES);
$strippedJar = '';
foreach ($jarLines as $jarLine) {
    if ($jarLine !== '' && strpos($jarLine, '#') !== 0 && preg_match("/\tPHPSESSID\t/", $jarLine) !== 1) $strippedJar .= "$jarLine\n";
}
file_put_contents($cookieJar, $strippedJar);
get("$base/user.php", $body, $status, $cookieJar);
check("remember-me device token authenticates without a session",
    $status === '200' && strpos((string) $body, 'name="pswd"') === false);
// The device row carries a 30-day server-side expiry bound to the current
// email + stored hash.
$devRow = $db->query("SELECT uid, credential, expires FROM fanfiction_account_devices")->fetch_assoc();
$devMember = $db->query("SELECT uid, email, password FROM fanfiction_authors WHERE penname = 'OtherMember'")->fetch_assoc();
check("device row expires server-side within 30 days and binds the credentials",
    $devRow && (int) $devRow['uid'] === (int) $devMember['uid']
    && $devRow['expires'] > time() + 29 * 86400 && $devRow['expires'] <= time() + 30 * 86400 + 5
    && hash_equals($devRow['credential'], hash('sha256', strlen($devMember['email']).':'.$devMember['email'].$devMember['password'])));

// Task 4 (3.5.91 port): the lost-password request must never write a
// password before the member acts. The harness cannot deliver mail, so the
// issued link is removed again and the row must be byte-identical to
// before; a reset row, if any, holds only a 64-hex digest.
$memberEmail = (string) row_scalar($db, "SELECT email FROM fanfiction_authors WHERE penname = 'OtherMember'");
$hashBeforeReset = (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'");
post("$base/user.php?action=lostpassword", array('submit' => 'Submit', 'csrf' => $lpCsrf[1] ?? '', 'email' => $memberEmail), $body, $status, $guestJar);
$lprow = (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'");
$lpTokenRows = (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets");
check("lost-password request writes no password and issues only a digest token",
    $lprow === $hashBeforeReset
    && ($lpTokenRows === 0 || strlen((string) row_scalar($db, "SELECT token FROM fanfiction_account_resets")) === 64));
$db->query("DELETE FROM fanfiction_account_resets");
$db->query("DELETE FROM fanfiction_log WHERE log_type = 'LP'");

// Admin-forced reset stores the hash before mailing, so it is deterministic.
post("$base/admin.php?action=members", array('confirm' => 'yes', 'release' => '12', 'csrf' => $adminCsrf[1]), $body, $status, $adminJar);
check("admin member reset issues bcrypt",
    strncmp((string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE uid = 12"), '$2y$', 4) === 0);

// Reset for later sections so md5-era assumptions elsewhere still hold:
$db->query("UPDATE fanfiction_authors SET password = '" . md5('memberpass123') . "' WHERE penname = 'OtherMember'");

// update.php widen form: the §10 login above already widened this fixture's
// column, so the admin form must be absent; a tokenless widen POST is inert.
get("$base/update.php", $body, $status, $adminJar);
check("update.php hides the widen form once the column is wide",
    strpos((string) $body, "Widen password column") === false);
post("$base/update.php", array('widen' => '1'), $body, $status, $adminJar);
$plen = (int) row_scalar($db, "SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fanfiction_authors' AND COLUMN_NAME = 'password'");
check("tokenless widen POST changes nothing",
    $plen === 255);

// ---- 11. ALTER-denied fallback contract (3.5.7 port) -------------------------
// ef_ensure_password_column must degrade to md5 mode on hosts that deny the
// widening ALTER. Proven at the exact statement level: under a user without
// ALTER, the helper's statements throw a CATCHABLE mysqli_sql_exception (the
// helper wraps them in try/catch and returns false) and the narrow column
// survives untouched — never a truncated hash.
$oldMode = (string) row_scalar($db, "SELECT @@SESSION.sql_mode");
$db->query("SET SESSION sql_mode = ''");
$db->query("DROP TABLE IF EXISTS efiction_probe_authors");
$db->query("CREATE TABLE efiction_probe_authors (uid INT PRIMARY KEY, password varchar(40) NOT NULL default '0', date datetime NOT NULL default '0000-00-00 00:00:00')");
$probeUser = "efnoalter_" . bin2hex(random_bytes(6));
$db->query("CREATE USER '$probeUser'@'%' IDENTIFIED BY 'efnopass'");
$db->query("GRANT SELECT, INSERT, UPDATE ON `" . $dbName . "`.* TO '$probeUser'@'%'");
$probeDb = @new mysqli($dbHost, $probeUser, 'efnopass', $dbName, $dbPort !== "" ? (int) $dbPort : 3306);
$denied = false;
if ($probeDb->connect_errno === 0) {
    $probeDb->query("SET SESSION sql_mode = ''");
    try {
        $probeDb->query("ALTER TABLE efiction_probe_authors CHANGE `password` `password` varchar(255) NOT NULL default '0'");
    } catch (mysqli_sql_exception $e) {
        $denied = true; // the catch path ef_ensure_password_column takes
    }
    $probeDb->close();
}
check("denied ALTER throws the catchable exception the helper handles", $denied === true);
check("narrow column survives a denied widening (md5 mode)",
    (int) row_scalar($db, "SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'efiction_probe_authors' AND COLUMN_NAME = 'password'") === 40);
$db->query("DROP USER IF EXISTS '$probeUser'@'%'");
$db->query("DROP TABLE IF EXISTS efiction_probe_authors");
$db->query("SET SESSION sql_mode = '" . $oldMode . "'");

// ---- 12. official 3.5.89 ports: news CSRF, contact whitelist, pickers -----
// News comment deletion was a GET link (news.php?cid=X&del=1), so any page
// an admin visited could carry an image tag that deleted comments. It is a
// tokened POST form now, bounded to the posted pair. The same pages carried
// a case-variant uLevel constant (undefined on PHP 8: a fatal for every
// admin news view); the render checks below pin that fixed too.
$db->query("INSERT INTO fanfiction_news (title, author, story, time, comments) VALUES ('Security news', 'FixtureAdmin', 'news body', NOW(), 1)");
$secNewsId = (string) $db->insert_id;
$db->query("INSERT INTO fanfiction_comments (nid, uid, comment, time) VALUES ($secNewsId, 12, 'Comment to delete.', NOW())");
$secCommentId = (string) $db->insert_id;

get("$base/news.php?nid=$secNewsId", $body, $status, $adminJar);
check("admin views a news story without PHP errors", $status === '200' && preg_match('/<(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);
get("$base/news.php", $body, $status, $adminJar);
check("admin views the news list without PHP errors", $status === '200' && preg_match('/<(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);
get("$base/admin.php?action=news", $body, $status, $adminJar);
check("admin opens the news panel without PHP errors", $status === '200' && preg_match('/<(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);

get("$base/news.php?action=newsstory&nid=$secNewsId&cid=$secCommentId&del=1", $body, $status, $adminJar);
check("legacy GET comment delete executes nothing", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_comments WHERE cid = $secCommentId") === '1');

post("$base/news.php?action=newsstory&nid=$secNewsId", array('delete_comment' => '1', 'cid' => $secCommentId, 'nid' => $secNewsId), $body, $status, $adminJar);
check("tokenless news comment delete is denied (403)", $status === '403' && row_scalar($db, "SELECT COUNT(*) FROM fanfiction_comments WHERE cid = $secCommentId") === '1');

get("$base/news.php?nid=$secNewsId", $body, $status, $adminJar);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $newsCsrf);
check("news comment admin options render the tokened delete form", isset($newsCsrf[1]));
post("$base/news.php?action=newsstory&nid=$secNewsId", array('delete_comment' => '1', 'cid' => $secCommentId, 'nid' => $secNewsId, 'csrf' => $newsCsrf[1] ?? ''), $body, $status, $adminJar);
check("tokened news comment delete removes the row and decrements the counter",
    row_scalar($db, "SELECT COUNT(*) FROM fanfiction_comments WHERE cid = $secCommentId") === '0'
        && row_scalar($db, "SELECT comments FROM fanfiction_news WHERE nid = $secNewsId") === '0');

// Contact/report form: the reflected reportpage value is whitelisted and
// escaped (a crafted url parameter used to reach the hidden field and the
// mail body raw).
get("$base/contact.php?action=report&url=" . rawurlencode('viewstory.php?sid=2'), $body, $status, $guestJar);
check("report form carries a whitelisted destination", $status === '200' && strpos((string) $body, "value='viewstory.php?sid=2'") !== false);
get("$base/contact.php?action=report&url=" . rawurlencode('viewstory.php?sid=1" onmouseover="alert(1)'), $body, $status, $guestJar);
check("report form drops quote-bearing destinations",
    $status === '200'
        && strpos((string) $body, "value='viewstory.php?sid=1") === false
        && strpos((string) $body, '" onmouseover') === false
        && strpos((string) $body, '&quot; onmouseover=&quot;') !== false);
get("$base/contact.php?action=report&url=" . rawurlencode('admin.php?action=members&delete=99'), $body, $status, $guestJar);
check("report form drops non-whitelisted local actions",
    $status === '200' && strpos((string) $body, "value='admin.php") === false
        && strpos((string) $body, 'members&delete') === false
        && strpos((string) $body, 'members&amp;delete') !== false);

// The character picker tolerates array and junk catid values (explode
// TypeError and missing-index classes on PHP 8) while keeping its
// JavaScript response contract.
get("$base/includes/characterlist.php?catid%5B%5D=1&element=characters", $body, $status, $guestJar);
check("characterlist rejects array catid without PHP errors",
    $status === '200' && preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);
get("$base/includes/characterlist.php?catid=1&element%5B%5D=characters", $body, $status, $guestJar);
check("characterlist rejects array element without PHP errors",
    $status === '200' && strpos((string) $body, "var element = '';") !== false
        && preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);
get("$base/includes/characterlist.php?catid=abc&element=characters", $body, $status, $guestJar);
check("characterlist tolerates junk catid without PHP errors",
    $status === '200' && preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1);
get("$base/includes/characterlist.php?catid=1&element=characters", $body, $status, $guestJar);
check("characterlist still serves JavaScript", strpos((string) $body, "var element = 'characters';") !== false);

// The hardened session cookie: the login response sets PHPSESSID with
// httponly and Lax (and no session id in the URL anywhere).
$postFields = array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123');
$ch = curl_init("$base/user.php?action=login");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
$rawHeaders = (string) curl_exec($ch);
curl_close($ch);
check("login session cookie is httponly and Lax",
    preg_match('/Set-Cookie: PHPSESSID=[^;]+; path=\/; HttpOnly; SameSite=Lax/i', $rawHeaders) === 1);
// Remember-me: the 3.5.91 port replaces the uid/salt pair with a single
// random token cookie carrying the same flag set.
$ch = curl_init("$base/user.php?action=login");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields + array('cookiecheck' => '1'));
$rawHeaders = (string) curl_exec($ch);
curl_close($ch);
$rememberCookies = preg_match('/Set-Cookie: fixture355key_remember=[0-9a-f]{64}; expires=[^;]+; Max-Age=\d+; path=\/; HttpOnly; SameSite=Lax/i', $rawHeaders) === 1
    && strpos($rawHeaders, 'fixture355key_useruid=') === false
    && strpos($rawHeaders, 'fixture355key_salt=') === false;
check("remember-me device cookie carries httponly and Lax", $rememberCookies);

// The author contact form honors the archive's panel settings (upstream
// 3.5.91): a hidden panel, or one above the visitor's level, serves neither
// the form nor the send path, and the default profile tab is never contact.
$notAuthorized = 'You are not authorized to access that function.';
// Fresh sessions: earlier sections reuse the shared jars for login probes.
$contactGuest = "$work/jar-contact-guest";
$contactMember = "$work/jar-contact-member";
login($contactMember, $base, 'OtherMember', 'memberpass123');
$contactUrl = "$base/viewuser.php?action=contact&uid=10";
$db->query("UPDATE fanfiction_panels SET panel_hidden = 1, panel_level = 0 WHERE panel_name = 'contact'");
get($contactUrl, $body, $status, $contactGuest);
check("hidden contact panel serves no form to a guest",
    strpos((string) $body, 'name="comments"') === false && strpos((string) $body, $notAuthorized) !== false);
post($contactUrl, array('submit' => 'submit', 'email' => 'x@example.com', 'subject' => 's', 'comments' => 'c'), $body, $status, $contactGuest);
check("hidden contact panel refuses the send path",
    strpos((string) $body, $notAuthorized) !== false && strpos((string) $body, 'Action successful') === false);
$db->query("UPDATE fanfiction_panels SET panel_hidden = 0, panel_level = 0 WHERE panel_name = 'contact'");
get($contactUrl, $body, $status, $contactGuest);
check("enabled contact panel serves the form to a guest",
    strpos((string) $body, 'name="comments"') !== false && strpos((string) $body, $notAuthorized) === false);
$db->query("UPDATE fanfiction_panels SET panel_hidden = 0, panel_level = 1 WHERE panel_name = 'contact'");
get($contactUrl, $body, $status, $contactGuest);
check("member-level contact panel is denied to a guest", strpos((string) $body, 'name="comments"') === false && strpos((string) $body, $notAuthorized) !== false);
get($contactUrl, $body, $status, $contactMember);
check("member-level contact panel serves a member", strpos((string) $body, 'name="comments"') !== false);
$db->query("UPDATE fanfiction_panels SET panel_hidden = 0, panel_level = 0, panel_order = 0 WHERE panel_name = 'contact'");
get("$base/viewuser.php?uid=10", $body, $status, $contactGuest);
check("default profile tab is never the contact form", strpos((string) $body, 'name="comments"') === false);
$db->query("UPDATE fanfiction_panels SET panel_hidden = 1, panel_level = 0, panel_order = 0 WHERE panel_name = 'contact'");

// The admin news editor (upstream 3.5.91): the form id is validated, and
// stored values render escaped in their attributes and the textarea instead
// of breaking out of them.
$newsStmt = $db->prepare("INSERT INTO fanfiction_news (title, author, story, time) VALUES (?, ?, ?, NOW())");
$newsTitle = 't" onfocus="x'; $newsAuthor = 'a"><i id=authbreak>'; $newsStory = 'body</textarea><i id=storybreak>';
$newsStmt->bind_param('sss', $newsTitle, $newsAuthor, $newsStory);
$newsStmt->execute();
$editNewsId = (string) $db->insert_id;
get("$base/admin.php?action=news&form=$editNewsId", $body, $status, $adminJar);
check("news editor renders stored values escaped",
    $status === '200' && strpos((string) $body, '<i id=authbreak>') === false && strpos((string) $body, '<i id=storybreak>') === false
        && strpos((string) $body, 'onfocus=&quot;x') !== false && strpos((string) $body, 'body&lt;/textarea&gt;') !== false);
get("$base/admin.php?action=news&form=" . rawurlencode('new"><i id=formbreak>'), $body, $status, $adminJar);
check("news editor never reflects a raw form id", strpos((string) $body, '<i id=formbreak>') === false && strpos((string) $body, 'name="nid"') === false);
get("$base/admin.php?action=news&form=99999", $body, $status, $adminJar);
check("news editor refuses a nonexistent id without PHP errors",
    preg_match('/<(Warning|Fatal error|Parse error|Deprecated|Notice)\b/', (string) $body) !== 1 && strpos((string) $body, 'name="story"') === false);
get("$base/admin.php?action=news&form=new", $body, $status, $adminJar);
check("news editor still opens the add form", strpos((string) $body, 'name="story"') !== false);

// ---- 13. one-time reset links (3.5.91 port) ---------------------------------
// The full redeem path without mail: a token is planted directly with the
// digest and credential binding the port stores, then driven through the
// real GET form and the tokened POST. The jar stays anonymous on purpose:
// earlier sections' jars logged in, and members are denied the panel.
// OtherMember's row is bcrypt here (section 12's login upgraded it); the
// checks read the stored hash at section start instead of assuming a format.
$resetGuest = "$work/jar-reset-guest";
$passwordAtSectionStart = (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'");
$db->query("DELETE FROM fanfiction_account_resets");
$resetMember = $db->query("SELECT uid, email, password FROM fanfiction_authors WHERE penname = 'OtherMember'")->fetch_assoc();
$resetSite = hash('sha256', 'fixture355key');
$resetCred = hash('sha256', strlen($resetMember['email']).':'.$resetMember['email'].$resetMember['password']);
$resetToken = str_repeat('ab', 32); // valid 64-hex shape
$resetIns = $db->prepare("INSERT INTO fanfiction_account_resets (site, uid, token, credential, expires) VALUES (?, ?, ?, ?, ?)");
$resetExp = time() + 600;
$resetDigest = hash('sha256', $resetToken);
$resetIns->bind_param('sissi', $resetSite, $resetMember['uid'], $resetDigest, $resetCred, $resetExp);
$resetIns->execute();

get("$base/user.php?action=lostpassword&reset=" . str_repeat('zz', 32), $body, $status, $resetGuest);
check("malformed reset link is refused without consuming anything",
    strpos((string) $body, 'This password reset link is invalid') !== false
    && (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets") === 1);
// A well-formed but unknown token renders the form on GET (GET never
// consumes; only the tokened POST can apply it).
get("$base/user.php?action=lostpassword&reset=" . str_repeat('cd', 32), $body, $status, $resetGuest);
check("unknown reset link renders no confirmation and consumes nothing",
    strpos((string) $body, 'This password reset link is invalid') === false
    && strpos((string) $body, 'has been changed') === false
    && (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets") === 1);

get("$base/user.php?action=lostpassword&reset=$resetToken", $body, $status, $resetGuest);
check("reset link renders the set-password form", strpos((string) $body, 'name="password2"') !== false);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $resetCsrf);
check("reset form carries a session token", isset($resetCsrf[1]));

post("$base/user.php?action=lostpassword", array('reset_token' => $resetToken, 'password' => 'short', 'password2' => 'short', 'csrf' => $resetCsrf[1] ?? ''), $body, $status, $resetGuest);
check("short reset password is refused and the token survives",
    strpos((string) $body, 'Use matching passwords of 8 to 72 bytes.') !== false
    && (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets") === 1);

post("$base/user.php?action=lostpassword", array('reset_token' => $resetToken, 'password' => 'a brand new password', 'password2' => 'a brand new password'), $body, $status, $resetGuest);
check("tokenless redeem is refused",
    (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'") === $passwordAtSectionStart
    && (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets") === 1);

post("$base/user.php?action=lostpassword", array('reset_token' => $resetToken, 'password' => 'a brand new password', 'password2' => 'a brand new password', 'csrf' => $resetCsrf[1] ?? ''), $body, $status, $resetGuest);
$redeemedPw = (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'");
check("redeem stores a working bcrypt hash and consumes the token",
    password_verify('a brand new password', $redeemedPw) && strncmp($redeemedPw, '$2y$', 4) === 0
    && $redeemedPw !== $passwordAtSectionStart
    && (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_resets") === 0);

post("$base/user.php?action=lostpassword", array('reset_token' => $resetToken, 'password' => 'another new password', 'password2' => 'another new password', 'csrf' => $resetCsrf[1] ?? ''), $body, $status, $resetGuest);
check("replayed reset token is refused",
    strpos((string) $body, 'This password reset link is invalid') !== false
    && strncmp((string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'"), '$2y$', 4) === 0);

// A link whose credential binding no longer matches (the password or email
// changed after the link was issued) must never apply. The member's row is
// cleared first so a broken consumption above fails its own check instead
// of colliding on the (site, uid) primary key here.
$db->query("DELETE FROM fanfiction_account_resets");
$staleMember = $db->query("SELECT uid, email, password FROM fanfiction_authors WHERE penname = 'OtherMember'")->fetch_assoc();
$staleCred = hash('sha256', strlen($staleMember['email']).':'.$staleMember['email'].'not-the-current-password');
$staleToken = str_repeat('ef', 32);
$staleIns = $db->prepare("INSERT INTO fanfiction_account_resets (site, uid, token, credential, expires) VALUES (?, ?, ?, ?, ?)");
$staleExp = time() + 600;
$staleDigest = hash('sha256', $staleToken);
$staleIns->bind_param('sissi', $resetSite, $staleMember['uid'], $staleDigest, $staleCred, $staleExp);
$staleIns->execute();
$postStaleBefore = (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'");
post("$base/user.php?action=lostpassword", array('reset_token' => $staleToken, 'password' => 'stale link password', 'password2' => 'stale link password', 'csrf' => $resetCsrf[1] ?? ''), $body, $status, $resetGuest);
check("reset link bound to stale credentials is refused",
    (string) row_scalar($db, "SELECT password FROM fanfiction_authors WHERE penname = 'OtherMember'") === $postStaleBefore);
$db->query("DELETE FROM fanfiction_account_resets");
// Restore the fixture password so reruns and later sections stay consistent.
$db->query("UPDATE fanfiction_authors SET password = '" . md5('memberpass123') . "' WHERE penname = 'OtherMember'");
$db->query("DELETE FROM fanfiction_log WHERE log_type = 'LP'");

// ---- 14. server-side remember-me expiry (3.5.91 port) -----------------------
// A device token is revoked by logout, consumed by any password change, and
// the retired uid/salt pair no longer authenticates even with valid values.
function strip_session_cookie(string $jar): void {
    $lines = file($jar, FILE_IGNORE_NEW_LINES) ?: array();
    $kept = '';
    foreach ($lines as $jarLine) {
        if ($jarLine !== '' && strpos($jarLine, '#') !== 0 && preg_match("/\tPHPSESSID\t/", $jarLine) !== 1) $kept .= "$jarLine\n";
    }
    file_put_contents($jar, $kept);
}

// Logout revocation: a remember-me login followed by a logout in the same
// session deletes the device row, so the token is worthless everywhere.
$deviceJar = "$work/jar-device";
$db->query("DELETE FROM fanfiction_account_devices");
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123', 'cookiecheck' => '1'), $body, $status, $deviceJar);
get("$base/user.php?action=logout", $body, $status, $deviceJar);
strip_session_cookie($deviceJar);
get("$base/user.php?action=login", $body, $status, $deviceJar);
check("logout revokes the device token server-side",
    (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_devices") === 0
    && $status === '200' && strpos((string) $body, 'id="pswd"') !== false);

// Password change consumption: the remember cookie a member holds stops
// authenticating once the password changes (the credential hash no longer
// matches anything).
$consumeJar = "$work/jar-consume";
post("$base/user.php?action=login", array('submit' => 'submit', 'penname' => 'OtherMember', 'password' => 'memberpass123', 'cookiecheck' => '1'), $body, $status, $consumeJar);
post("$base/user.php?action=editbio", array('submit' => 'Submit', 'password' => 'changed pw 99', 'password2' => 'changed pw 99', 'email' => 'other@fixture.local', 'realname' => 'Other'), $body, $status, $consumeJar);
check("password change consumes the device row",
    (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_account_devices") === 0);
strip_session_cookie($consumeJar);
get("$base/user.php?action=login", $body, $status, $consumeJar);
check("a token bound to old credentials no longer authenticates",
    $status === '200' && strpos((string) $body, 'id="pswd"') !== false);
// Restore the fixture password and clear any device rows the probes left.
$db->query("UPDATE fanfiction_authors SET password = '" . md5('memberpass123') . "' WHERE penname = 'OtherMember'");
$db->query("DELETE FROM fanfiction_account_devices");

// The retired pair: the exact _useruid/_salt cookies that authenticated
// before this port (uid plus md5(email . stored hash)) must now be inert,
// and the response expires them.
$legacyJar = "$work/jar-legacy";
@unlink($legacyJar);
$legacySalt = md5('other@fixture.local' . md5('memberpass123'));
file_put_contents($legacyJar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tfixture355key_useruid\t12\n"
    . "127.0.0.1\tFALSE\t/\tFALSE\t0\tfixture355key_salt\t$legacySalt\n");
get("$base/user.php?action=login", $body, $status, $legacyJar);
check("the retired uid/salt pair no longer authenticates",
    $status === '200' && strpos((string) $body, 'id="pswd"') !== false
    && strpos((string) $body, 'A fatal MySQL error') === false);

// ---- 15. update.php account-table form (3.5.91 port) ------------------------
// The administrator's recovery path: a missing table makes update.php offer
// the tokened form; the GET probe renders it without running DDL, and the
// POST recreates the storage idempotently.
$db->query("DROP TABLE fanfiction_account_reset_limits");
get("$base/update.php", $body, $status, $adminJar);
$acctTablesAfterGet = (int) row_scalar($db, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
    . " AND table_name IN ('fanfiction_account_resets', 'fanfiction_account_reset_limits', 'fanfiction_account_devices')");
check("update.php offers the account-table step and its GET runs no DDL",
    strpos((string) $body, 'name="acctables"') !== false && $acctTablesAfterGet === 2);
preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $updateAcctCsrf);
post("$base/update.php", array('acctables' => '1', 'csrf' => $updateAcctCsrf[1] ?? ''), $body, $status, $adminJar);
check("tokened update.php POST recreates the account tables",
    strpos((string) $body, 'account security tables are in place') !== false
    && (int) row_scalar($db, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        . " AND table_name IN ('fanfiction_account_resets', 'fanfiction_account_reset_limits', 'fanfiction_account_devices')") === 3);
get("$base/update.php", $body, $status, $adminJar);
check("update.php hides the account-table step once the tables exist",
    strpos((string) $body, 'name="acctables"') === false
    && strpos((string) $body, 'A fatal MySQL error') === false);

// ---- 16. moderation, ownership and news comments (3.5.92 port) --------------
// The fixture's zero-date columns refuse ALTER and INSERT under MySQL 8's strict mode.
$mode16 = (string) row_scalar($db, "SELECT @@SESSION.sql_mode");
$db->query("SET SESSION sql_mode = ''");
$db->query("UPDATE fanfiction_settings SET roundrobins = 1, newscomments = 1, revdelete = 2, allowseries = 2, reviewsallowed = 1, autovalidate = 0");
$db->query("ALTER TABLE fanfiction_settings ADD anonchallenges TINYINT(1) NOT NULL DEFAULT 0");
if (!$db->query("SHOW COLUMNS FROM fanfiction_stories LIKE 'challenges'")->num_rows) $db->query("ALTER TABLE fanfiction_stories ADD challenges varchar(200) NOT NULL DEFAULT '0'");
$db->query("CREATE TABLE fanfiction_challenges (chalid int NOT NULL auto_increment, challenger varchar(200) NOT NULL default '', uid int NOT NULL default 0, title varchar(250) NOT NULL default '', catid varchar(200) NOT NULL default '', characters varchar(200) NOT NULL default '', summary text NOT NULL, responses int NOT NULL default 0, PRIMARY KEY (chalid)) ENGINE=MyISAM");
foreach (array('FixtureAdmin' => 'fixturepass123', 'AuthorOwner' => 'authorpass123', 'OtherMember' => 'memberpass123') as $name => $pw) {
	$db->query("UPDATE fanfiction_authors SET password = '" . md5($pw) . "' WHERE penname = '$name'");
}
$a16 = "$work/jar16-admin"; $o16 = "$work/jar16-owner"; $m16 = "$work/jar16-member"; $g16 = "$work/jar16-guest";
login($a16, $base, 'FixtureAdmin', 'fixturepass123');
login($o16, $base, 'AuthorOwner', 'authorpass123');
login($m16, $base, 'OtherMember', 'memberpass123');

$db->query("INSERT INTO fanfiction_challenges (chalid, challenger, uid, title, catid, summary, responses) VALUES (100, 'AuthorOwner', 10, 'Seed Challenge', '-1', 'Seed.', 1)");
$token = function (string $jar) use ($base): string {
	$body = ''; $status = '';
	get("$base/modules/challenges/challenges.php?action=respond&chalid=100", $body, $status, $jar);
	return preg_match("/name=['\"]csrf['\"] value=['\"]([0-9a-f]{64})['\"]/", (string) $body, $m) ? $m[1] : '';
};
$aTok = $token($a16); $oTok = $token($o16); $mTok = $token($m16);
check("sessions for the permission probes carry a token", $aTok !== '' && $oTok !== '' && $mTok !== '');

// News comments: upstream updated any comment for anyone who posted its id.
$db->query("INSERT INTO fanfiction_news (nid, author, title, story, time, comments) VALUES (100, 'FixtureAdmin', 'Seed News', 'Old news <img src=\"x.png\" onerror=\"alert(16)\"> body.', NOW(), 1)");
$db->query("INSERT INTO fanfiction_comments (cid, nid, uid, comment, time) VALUES (100, 100, 10, 'Owner comment <script>alert(17)</script>', NOW())");
post("$base/news.php?nid=100", array('submit' => 'Submit', 'cid' => '100', 'comment' => 'rewritten by guest'), $body, $status, $g16);
post("$base/news.php?nid=100", array('submit' => 'Submit', 'cid' => '100', 'comment' => 'rewritten by member', 'csrf' => $mTok), $body, $status, $m16);
check("guests and members cannot rewrite a news comment", strpos((string) row_scalar($db, "SELECT comment FROM fanfiction_comments WHERE cid = 100"), 'Owner comment') === 0);
post("$base/news.php?nid=100", array('submit' => 'Submit', 'comment' => 'tokenless comment'), $body, $status, $m16);
check("a tokenless news comment is refused", (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_comments WHERE nid = 100") === 1);
post("$base/news.php?nid=100", array('submit' => 'Submit', 'comment' => 'tokened comment', 'csrf' => $mTok), $body, $status, $m16);
check("a tokened member comment is stored", (int) row_scalar($db, "SELECT COUNT(*) FROM fanfiction_comments WHERE nid = 100 AND uid = 12") === 1);
get("$base/news.php?nid=100", $body, $status, $g16);
check("older news and comments render without their scripts", $status === '200' && strpos((string) $body, 'Old news') !== false && strpos((string) $body, 'Owner comment') !== false && strpos((string) $body, 'onerror="alert(16)') === false && strpos((string) $body, '<script>alert(17)') === false);

// Moderation: a member's posted validated/feature flags are ignored.
$newStory = array('submit' => 'Add Story', 'title' => 'Self Approved', 'summary' => 'Probe.', 'storynotes' => '', 'catid' => '1', 'rid' => '1', 'chaptertitle' => 'One', 'storytext' => 'Probe chapter text.', 'validated' => '1', 'feature' => '1');
post("$base/stories.php?action=newstory", $newStory, $body, $status, $m16);
check("member submission stays unvalidated and unfeatured under its own name",
    row_scalar($db, "SELECT CONCAT(validated, featured, uid) FROM fanfiction_stories WHERE title = 'Self Approved'") === '0012');

// Round robin: others may add a chapter, never edit or delete the story.
$db->query("INSERT INTO fanfiction_stories (sid, title, summary, storynotes, catid, rid, date, updated, uid, validated, rr) VALUES (100, 'Robin Story', 's', '', '1', '1', NOW(), NOW(), 10, '1', '1')");
$db->query("INSERT INTO fanfiction_chapters (chapid, title, inorder, notes, endnotes, validated, wordcount, sid, uid, storytext) VALUES (100, 'Robin One', 1, '', '', '1', 2, 100, 10, '')");
post("$base/stories.php?action=editstory&sid=100", array_merge($newStory, array('title' => 'Hijacked', 'sid' => '100')), $body, $status, $m16);
post("$base/stories.php?action=delete", array('confirmed' => 'yes', 'sid' => '100', 'csrf' => $mTok), $body, $status, $m16);
check("round robin does not let another member edit or delete the story",
    row_scalar($db, "SELECT CONCAT(title, '/', uid) FROM fanfiction_stories WHERE sid = 100") === 'Robin Story/10');
get("$base/stories.php?action=editchapter&chapid=100", $body, $status, $m16);
check("round robin does not open another author's chapter", strpos((string) $body, 'name="storytext"') === false);
get("$base/stories.php?action=newchapter&sid=100&inorder=1", $body, $status, $m16);
check("round robin still lets another member add a chapter", strpos((string) $body, 'name="storytext"') !== false);

// Series: only the owner (or a moderator) deletes, and the confirm works.
$db->query("INSERT INTO fanfiction_series (seriesid, title, summary, uid) VALUES (100, 'Seed Series', 's', 10)");
$db->query("INSERT INTO fanfiction_inseries (seriesid, sid, inorder, confirmed) VALUES (100, 1, 1, 1), (100, 100, 2, 1)");
post("$base/series.php?action=delete", array('confirmed' => 'yes', 'seriesid' => '100', 'csrf' => $mTok), $body, $status, $m16);
check("a member cannot delete another member's series", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_series WHERE seriesid = 100") === '1');
post("$base/series.php?action=delete", array('confirmed' => 'yes', 'seriesid' => '100', 'inorder' => '2', 'csrf' => $oTok), $body, $status, $o16);
check("the owner's confirmed removal takes one item and keeps the series",
    row_scalar($db, "SELECT COUNT(*) FROM fanfiction_inseries WHERE seriesid = 100") === '1'
    && row_scalar($db, "SELECT COUNT(*) FROM fanfiction_series WHERE seriesid = 100") === '1');
post("$base/series.php?action=delete", array('confirmed' => 'yes', 'seriesid' => '100', 'csrf' => $oTok), $body, $status, $o16);
check("the owner's confirmed delete removes the series", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_series WHERE seriesid = 100") === '0');

// Challenges: responses are tokened, limited to your own work, counted once.
$respond = "$base/modules/challenges/challenges.php?action=respond&chalid=100";
$db->query("UPDATE fanfiction_challenges SET responses = 0 WHERE chalid = 100");
post($respond, array('submit' => 'submit', 'sid[0]' => '1', 'csrf' => $mTok), $body, $status, $m16);
check("a member cannot answer a challenge with another author's story", row_scalar($db, "SELECT responses FROM fanfiction_challenges WHERE chalid = 100") === '0');
post($respond, array('submit' => 'submit', 'sid[0]' => '1'), $body, $status, $o16);
check("a tokenless challenge response is refused", row_scalar($db, "SELECT responses FROM fanfiction_challenges WHERE chalid = 100") === '0');
post($respond, array('submit' => 'submit', 'sid[0]' => '1', 'csrf' => $oTok), $body, $status, $o16);
post($respond, array('submit' => 'submit', 'sid[0]' => '1', 'csrf' => $oTok), $body, $status, $o16);
check("the author's response counts once", row_scalar($db, "SELECT responses FROM fanfiction_challenges WHERE chalid = 100") === '1');
get("$base/modules/challenges/challenges.php?action=remove&chalid=100&sid=1", $body, $status, $m16);
check("a member cannot remove another author's response", row_scalar($db, "SELECT responses FROM fanfiction_challenges WHERE chalid = 100") === '1');
post("$base/modules/challenges/challenges.php?action=delete", array('confirmed' => 'yes', 'chalid' => '100', 'csrf' => $mTok), $body, $status, $m16);
check("a member cannot delete another member's challenge", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_challenges WHERE chalid = 100") === '1');
post("$base/modules/challenges/challenges.php?action=delete", array('confirmed' => 'yes', 'chalid' => '100', 'csrf' => $oTok), $body, $status, $o16);
check("the owner deletes a challenge that has responses without a fatal",
    row_scalar($db, "SELECT COUNT(*) FROM fanfiction_challenges WHERE chalid = 100") === '0'
    && strpos((string) $body, 'Fatal error') === false
    && !in_array('100', explode(',', (string) row_scalar($db, "SELECT challenges FROM fanfiction_stories WHERE sid = 1")), true));

// Reviews: repeats count once, and only the author may delete others'.
$db->query("DELETE FROM fanfiction_reviews");
$db->query("UPDATE fanfiction_stories SET reviews = 0, rating = 0 WHERE sid = 1");
foreach (array('2', '4') as $r) post("$base/reviews.php?action=add&item=1&type=ST", array('submit' => 'Submit', 'review' => "Count probe $r.", 'rating' => $r), $body, $status, $m16);
check("a repeat review leaves the story count at one", row_scalar($db, "SELECT CONCAT(reviews, '/', rating) FROM fanfiction_stories WHERE sid = 1") === '1/4');
$rid16 = (string) row_scalar($db, "SELECT reviewid FROM fanfiction_reviews WHERE uid = 12");
$db->query("UPDATE fanfiction_reviews SET uid = 1 WHERE reviewid = $rid16");
post("$base/reviews.php?action=delete", array('delete' => 'yes', 'reviewid' => $rid16, 'csrf' => $mTok), $body, $status, $m16);
get("$base/reviews.php?action=delete&delete=yes&reviewid=$rid16", $body, $status, $o16);
check("strangers and tokenless links cannot delete a review", row_scalar($db, "SELECT COUNT(*) FROM fanfiction_reviews WHERE reviewid = $rid16") === '1');
post("$base/reviews.php?action=delete", array('delete' => 'yes', 'reviewid' => $rid16, 'csrf' => $oTok), $body, $status, $o16);
check("the story author deletes it and the count and rating clear",
    row_scalar($db, "SELECT COUNT(*) FROM fanfiction_reviews WHERE reviewid = $rid16") === '0'
    && row_scalar($db, "SELECT CONCAT(reviews, '/', rating) FROM fanfiction_stories WHERE sid = 1") === '0/0');

$db->query("SET SESSION sql_mode = '" . $mode16 . "'");

// ---- teardown ---------------------------------------------------------------
if ($fails) {
	// Keep the disposable environment for inspection unless KEEP_WORK=0.
	if (getenv('KEEP_WORK') !== '0') {
		fwrite(STDERR, "work dir kept for inspection: $work\n");
	} else {
		proc_terminate($server);
		proc_close($server);
		cleanup_work($work);
	}
	fwrite(STDERR, "$fails failure(s)\n");
	exit(1);
}
proc_terminate($server);
proc_close($server);
$db->close();
cleanup_work($work);
echo "security ok\n";
