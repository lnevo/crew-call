<?php
// Crew Call API handlers. public/api.php calls handle(); tests call it directly.
declare(strict_types=1);

namespace CrewCall;

require_once __DIR__ . '/crewcall.php';

final class Raw
{
    public function __construct(public string $body, public string $type, public string $filename = '')
    {
    }
}

// Admin sign-in settings from the private config, with defaults. Mode "password" (default) uses the admin password;
// mode "header" trusts a user header set by a reverse proxy that has already signed the person in.
function admin_auth(): array
{
    $c = private_config()['admin_auth'] ?? [];
    $c = is_array($c) ? $c : [];
    $list = fn($v, array $default) => is_array($v) ? array_values(array_filter(array_map('strval', $v), fn($x) => $x !== '')) : $default;
    return [
        'mode' => ($c['mode'] ?? 'password') === 'header' ? 'header' : 'password',
        'user_header' => (string) ($c['user_header'] ?? 'X-Forwarded-User'),
        'groups_header' => (string) ($c['groups_header'] ?? ''),
        'required_group' => (string) ($c['required_group'] ?? ''),
        'trusted_proxies' => $list($c['trusted_proxies'] ?? null, ['127.0.0.1', '::1']),
        // A trusted_proxies value that is not a list is a mistake; header mode then accepts nothing.
        'valid' => !isset($c['trusted_proxies']) || is_array($c['trusted_proxies']),
        'secret_header' => (string) ($c['secret_header'] ?? ''),
        'secret' => (string) ($c['secret'] ?? ''),
        'sign_out_url' => (string) ($c['sign_out_url'] ?? ''),
    ];
}

// A request header's value as PHP stores it in $_SERVER; '' when absent or the name is not a plain header name.
function request_header(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9-]+$/', $name)) {
        return '';
    }
    return trim((string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? ''));
}

// The signed-in user named by the proxy's header, or '' when the request is not from a trusted proxy,
// lacks the shared secret, lacks the user header, or lacks the required group. Fails closed: with no trust check
// configured nothing is accepted.
function header_user(): string
{
    $a = admin_auth();
    if ($a['mode'] !== 'header' || !$a['valid'] || ($a['trusted_proxies'] === [] && $a['secret'] === '')) {
        return '';
    }
    if ($a['trusted_proxies'] !== [] && !in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $a['trusted_proxies'], true)) {
        return '';
    }
    if ($a['secret'] !== '' && ($a['secret_header'] === '' || !hash_equals($a['secret'], request_header($a['secret_header'])))) {
        return '';
    }
    if ($a['required_group'] !== '') {
        $groups = array_map('trim', explode(',', request_header($a['groups_header'])));
        if (!in_array($a['required_group'], $groups, true)) {
            return '';
        }
    }
    return request_header($a['user_header']);
}

function is_admin(): bool
{
    if (admin_auth()['mode'] === 'header') {
        $user = header_user();
        if ($user === '') {
            return false;
        }
        // The CSRF token belongs to the session; a different proxy user gets a fresh one.
        if (($_SESSION['cc_user'] ?? null) !== $user || empty($_SESSION['cc_csrf'])) {
            $_SESSION['cc_user'] = $user;
            $_SESSION['cc_csrf'] = random_token();
        }
        return true;
    }
    return !empty($_SESSION['cc_admin']);
}

function require_admin(array $ctx): void
{
    if (!is_admin()) {
        fail(401, 'log in first');
    }
    if (($ctx['method'] ?? 'GET') !== 'GET') {
        check_csrf($ctx);
    }
}

// Every admin write carries the CSRF token given at login.
function check_csrf(array $ctx): void
{
    if (!hash_equals((string) ($_SESSION['cc_csrf'] ?? ''), (string) ($ctx['csrf'] ?? ''))) {
        fail(403, 'stale page; reload and try again');
    }
}

