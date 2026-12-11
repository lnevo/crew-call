<?php
// Crew Call API tests: php tests/api_test.php   (uses a fresh temporary data folder and the sample config)
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/crewcall-test-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
putenv("CREWCALL_DATA=$dir");
putenv('CREWCALL_LAYOUT=' . dirname(__DIR__) . '/public/config.json');
require dirname(__DIR__) . '/lib/api.php';

use CrewCall\Fail;
use CrewCall\Raw;
use function CrewCall\handle;

$fails = 0;
$n = 0;
function ok(bool $cond, string $what): void
{
    global $fails, $n;
    $n++;
    if (!$cond) {
        $fails++;
        echo "FAIL: $what\n";
    }
}
function fails_with(int $status, callable $fn, string $what): void
{
    try {
        $fn();
        ok(false, "$what (no error)");
    } catch (Fail $e) {
        ok($e->status === $status, "$what (got {$e->status}: {$e->getMessage()})");
    }
}
$guest = ['method' => 'POST', 'ip' => '10.0.0.1'];
$get = ['method' => 'GET', 'ip' => '10.0.0.1'];

// Hardening: private session folder, owner-only files, WAL, no writes when the schema is current.
$sd = CrewCall\session_dir();
ok(is_dir($sd) && (fileperms($sd) & 0777) === 0700, 'session folder is 0700');
ok(CrewCall\start_session() && session_save_path() === $sd, 'session starts in the private folder');
session_write_close();
$_SESSION = [];
CrewCall\db();
ok((fileperms("$dir/crewcall.sqlite") & 0077) === 0, 'database file is owner-only');
ok(CrewCall\db()->query('PRAGMA journal_mode')->fetchColumn() === 'wal', 'database uses WAL');
$ch = CrewCall\db()->query('SELECT total_changes()')->fetchColumn();
CrewCall\migrate(CrewCall\db());
ok(CrewCall\db()->query('SELECT total_changes()')->fetchColumn() === $ch, 'migrate writes nothing when the schema is current');

// Not logged in: admin actions refused.
$_SESSION = [];
fails_with(401, fn() => handle('sessions', [], $get), 'admin read needs login');
fails_with(503, fn() => handle('login', ['password' => 'x'], $guest), 'login without a password set');

CrewCall\save_private_config(['admin_password_hash' => password_hash('correct horse', PASSWORD_DEFAULT)]);
fails_with(401, fn() => handle('login', ['password' => 'wrong'], $guest), 'wrong password');
$out = handle('login', ['password' => 'correct horse'], $guest);
ok(!empty($out['csrf']) && !empty($_SESSION['cc_admin']), 'login sets the session');
$admin = ['method' => 'POST', 'ip' => '10.0.0.2', 'csrf' => $out['csrf']];
fails_with(403, fn() => handle('set_signup', ['open' => true], ['method' => 'POST', 'ip' => 'x', 'csrf' => 'bad']), 'admin write needs CSRF');

// Admin writes must be POST: a GET with a valid admin session is refused and changes nothing.
foreach (['set_signup', 'group_save', 'group_delete', 'contact_save', 'contact_delete', 'session_save', 'session_delete',
    'assign', 'rsvp_admin', 'rsvp_delete', 'logout'] as $act) {
    fails_with(405, fn() => handle($act, ['open' => true, 'name' => 'X', 'id' => 1], $get + ['csrf' => $out['csrf']]), "GET $act refused");
}
ok(handle('signup_state', [], $get)['open'] === false && !empty($_SESSION['cc_admin']), 'refused GET writes changed nothing');

