<?php
// Crew Call: the people side of an operating session. Library used by public/api.php and bin/crewcall.php.
declare(strict_types=1);

namespace CrewCall;

use PDO;

const SCHEMA_VERSION = 1;
const MAX_BODY = 16384;
const ANSWERS = ['yes', 'maybe', 'no'];
const MODES = ['in_person', 'remote'];
const STATUSES = ['draft', 'open', 'closed', 'cancelled'];
const MAX_JOBS_PICKED = 2;

final class Fail extends \RuntimeException
{
    public int $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

function fail(int $status, string $message): never
{
    throw new Fail($status, $message);
}

// ---------------------------------------------------------------- paths and config

function app_root(): string
{
    return dirname(__DIR__);
}

// Private data: the database and the private config. Outside the docroot; never in git.
function data_dir(): string
{
    $dir = getenv('CREWCALL_DATA') ?: app_root() . '/data';
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        fail(500, 'no data folder');
    }
    return $dir;
}

// Private settings (admin password hash). PHP file returning an array.
function private_config(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg === null || $reload) {
        $file = data_dir() . '/config.php';
        $cfg = is_file($file) ? require $file : [];
    }
    return $cfg;
}

function save_private_config(array $cfg): void
{
    $file = data_dir() . '/config.php';
    file_put_contents($file, "<?php\nreturn " . var_export($cfg, true) . ";\n", LOCK_EX);
    chmod($file, 0600);
    private_config(true);
}

// Public layout config: name, jobs, texts. The overlay replaces public/config.json.
function layout_config(?string $file = null): array
{
    static $cfg = [];
    $file ??= getenv('CREWCALL_LAYOUT') ?: app_root() . '/public/config.json';
    if (!isset($cfg[$file])) {
        $raw = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($raw)) {
            fail(500, 'the layout config is missing or not JSON');
        }
        $cfg[$file] = $raw;
    }
    return $cfg[$file];
}

function jobs(): array
{
    $out = [];
    foreach (layout_config()['jobs'] ?? [] as $job) {
        if (isset($job['id'], $job['label'])) {
            $out[(string) $job['id']] = $job;
        }
    }
    return $out;
}