const GUEST_ACTIONS = ['config', 'signup_state', 'signup', 'session', 'rsvp', 'crew', 'ics', 'login', 'whoami'];
// Admin actions that only read; every other admin action writes and needs POST plus the CSRF token.
const ADMIN_READS = ['sessions', 'session_detail', 'contacts', 'groups', 'emails', 'settings', 'roster_csv'];

function handle(string $action, array $in, array $ctx): array|Raw
{
    $ip = (string) ($ctx['ip'] ?? '');
    if (!in_array($action, GUEST_ACTIONS, true)) {
        require_admin($ctx);
        if (!in_array($action, ADMIN_READS, true)) {
            post_only($ctx);
            check_csrf($ctx);
        }
    }
    switch ($action) {
        // ------------------------------------------------ guests
        case 'config':
            return public_config();

        case 'signup_state':
            return ['open' => setting('signup_open') === '1'];

        case 'signup':
            post_only($ctx);
            if (text($in, 'website', 200) !== '') {
                return ['ok' => true]; // honeypot: look the same, store nothing
            }
            if (setting('signup_open') !== '1') {
                fail(403, 'sign-up is closed right now');
            }
            rate_limit($ip, 'signup', 5, 3600);
            $name = text($in, 'name', 80, true);
            $email = email($in);
            $phone = text($in, 'phone', 40);
            $interests = job_list($in, 'interests', 50);
            $mode = one_of($in, 'mode', MODES, 'in_person');
            [$id, $created] = upsert_contact($name, $email, $phone, 'signup');
            if ($created) {
                db()->prepare('UPDATE contacts SET interests = ?, mode = ? WHERE id = ?')
                    ->execute([json_encode($interests), $mode, $id]);
            }
            // Same answer whether or not the address was known, so the form does not reveal who is on the list.
            return ['ok' => true];

        case 'session':
            $s = session_by_token(text($in, 't', 64, true));
            return ['session' => session_row($s, false)];

        case 'rsvp':
            post_only($ctx);
            rate_limit($ip, 'rsvp', 20, 3600);
            $s = session_by_token(text($in, 't', 64, true));
            if ($s['status'] !== 'open') {
                fail(409, $s['status'] === 'cancelled' ? 'this session is cancelled' : 'answers for this session are closed');
            }
            $name = text($in, 'name', 80, true);
            $email = email($in);
            $answer = one_of($in, 'answer', ANSWERS);
            $offered = json_decode($s['jobs'], true) ?: [];
            $picked = job_list($in, 'jobs', MAX_JOBS_PICKED);
            foreach ($picked as $j) {
                if (!in_array($j, $offered, true)) {
                    fail(400, 'that job is not offered at this session');
                }
            }
            $mode = one_of($in, 'mode', MODES, 'in_person');
            $note = text($in, 'note', 500);
            $key = text($in, 'key', 64);
            [$cid] = upsert_contact($name, $email, text($in, 'phone', 40), 'rsvp');
            $pdo = db();
            $st = $pdo->prepare('SELECT id, edit_hash FROM rsvps WHERE session_id = ? AND contact_id = ?');
            $st->execute([$s['id'], $cid]);
            $prev = $st->fetch();
            // An answer the host typed in has no key yet; the guest's first answer claims it.
            $claimed = $prev && $prev['edit_hash'] !== '';
            if ($claimed && !hash_equals($prev['edit_hash'], hash('sha256', $key))) {
                // Someone who knows the link and an address must not change another guest's answer.
                fail(409, 'this address already answered from another browser; ask the host to change it');
            }
            $newkey = $claimed ? $key : random_token();
            if ($prev) {
                $pdo->prepare('UPDATE rsvps SET answer = ?, jobs = ?, mode = ?, note = ?, edit_hash = ?, updated = ? WHERE id = ?')
                    ->execute([$answer, json_encode($picked), $mode, $note, hash('sha256', $newkey), now_iso(), $prev['id']]);
            } else {
                or_conflict(fn() => $pdo->prepare('INSERT INTO rsvps (session_id, contact_id, answer, jobs, mode, note, edit_hash, updated)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$s['id'], $cid, $answer, json_encode($picked), $mode, $note, hash('sha256', $newkey), now_iso()]),
                    'an answer for this address was just saved; reload the page and try again');
            }
            return ['ok' => true, 'key' => $newkey];

        case 'crew':
            // Confirmed crew see the first names of other confirmed crew: nothing else, and only with their own key.
            post_only($ctx);
            rate_limit($ip, 'crew', 20, 3600);
            $s = session_by_token(text($in, 't', 64, true));
            return ['crew' => confirmed_first_names($s, email($in), text($in, 'key', 64))];

        case 'ics':
            $s = session_by_token(text($in, 't', 64, true));
            $url = (string) ($ctx['base_url'] ?? '');
            return new Raw(session_ics($s, $url !== '' ? $url . 'rsvp.html?t=' . $s['token'] : ''), 'text/calendar; charset=utf-8', 'session.ics');

        case 'login':
            post_only($ctx);
            if (admin_auth()['mode'] === 'header') {
                fail(403, 'password login is off; sign in through the proxy');
            }
            rate_limit($ip, 'login', 10, 900);
            $hash = (string) (private_config()['admin_password_hash'] ?? '');
            if ($hash === '') {
                fail(503, 'no admin password set; run bin/crewcall.php set-password');
            }
            if (!password_verify(text($in, 'password', 200, true), $hash)) {
                fail(401, 'wrong password');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['cc_admin'] = true;
            $_SESSION['cc_csrf'] = random_token();
            return ['ok' => true, 'csrf' => $_SESSION['cc_csrf']];

        case 'whoami':
            $a = admin_auth();
            $extra = $a['mode'] === 'header' ? ['mode' => 'header', 'sign_out_url' => $a['sign_out_url']] : [];
            return is_admin() ? ['admin' => true, 'csrf' => $_SESSION['cc_csrf'] ?? ''] + $extra : ['admin' => false] + $extra;

        // ------------------------------------------------ admin
        case 'logout':
            $_SESSION = [];
            return ['ok' => true];

        case 'settings':
            return ['signup_open' => setting('signup_open') === '1'];

        case 'set_signup':
            set_setting('signup_open', !empty($in['open']) ? '1' : '0');
            return ['signup_open' => setting('signup_open') === '1'];

        case 'groups':
            return ['groups' => groups_with_counts()];

        case 'group_save':
            $name = text($in, 'name', 60, true);
            or_conflict(function () use ($in, $name) {
                if (isset($in['id'])) {
                    db()->prepare('UPDATE groups SET name = ? WHERE id = ?')->execute([$name, id_field($in, 'id')]);
                } else {
                    db()->prepare('INSERT INTO groups (name) VALUES (?)')->execute([$name]);
                }
            }, 'a group with that name already exists');
            return ['groups' => groups_with_counts()];

        case 'group_delete':
            $id = id_field($in, 'id');
            if ($id === default_group_id()) {
                fail(409, 'the default group stays; rename it instead');
            }
            db()->prepare('DELETE FROM groups WHERE id = ?')->execute([$id]);
            return ['groups' => groups_with_counts()];

        case 'contacts':
            return ['contacts' => contacts_with_groups()];

        case 'contact_save':
            $name = text($in, 'name', 80, true);
            $email = email($in);
            $phone = text($in, 'phone', 40);
            $interests = json_encode(job_list($in, 'interests', 50));
            $mode = one_of($in, 'mode', MODES, 'in_person');
            $pdo = db();
            $id = or_conflict(function () use ($in, $pdo, $name, $email, $phone, $interests, $mode) {
                if (isset($in['id'])) {
                    $id = id_field($in, 'id');
                    $pdo->prepare('UPDATE contacts SET name = ?, email = ?, phone = ?, interests = ?, mode = ?, unsubscribed = ? WHERE id = ?')
                        ->execute([$name, $email, $phone, $interests, $mode, empty($in['unsubscribed']) ? 0 : 1, $id]);
                    return $id;
                }
                $pdo->prepare('INSERT INTO contacts (name, email, phone, interests, mode, source, created) VALUES (?, ?, ?, ?, ?, "admin", ?)')
                    ->execute([$name, $email, $phone, $interests, $mode, now_iso()]);
                return (int) $pdo->lastInsertId();
            }, 'a contact with that email address already exists');
            set_contact_groups($id, is_array($in['group_ids'] ?? null) ? $in['group_ids'] : [default_group_id()]);
            return ['contacts' => contacts_with_groups()];

        case 'contact_delete':
            db()->prepare('DELETE FROM contacts WHERE id = ?')->execute([id_field($in, 'id')]);
            return ['contacts' => contacts_with_groups()];

        case 'emails':
            // Addresses for the host's own mailbox (BCC), by group; unsubscribed contacts left out.
            $gid = id_field($in, 'group_id');
            $st = db()->prepare('SELECT c.name, c.email FROM contacts c JOIN contact_groups cg ON cg.contact_id = c.id
                WHERE cg.group_id = ? AND c.unsubscribed = 0 ORDER BY c.name COLLATE NOCASE');
            $st->execute([$gid]);
            return ['emails' => $st->fetchAll()];

        case 'sessions':
            $rows = db()->query('SELECT * FROM sessions ORDER BY date DESC, id DESC')->fetchAll();
            $out = [];
            foreach ($rows as $r) {
                $out[] = session_row($r, true) + ['summary' => roster_summary($r, session_rsvps((int) $r['id']))];
            }
            return ['sessions' => $out];

        case 'session_save':
            $f = session_fields($in);
            $pdo = db();
            if (isset($in['id'])) {
                $id = id_field($in, 'id');
                session_by_id($id);
                $sets = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($f)));
                $pdo->prepare("UPDATE sessions SET $sets WHERE id = :id")->execute($f + ['id' => $id]);
            } else {
                $cols = array_keys($f);
                $pdo->prepare('INSERT INTO sessions (' . implode(', ', $cols) . ', token, created) VALUES (:'
                    . implode(', :', $cols) . ', :token, :created)')
                    ->execute($f + ['token' => random_token(), 'created' => now_iso()]);
                $id = (int) $pdo->lastInsertId();
            }
            return session_detail($id);

        case 'session_delete':
            db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([id_field($in, 'id')]);
            return ['ok' => true];

        case 'session_detail':
            return session_detail(id_field($in, 'id'));

        case 'assign':
            $rid = id_field($in, 'rsvp_id');
            $job = text($in, 'job', 64);
            if ($job !== '' && !isset(jobs()[$job])) {
                fail(400, 'unknown job');
            }
            $st = db()->prepare('SELECT session_id FROM rsvps WHERE id = ?');
            $st->execute([$rid]);
            $sid = (int) ($st->fetchColumn() ?: fail(404, 'no such answer'));
            db()->prepare('UPDATE rsvps SET assigned_job = ? WHERE id = ?')->execute([$job, $rid]);
            return session_detail($sid);

        case 'rsvp_admin':
            // The host records an answer given by phone or in person.
            $sid = id_field($in, 'session_id');
            $cid = id_field($in, 'contact_id');
            session_by_id($sid);
            $answer = one_of($in, 'answer', ANSWERS);
            $mode = one_of($in, 'mode', MODES, 'in_person');
            db()->prepare('INSERT INTO rsvps (session_id, contact_id, answer, mode, updated) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT(session_id, contact_id) DO UPDATE SET answer = excluded.answer, mode = excluded.mode, updated = excluded.updated')
                ->execute([$sid, $cid, $answer, $mode, now_iso()]);
            return session_detail($sid);

        case 'rsvp_delete':
            $rid = id_field($in, 'rsvp_id');
            $st = db()->prepare('SELECT session_id FROM rsvps WHERE id = ?');
            $st->execute([$rid]);
            $sid = (int) ($st->fetchColumn() ?: fail(404, 'no such answer'));
            db()->prepare('DELETE FROM rsvps WHERE id = ?')->execute([$rid]);
            return session_detail($sid);

        case 'roster_csv':
            $s = session_by_id(id_field($in, 'id'));
            $jobs = jobs();
            $label = fn($id) => $jobs[$id]['label'] ?? $id;
            $rows = array_map(fn($r) => [$r['name'], $r['email'], $r['phone'], $r['answer'], $r['mode'],
                implode('; ', array_map($label, $r['jobs'])), $r['assigned_job'] !== '' ? $label($r['assigned_job']) : '', $r['note']],
                session_rsvps((int) $s['id']));
            return new Raw(csv(['Name', 'Email', 'Phone', 'Answer', 'Where', 'Wants', 'Assigned', 'Note'], $rows),
                'text/csv; charset=utf-8', 'session-' . ($s['number'] !== '' ? $s['number'] : $s['id']) . '.csv');
    }
    fail(404, 'unknown action');
}

function post_only(array $ctx): void
{
    if (($ctx['method'] ?? 'GET') !== 'POST') {
        fail(405, 'use POST');
    }
}

// First names of everyone who answered yes, for a guest who proves their own yes answer (address plus edit key).
function confirmed_first_names(array $session, string $email, string $key): array
{
    $st = db()->prepare('SELECT r.contact_id, r.answer, r.edit_hash FROM rsvps r JOIN contacts c ON c.id = r.contact_id
        WHERE r.session_id = ? AND c.email = ?');
    $st->execute([$session['id'], $email]);
    $mine = $st->fetch();
    // One answer for every failure, so it does not tell a guesser which part was wrong.
    if (!$mine || $key === '' || $mine['edit_hash'] === '' || !hash_equals($mine['edit_hash'], hash('sha256', $key))
        || $mine['answer'] !== 'yes') {
        fail(403, 'the crew list is shown to confirmed crew only');
    }
    $st = db()->prepare('SELECT r.contact_id, c.name FROM rsvps r JOIN contacts c ON c.id = r.contact_id
        WHERE r.session_id = ? AND r.answer = ?');
    $st->execute([$session['id'], 'yes']);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $first = preg_split('/\s+/u', trim((string) $row['name']))[0] ?? '';
        if ($first !== '') {
            $out[] = ['first_name' => $first, 'you' => (int) $row['contact_id'] === (int) $mine['contact_id']];
        }
    }
    usort($out, fn($a, $b) => strcasecmp($a['first_name'], $b['first_name']) ?: ($b['you'] <=> $a['you']));
    return $out;
}

function public_config(): array
{
    $c = layout_config();
    $jobs = array_values(array_map(fn($j) => [
        'id' => (string) $j['id'], 'label' => (string) $j['label'], 'sheet' => (string) ($j['sheet'] ?? ''),
        'needs_vpn' => !empty($j['needs_vpn']), 'remote_ok' => !empty($j['remote_ok']) || !empty($j['needs_vpn']),
        'required' => !empty($j['required']),
    ], jobs()));
    return ['name' => (string) ($c['name'] ?? 'Operating sessions'), 'jobs' => $jobs, 'texts' => $c['texts'] ?? [],
        'remote_admin_url' => (string) ($c['remote_admin_url'] ?? '')];
}

function groups_with_counts(): array
{
    $rows = db()->query('SELECT g.id, g.name, g.is_default, COUNT(cg.contact_id) AS members FROM groups g
        LEFT JOIN contact_groups cg ON cg.group_id = g.id GROUP BY g.id ORDER BY g.is_default DESC, g.name COLLATE NOCASE')->fetchAll();
    return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'is_default' => (bool) $r['is_default'],
        'members' => (int) $r['members']], $rows);
}

function session_detail(int $id): array
{
    $s = session_by_id($id);
    $rsvps = session_rsvps($id);
    return ['session' => session_row($s, true), 'rsvps' => $rsvps, 'summary' => roster_summary($s, $rsvps)];
}
