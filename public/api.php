<?php
// Crew Call front controller: the only PHP in the public folder. Code and data live outside the docroot:
// CREWCALL_HOME names the app folder (its lib/), CREWCALL_DATA the private data folder.
declare(strict_types=1);

$home = getenv('CREWCALL_HOME') ?: dirname(__DIR__);
require_once $home . '/lib/api.php';

use CrewCall\Fail;
use CrewCall\Raw;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('crewcall');
session_set_cookie_params(['lifetime' => 0, 'path' => dirname($_SERVER['SCRIPT_NAME']) . '/', 'secure' => $https,
    'httponly' => true, 'samesite' => 'Strict']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['a'] ?? '');
try {
    if ($method === 'POST') {
        $raw = file_get_contents('php://input', false, null, 0, CrewCall\MAX_BODY + 1);
        if (strlen((string) $raw) > CrewCall\MAX_BODY) {
            CrewCall\fail(413, 'too much data');
        }
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
            CrewCall\fail(415, 'send JSON');
        }
        $in = json_decode((string) $raw, true);
        if (!is_array($in)) {
            CrewCall\fail(400, 'bad JSON');
        }
    } else {
        $in = $_GET;
    }
    if (isset($_COOKIE['crewcall']) || in_array($action, ['login', 'whoami'], true)) {
        if (!CrewCall\start_session()) {
            CrewCall\fail(500, 'the login session cannot be saved; check the data folder');
        }
    }
    $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $out = CrewCall\handle($action, $in, ['method' => $method, 'ip' => $ip, 'base_url' => $base,
        'csrf' => $_SERVER['HTTP_X_CSRF'] ?? '']);
    if ($out instanceof Raw) {
        header('Content-Type: ' . $out->type);
        if ($out->filename !== '') {
            header('Content-Disposition: attachment; filename="' . $out->filename . '"');
        }
        echo $out->body;
    } else {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
} catch (Fail $e) {
    http_response_code($e->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('crew-call: ' . $e);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'server error']);
}