// Sign-up: closed by default, honeypot, default group.
fails_with(403, fn() => handle('signup', ['name' => 'A', 'email' => 'a@example.org'], $guest), 'sign-up closed by default');
handle('set_signup', ['open' => true], $admin);
ok(handle('signup_state', [], $get)['open'] === true, 'sign-up opens');
handle('signup', ['name' => 'Bot', 'email' => 'bot@example.org', 'website' => 'http://spam'], $guest);
ok(count(handle('contacts', [], $get)['contacts']) === 0, 'honeypot stores nothing');
handle('signup', ['name' => 'Ann Rider', 'email' => 'Ann@Example.org', 'interests' => ['local'], 'mode' => 'in_person'], $guest);
$contacts = handle('contacts', [], $get)['contacts'];
$groups = handle('groups', [], $get)['groups'];
$public = array_values(array_filter($groups, fn($g) => $g['is_default']))[0];
ok(count($contacts) === 1 && $contacts[0]['email'] === 'ann@example.org', 'sign-up adds a contact, email lower-cased');
ok($contacts[0]['group_ids'] === [$public['id']] && $public['name'] === 'Public', 'sign-up joins the Public group');
handle('signup', ['name' => 'Someone Else', 'email' => 'ann@example.org'], $guest);
ok(handle('contacts', [], $get)['contacts'][0]['name'] === 'Ann Rider', 'a repeat sign-up does not rename a contact');
fails_with(400, fn() => handle('signup', ['name' => 'X', 'email' => 'not-an-email'], $guest), 'bad email refused');
fails_with(400, fn() => handle('signup', ['name' => 'X', 'email' => 'x@example.org', 'interests' => ['nope']], $guest), 'unknown job refused');

// Groups.
$groups = handle('group_save', ['name' => 'Regulars'], $admin)['groups'];
$reg = array_values(array_filter($groups, fn($g) => $g['name'] === 'Regulars'))[0];
fails_with(409, fn() => handle('group_delete', ['id' => $public['id']], $admin), 'default group cannot be deleted');
$contacts = handle('contact_save', ['name' => 'Bo Hostler', 'email' => 'bo@example.org', 'group_ids' => [$reg['id']]], $admin)['contacts'];
$bo = array_values(array_filter($contacts, fn($c) => $c['email'] === 'bo@example.org'))[0];
ok($bo['group_ids'] === [$reg['id']], 'admin contact in the chosen group only');
$emails = handle('emails', ['group_id' => $reg['id']], $get)['emails'];
ok(count($emails) === 1 && $emails[0]['email'] === 'bo@example.org', 'addresses by group');
fails_with(409, fn() => handle('group_save', ['name' => 'regulars'], $admin), 'duplicate group name is 409');
fails_with(409, fn() => handle('contact_save', ['name' => 'Bo Two', 'email' => 'BO@example.org'], $admin), 'duplicate contact email is 409');
fails_with(409, fn() => handle('contact_save', ['id' => $bo['id'], 'name' => 'Bo', 'email' => 'ann@example.org'], $admin), 'renaming onto another email is 409');
// A bad group id must not wipe the contact's groups.
fails_with(400, fn() => handle('contact_save', ['id' => $bo['id'], 'name' => 'Bo Hostler', 'email' => 'bo@example.org', 'group_ids' => [$public['id'], 'x']], $admin), 'bad group id refused');
$bo2 = array_values(array_filter(handle('contacts', [], $get)['contacts'], fn($c) => $c['id'] === $bo['id']))[0];
ok($bo2['group_ids'] === [$reg['id']], 'bad group id leaves groups unchanged');

// Sessions and answers.
$d = handle('session_save', ['title' => 'Ops Night', 'number' => '5', 'date' => '2027-01-16', 'doors' => '18:30', 'trains' => '19:00',
    'end_time' => '22:00', 'min_crew' => 2, 'jobs' => ['dispatcher', 'yardmaster', 'local'], 'status' => 'draft'], $admin);
$sid = $d['session']['id'];
$tok = $d['session']['token'];
ok(strlen($tok) >= 16, 'session has a token');
fails_with(404, fn() => handle('session', ['t' => $tok], $get), 'draft session hidden from guests');
handle('session_save', ['id' => $sid, 'title' => 'Ops Night', 'number' => '5', 'date' => '2027-01-16', 'doors' => '18:30', 'trains' => '19:00',
    'end_time' => '22:00', 'min_crew' => 2, 'jobs' => ['dispatcher', 'yardmaster', 'local'], 'status' => 'open'], $admin);
$pub = handle('session', ['t' => $tok], $get)['session'];
ok(!isset($pub['token']) && !isset($pub['id']) && !isset($pub['min_crew']), 'guest view has no admin fields');
fails_with(400, fn() => handle('session_save', ['title' => 'X', 'date' => '2027-02-30'], $admin), 'impossible date refused');
fails_with(400, fn() => handle('session_save', ['title' => 'X', 'date' => '2027-02-03', 'doors' => '25:00'], $admin), 'bad time refused');