// ---------------------------------------------------------------- database

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . data_dir() . '/crewcall.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        migrate($pdo);
    }
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS groups (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE COLLATE NOCASE, is_default INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS contacts (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE COLLATE NOCASE,
        phone TEXT NOT NULL DEFAULT "", interests TEXT NOT NULL DEFAULT "[]", mode TEXT NOT NULL DEFAULT "in_person",
        source TEXT NOT NULL, created TEXT NOT NULL, unsubscribed INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS contact_groups (
        contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
        group_id INTEGER NOT NULL REFERENCES groups(id) ON DELETE CASCADE,
        PRIMARY KEY (contact_id, group_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sessions (
        id INTEGER PRIMARY KEY, number TEXT NOT NULL DEFAULT "", title TEXT NOT NULL, date TEXT NOT NULL,
        doors TEXT NOT NULL DEFAULT "", briefing TEXT NOT NULL DEFAULT "", trains TEXT NOT NULL DEFAULT "", end_time TEXT NOT NULL DEFAULT "",
        capacity INTEGER NOT NULL DEFAULT 0, min_crew INTEGER NOT NULL DEFAULT 0, jobs TEXT NOT NULL DEFAULT "[]",
        story TEXT NOT NULL DEFAULT "", status TEXT NOT NULL DEFAULT "draft", token TEXT NOT NULL UNIQUE, created TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS rsvps (
        id INTEGER PRIMARY KEY, session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
        contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
        answer TEXT NOT NULL, jobs TEXT NOT NULL DEFAULT "[]", mode TEXT NOT NULL DEFAULT "in_person",
        note TEXT NOT NULL DEFAULT "", assigned_job TEXT NOT NULL DEFAULT "", edit_hash TEXT NOT NULL DEFAULT "",
        updated TEXT NOT NULL, UNIQUE (session_id, contact_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS hits (ip TEXT NOT NULL, bucket TEXT NOT NULL, at INTEGER NOT NULL)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS hits_ip ON hits (ip, bucket, at)');
    $pdo->exec('INSERT OR IGNORE INTO settings (key, value) VALUES ("schema", "' . SCHEMA_VERSION . '"), ("signup_open", "0")');
    $default = (string) (layout_config()['default_group'] ?? 'Public');
    $has = (int) $pdo->query('SELECT COUNT(*) FROM groups WHERE is_default = 1')->fetchColumn();
    if ($has === 0) {
        $st = $pdo->prepare('INSERT INTO groups (name, is_default) VALUES (?, 1)
            ON CONFLICT(name) DO UPDATE SET is_default = 1');
        $st->execute([$default]);
    }
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function setting(string $key): string
{
    $st = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $st->execute([$key]);
    return (string) ($st->fetchColumn() ?: '');
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

function random_token(int $bytes = 18): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

// ---------------------------------------------------------------- input checks

function text(array $in, string $key, int $max, bool $required = false): string
{
    $v = $in[$key] ?? '';
    if (!is_string($v) && !is_int($v)) {
        fail(400, "$key must be text");
    }
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v) ?? '');
    if ($required && $v === '') {
        fail(400, "$key is required");
    }
    if (mb_strlen($v) > $max) {
        fail(400, "$key is too long (at most $max characters)");
    }
    return $v;
}

function email(array $in, string $key = 'email'): string
{
    $v = strtolower(text($in, $key, 254, true));
    if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
        fail(400, 'that email address does not look right');
    }
    return $v;
}

function one_of(array $in, string $key, array $allowed, ?string $default = null): string
{
    $v = $in[$key] ?? $default;
    if (!is_string($v) || !in_array($v, $allowed, true)) {
        fail(400, "$key must be one of: " . implode(', ', $allowed));
    }
    return $v;
}

function int_in(array $in, string $key, int $min, int $max): int
{
    $v = $in[$key] ?? 0;
    if ($v === '' || !isset($in[$key])) {
        return 0;
    }
    if (!is_numeric($v) || (int) $v != $v || (int) $v < $min || (int) $v > $max) {
        fail(400, "$key must be a whole number from $min to $max");
    }
    return (int) $v;
}

function date_field(array $in, string $key, bool $required): string
{
    $v = text($in, $key, 10, $required);
    if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        fail(400, "$key must be YYYY-MM-DD");
    }
    if ($v !== '' && !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
        fail(400, "$key is not a real date");
    }
    return $v;
}

function time_field(array $in, string $key): string
{
    $v = text($in, $key, 5);
    if ($v !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
        fail(400, "$key must be HH:MM (24 hour)");
    }
    return $v;
}

// A list of job ids, each known to the layout config.
function job_list(array $in, string $key, int $max): array
{
    $v = $in[$key] ?? [];
    if (!is_array($v)) {
        fail(400, "$key must be a list");
    }
    $known = jobs();
    $out = [];
    foreach ($v as $id) {
        if (!is_string($id) || !isset($known[$id])) {
            fail(400, "unknown job in $key");
        }
        if (!in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    if (count($out) > $max) {
        fail(400, "pick at most $max in $key");
    }
    return $out;
}

function id_field(array $in, string $key): int
{
    $v = $in[$key] ?? null;
    if (!is_numeric($v) || (int) $v < 1 || (int) $v != $v) {
        fail(400, "$key must be an id");
    }
    return (int) $v;
}

// ---------------------------------------------------------------- rate limits

function rate_limit(string $ip, string $bucket, int $max, int $window_s): void
{
    $now = time();
    $pdo = db();
    $pdo->prepare('DELETE FROM hits WHERE at < ?')->execute([$now - 86400]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM hits WHERE ip = ? AND bucket = ? AND at >= ?');
    $st->execute([$ip, $bucket, $now - $window_s]);
    if ((int) $st->fetchColumn() >= $max) {
        fail(429, 'too many tries; wait a while and try again');
    }
    $pdo->prepare('INSERT INTO hits (ip, bucket, at) VALUES (?, ?, ?)')->execute([$ip, $bucket, $now]);
}

// ---------------------------------------------------------------- contacts and groups

function default_group_id(): int
{
    return (int) db()->query('SELECT id FROM groups WHERE is_default = 1 LIMIT 1')->fetchColumn();
}

// Find a contact by email or add one. Returns [id, created].
function upsert_contact(string $name, string $email, string $phone, string $source): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT id, phone FROM contacts WHERE email = ?');
    $st->execute([$email]);
    $row = $st->fetch();
    if ($row) {
        if ($phone !== '' && $row['phone'] === '') {
            $pdo->prepare('UPDATE contacts SET phone = ? WHERE id = ?')->execute([$phone, $row['id']]);
        }
        return [(int) $row['id'], false];
    }
    $pdo->prepare('INSERT INTO contacts (name, email, phone, source, created) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, $email, $phone, $source, now_iso()]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT OR IGNORE INTO contact_groups (contact_id, group_id) VALUES (?, ?)')->execute([$id, default_group_id()]);
    return [$id, true];
}

function set_contact_groups(int $contact_id, array $group_ids): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM contact_groups WHERE contact_id = ?')->execute([$contact_id]);
    $ins = $pdo->prepare('INSERT OR IGNORE INTO contact_groups (contact_id, group_id) SELECT ?, id FROM groups WHERE id = ?');
    foreach ($group_ids as $gid) {
        if (!is_numeric($gid)) {
            fail(400, 'groups must be ids');
        }
        $ins->execute([$contact_id, (int) $gid]);
    }
}

function contacts_with_groups(): array
{
    $rows = db()->query('SELECT c.*, COALESCE(GROUP_CONCAT(cg.group_id), "") AS group_ids FROM contacts c
        LEFT JOIN contact_groups cg ON cg.contact_id = c.id GROUP BY c.id ORDER BY c.name COLLATE NOCASE')->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['unsubscribed'] = (int) $r['unsubscribed'];
        $r['interests'] = json_decode($r['interests'], true) ?: [];
        $r['group_ids'] = $r['group_ids'] === '' ? [] : array_map('intval', explode(',', $r['group_ids']));
    }
    return $rows;
}

// ---------------------------------------------------------------- sessions

function session_fields(array $in): array
{
    $offered = job_list($in, 'jobs', 100);
    return [
        'number' => text($in, 'number', 20),
        'title' => text($in, 'title', 120, true),
        'date' => date_field($in, 'date', true),
        'doors' => time_field($in, 'doors'),
        'briefing' => time_field($in, 'briefing'),
        'trains' => time_field($in, 'trains'),
        'end_time' => time_field($in, 'end_time'),
        'capacity' => int_in($in, 'capacity', 0, 500),
        'min_crew' => int_in($in, 'min_crew', 0, 500),
        'jobs' => json_encode($offered),
        'story' => text($in, 'story', 8000),
        'status' => one_of($in, 'status', STATUSES, 'draft'),
    ];
}

function session_row(array $r, bool $admin): array
{
    $out = [
        'number' => $r['number'], 'title' => $r['title'], 'date' => $r['date'], 'doors' => $r['doors'],
        'briefing' => $r['briefing'], 'trains' => $r['trains'], 'end_time' => $r['end_time'],
        'jobs' => json_decode($r['jobs'], true) ?: [], 'story' => $r['story'], 'status' => $r['status'],
    ];
    if ($admin) {
        $out += ['id' => (int) $r['id'], 'capacity' => (int) $r['capacity'], 'min_crew' => (int) $r['min_crew'],
            'token' => $r['token'], 'created' => $r['created']];
    }
    return $out;
}

function session_by_token(string $token): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) {
        fail(404, 'no session at this link');
    }
    $st = db()->prepare('SELECT * FROM sessions WHERE token = ?');
    $st->execute([$token]);
    $row = $st->fetch();
    if (!$row || $row['status'] === 'draft') {
        fail(404, 'no session at this link');
    }
    return $row;
}

function session_by_id(int $id): array
{
    $st = db()->prepare('SELECT * FROM sessions WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: fail(404, 'no such session');
}

// Counts for the roster: yes answers, remote yes, assigned jobs, and required jobs still open.
function roster_summary(array $session, array $rsvps): array
{
    $yes = array_values(array_filter($rsvps, fn($r) => $r['answer'] === 'yes'));
    $assigned = array_values(array_filter(array_map(fn($r) => $r['assigned_job'], $yes)));
    $offered = json_decode($session['jobs'], true) ?: [];
    $open_required = [];
    foreach (jobs() as $id => $job) {
        if (!empty($job['required']) && in_array($id, $offered, true) && !in_array($id, $assigned, true)) {
            $open_required[] = $id;
        }
    }
    $count = fn($a) => count(array_filter($rsvps, fn($r) => $r['answer'] === $a));
    return [
        'yes' => count($yes), 'maybe' => $count('maybe'), 'no' => $count('no'),
        'remote' => count(array_filter($yes, fn($r) => $r['mode'] === 'remote')),
        'min_crew' => (int) $session['min_crew'], 'capacity' => (int) $session['capacity'],
        'enough_crew' => count($yes) >= (int) $session['min_crew'],
        'open_required_jobs' => $open_required,
    ];
}

function session_rsvps(int $session_id): array
{
    $st = db()->prepare('SELECT r.id, r.answer, r.jobs, r.mode, r.note, r.assigned_job, r.updated,
        c.id AS contact_id, c.name, c.email, c.phone
        FROM rsvps r JOIN contacts c ON c.id = r.contact_id WHERE r.session_id = ?
        ORDER BY CASE r.answer WHEN "yes" THEN 0 WHEN "maybe" THEN 1 ELSE 2 END, c.name COLLATE NOCASE');
    $st->execute([$session_id]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['contact_id'] = (int) $r['contact_id'];
        $r['jobs'] = json_decode($r['jobs'], true) ?: [];
    }
    return $rows;
}

// ---------------------------------------------------------------- calendar and CSV

function ics_escape(string $s): string
{
    return str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $s);
}

// One VEVENT in UTC, from the doors time (or trains, or noon) to the end time (or three hours later).
function session_ics(array $s, string $url = ''): string
{
    $tz = new \DateTimeZone((string) (layout_config()['timezone'] ?? 'UTC'));
    $start_t = $s['doors'] ?: ($s['trains'] ?: '12:00');
    $start = new \DateTimeImmutable($s['date'] . ' ' . $start_t, $tz);
    $end = $s['end_time'] !== ''
        ? new \DateTimeImmutable($s['date'] . ' ' . $s['end_time'], $tz)
        : $start->modify('+3 hours');
    if ($end <= $start) {
        $end = $end->modify('+1 day');
    }
    $utc = new \DateTimeZone('UTC');
    $fmt = fn(\DateTimeImmutable $d) => $d->setTimezone($utc)->format('Ymd\THis\Z');
    $name = (string) (layout_config()['name'] ?? 'Operating session');
    $summary = trim($s['title'] . ($s['number'] !== '' ? ' #' . $s['number'] : ''));
    $desc = $name . ($url !== '' ? "\n" . $url : '');
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Crew Call//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:session-' . hash('sha256', $s['token']) . '@crew-call',
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $fmt($start),
        'DTEND:' . $fmt($end),
        'SUMMARY:' . ics_escape($summary),
        'DESCRIPTION:' . ics_escape($desc),
        'STATUS:' . ($s['status'] === 'cancelled' ? 'CANCELLED' : 'CONFIRMED'),
        'END:VEVENT', 'END:VCALENDAR',
    ];
    return implode("\r\n", array_map('CrewCall\ics_fold', $lines)) . "\r\n";
}

function ics_fold(string $line): string
{
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 1 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
    }
    return $out . $line;
}

// CSV cells that start with = + - @ are quoted with a leading apostrophe so a spreadsheet does not run them.
function csv_cell(string $v): string
{
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
        $v = "'" . $v;
    }
    return '"' . str_replace('"', '""', $v) . '"';
}

function csv(array $header, array $rows): string
{
    $lines = [implode(',', array_map('CrewCall\csv_cell', $header))];
    foreach ($rows as $row) {
        $lines[] = implode(',', array_map(fn($v) => csv_cell((string) $v), $row));
    }
    return implode("\r\n", $lines) . "\r\n";
}