$r = handle('rsvp', ['t' => $tok, 'name' => 'Ann Rider', 'email' => 'ann@example.org', 'answer' => 'yes', 'jobs' => ['local', 'yardmaster']], $guest);
ok(!empty($r['key']), 'rsvp returns an edit key');
fails_with(409, fn() => handle('rsvp', ['t' => $tok, 'name' => 'Ann', 'email' => 'ann@example.org', 'answer' => 'no'], $guest), 'another browser cannot change an answer');
handle('rsvp', ['t' => $tok, 'name' => 'Ann', 'email' => 'ann@example.org', 'answer' => 'maybe', 'key' => $r['key']], $guest);
fails_with(400, fn() => handle('rsvp', ['t' => $tok, 'name' => 'C', 'email' => 'c@example.org', 'answer' => 'yes', 'jobs' => ['through']], $guest), 'job not offered refused');
fails_with(400, fn() => handle('rsvp', ['t' => $tok, 'name' => 'C', 'email' => 'c@example.org', 'answer' => 'yes', 'jobs' => ['local', 'yardmaster', 'dispatcher']], $guest), 'at most two jobs');
fails_with(404, fn() => handle('rsvp', ['t' => 'wrongwrongwrongwrong', 'name' => 'C', 'email' => 'c@example.org', 'answer' => 'yes'], $guest), 'wrong token');
$cyk = handle('rsvp', ['t' => $tok, 'name' => 'Cy New', 'email' => 'cy@example.org', 'answer' => 'yes', 'mode' => 'remote', 'jobs' => ['dispatcher']], $guest);
$all = handle('contacts', [], $get)['contacts'];
$cy = array_values(array_filter($all, fn($c) => $c['email'] === 'cy@example.org'))[0];
ok($cy['group_ids'] === [$public['id']] && $cy['source'] === 'rsvp', 'a new guest from a session link joins Public');

// A concurrent duplicate answer (unique violation) is a 409, not a 500.
fails_with(409, fn() => CrewCall\or_conflict(fn() => CrewCall\db()->exec('INSERT INTO rsvps (session_id, contact_id, answer, updated)
    SELECT session_id, contact_id, "yes", "x" FROM rsvps LIMIT 1'), 'dup'), 'duplicate answer row is 409');

// The host records Bo by phone, then Bo answers on the page and claims it.
$d = handle('rsvp_admin', ['session_id' => $sid, 'contact_id' => $bo['id'], 'answer' => 'yes'], $admin);
$r2 = handle('rsvp', ['t' => $tok, 'name' => 'Bo', 'email' => 'bo@example.org', 'answer' => 'yes', 'jobs' => ['yardmaster']], $guest);
ok(!empty($r2['key']), 'guest claims an answer the host typed in');

$d = handle('session_detail', ['id' => $sid], $get);
ok($d['summary']['yes'] === 2 && $d['summary']['maybe'] === 1 && $d['summary']['remote'] === 1, 'summary counts');
ok($d['summary']['enough_crew'] === true, 'minimum crew met');
ok($d['summary']['open_required_jobs'] === ['dispatcher', 'yardmaster'], 'required jobs open before assignment');
$cyr = array_values(array_filter($d['rsvps'], fn($x) => $x['email'] === 'cy@example.org'))[0];
$d = handle('assign', ['rsvp_id' => $cyr['id'], 'job' => 'dispatcher'], $admin);
ok($d['summary']['open_required_jobs'] === ['yardmaster'], 'assigning fills a required job');
fails_with(400, fn() => handle('assign', ['rsvp_id' => $cyr['id'], 'job' => 'bogus'], $admin), 'unknown job not assigned');

$csv = handle('roster_csv', ['id' => $sid], $get);
ok($csv instanceof Raw && str_contains($csv->body, '"Dispatcher"') && str_contains($csv->body, 'cy@example.org'), 'roster CSV');
ok(CrewCall\csv_cell('=HYPERLINK("x")') === '"\'=HYPERLINK(""x"")"', 'CSV formula cells defused');

$ics = handle('ics', ['t' => $tok], $get);
ok($ics instanceof Raw && str_contains($ics->body, 'DTSTART:20270116T233000Z') && str_contains($ics->body, 'DTEND:20270117T030000Z'), 'ics times in UTC');
ok(!str_contains($ics->body, $tok), 'ics does not carry the token when no base URL');

// Crew list: first names of confirmed crew, only for a guest whose own proven answer is yes.
$crew = fn(array $in) => handle('crew', $in + ['t' => $tok], ['method' => 'POST', 'ip' => '10.7.7.' . random_int(1, 250)]);
fails_with(403, fn() => $crew(['email' => 'ann@example.org', 'key' => $r['key']]), 'a maybe guest gets no names');
fails_with(403, fn() => $crew(['email' => 'cy@example.org', 'key' => 'wrong']), 'a wrong key gets no names');
fails_with(403, fn() => $crew(['email' => 'cy@example.org', 'key' => '']), 'an empty key gets no names');
fails_with(404, fn() => handle('crew', ['t' => 'wrongwrongwrongwrong', 'email' => 'cy@example.org', 'key' => $cyk['key']], $guest), 'a wrong token gets no names');
fails_with(405, fn() => handle('crew', ['t' => $tok, 'email' => 'cy@example.org', 'key' => $cyk['key']], $get), 'crew needs POST');
$handle_no = handle('rsvp', ['t' => $tok, 'name' => 'Dee Gone', 'email' => 'dee@example.org', 'answer' => 'no'], $guest);
fails_with(403, fn() => $crew(['email' => 'dee@example.org', 'key' => $handle_no['key']]), 'a no guest gets no names');
handle('rsvp', ['t' => $tok, 'name' => '  Eve   van Dyke ', 'email' => 'eve@example.org', 'answer' => 'yes'], $guest);
$list = $crew(['email' => 'cy@example.org', 'key' => $cyk['key']])['crew'];
ok(array_column($list, 'first_name') === ['Bo', 'Cy', 'Eve'], 'a yes guest gets sorted first names only');
ok(array_column($list, 'you') === [false, true, false], 'the caller is marked as you');
$json = json_encode($list);
ok(!str_contains($json, 'Rider') && !str_contains($json, 'Hostler') && !str_contains($json, 'New') && !str_contains($json, 'Dyke') && !str_contains($json, '@'), 'no surnames or emails in the crew list');
ok(count($list[0]) === 2, 'crew entries carry only a first name and the you flag');

// Closed sessions refuse answers; rate limit.
handle('session_save', ['id' => $sid, 'title' => 'Ops Night', 'date' => '2027-01-16', 'jobs' => ['local'], 'status' => 'closed'], $admin);
fails_with(409, fn() => handle('rsvp', ['t' => $tok, 'name' => 'D', 'email' => 'd@example.org', 'answer' => 'yes'], $guest), 'closed session refuses answers');
for ($i = 0; $i < 4; $i++) {
    handle('signup', ['name' => "P$i", 'email' => "p$i@example.org"], ['method' => 'POST', 'ip' => '10.9.9.9']);
}
handle('signup', ['name' => 'P5', 'email' => 'p5@example.org'], ['method' => 'POST', 'ip' => '10.9.9.9']);
fails_with(429, fn() => handle('signup', ['name' => 'P6', 'email' => 'p6@example.org'], ['method' => 'POST', 'ip' => '10.9.9.9']), 'sign-up rate limit');
fails_with(405, fn() => handle('signup', ['name' => 'G', 'email' => 'g@example.org'], $get), 'sign-up needs POST');

// Deleting a contact removes their answers.
handle('contact_delete', ['id' => $cy['id']], $admin);
$d = handle('session_detail', ['id' => $sid], $get);
ok(count(array_filter($d['rsvps'], fn($x) => $x['email'] === 'cy@example.org')) === 0, 'contact delete removes answers');

// Header mode: a reverse proxy's login stands in for the password.
$set_auth = function (array $auth) {
    $cfg = CrewCall\private_config();
    $cfg['admin_auth'] = $auth;
    CrewCall\save_private_config($cfg);
};
$proxy = function (array $server) {
    foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_USER', 'HTTP_X_FORWARDED_GROUPS', 'HTTP_X_PROXY_SECRET'] as $k) {
        unset($_SERVER[$k]);
    }
    $_SERVER = $server + $_SERVER;
};
// Password mode ignores the header, even from a trusted address.
$_SESSION = [];
$proxy(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_USER' => 'ann']);
ok(handle('whoami', [], $get) === ['admin' => false], 'password mode ignores the user header');
fails_with(401, fn() => handle('sessions', [], $get), 'password mode: header is no login');

$set_auth(['mode' => 'header', 'user_header' => 'X-Forwarded-User', 'groups_header' => 'X-Forwarded-Groups',
    'required_group' => 'crew-admins', 'secret_header' => 'X-Proxy-Secret', 'secret' => 's3cret', 'sign_out_url' => '/oauth2/sign_out']);
$good = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_USER' => 'ann', 'HTTP_X_FORWARDED_GROUPS' => 'x, crew-admins',
    'HTTP_X_PROXY_SECRET' => 's3cret'];
$proxy($good);
$_SESSION = [];
$who = handle('whoami', [], $get);
ok($who['admin'] === true && $who['csrf'] !== '' && $who['mode'] === 'header' && $who['sign_out_url'] === '/oauth2/sign_out',
    'header mode accepts a trusted user header and issues a CSRF token');
ok(is_array(handle('sessions', [], $get)), 'header admin reads');
$hdr = ['method' => 'POST', 'ip' => '127.0.0.1', 'csrf' => $who['csrf']];
ok(handle('set_signup', ['open' => false], $hdr)['signup_open'] === false, 'header admin write with CSRF works');
fails_with(403, fn() => handle('set_signup', ['open' => true], ['method' => 'POST', 'ip' => '127.0.0.1']), 'header mode write without CSRF fails');
fails_with(403, fn() => handle('set_signup', ['open' => true], ['method' => 'POST', 'ip' => '127.0.0.1', 'csrf' => 'bad']), 'header mode write with a bad CSRF fails');
fails_with(403, fn() => handle('login', ['password' => 'correct horse'], $guest), 'password login refused in header mode');
$denied = function (array $over, string $what) use ($proxy, $good, $get) {
    $proxy($over + $good);
    $_SESSION = [];
    ok(handle('whoami', [], $get)['admin'] === false, "header mode refuses $what");
    fails_with(401, fn() => handle('sessions', [], $get), "header mode: $what gets 401");
};
$denied(['REMOTE_ADDR' => '10.0.0.9'], 'the header from an untrusted address');
$denied(['HTTP_X_PROXY_SECRET' => 'wrong'], 'a wrong secret');
$denied(['HTTP_X_FORWARDED_GROUPS' => 'x, other'], 'a missing group');
$denied(['HTTP_X_FORWARDED_USER' => ''], 'an empty user header');
$proxy($good);
unset($_SERVER['HTTP_X_PROXY_SECRET']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === false, 'header mode refuses a missing secret');
$proxy($good);
unset($_SERVER['HTTP_X_FORWARDED_USER']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === false, 'header mode refuses a missing user header');
// Without a secret, the trusted address alone is enough; with no trust check at all nothing is accepted.
$set_auth(['mode' => 'header']);
$proxy(['REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_USER' => 'ann']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === true, 'default trusted addresses include ::1');
$proxy(['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_USER' => 'ann']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === false, 'default trusted addresses refuse others');
$set_auth(['mode' => 'header', 'trusted_proxies' => []]);
$proxy(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_USER' => 'ann']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === false, 'header mode with no trust check accepts nothing');
// Secret only (no address check).
$set_auth(['mode' => 'header', 'trusted_proxies' => [], 'secret_header' => 'X-Proxy-Secret', 'secret' => 's3cret']);
$proxy(['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_USER' => 'ann', 'HTTP_X_PROXY_SECRET' => 's3cret']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === true, 'a matching secret can stand alone');
$set_auth(['mode' => 'header', 'trusted_proxies' => '127.0.0.1']);
$proxy(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_USER' => 'ann']);
$_SESSION = [];
ok(handle('whoami', [], $get)['admin'] === false, 'a trusted_proxies value that is not a list accepts nothing');
$set_auth([]);
$proxy(['REMOTE_ADDR' => '127.0.0.1']);
$_SESSION = [];

array_map('unlink', glob("$dir/sessions/*"));
@rmdir("$dir/sessions");
array_map('unlink', glob("$dir/*"));
rmdir($dir);
$fails = (int) $GLOBALS['fails']; // ok() counts through `global`, which static analysis does not follow
echo $fails ? "$fails of $n checks failed\n" : "all $n checks passed\n";
exit($fails ? 1 : 0);
