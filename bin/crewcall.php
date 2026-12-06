<?php
// Crew Call command line: php bin/crewcall.php set-password   (reads the new password from stdin)
//                         php bin/crewcall.php init           (creates the database)
//                         php bin/crewcall.php seed           (adds fake demo sessions, contacts and answers; safe to repeat)
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/crewcall.php';

$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'set-password':
        fwrite(STDERR, "New admin password (at least 10 characters), then Enter: ");
        $pw = rtrim((string) fgets(STDIN), "\r\n");
        if (strlen($pw) < 10) {
            fwrite(STDERR, "Too short.\n");
            exit(1);
        }
        $cfg = CrewCall\private_config();
        $cfg['admin_password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        CrewCall\save_private_config($cfg);
        fwrite(STDERR, "Saved in " . CrewCall\data_dir() . "/config.php\n");
        break;
    case 'init':
        CrewCall\db();
        fwrite(STDERR, "Database ready in " . CrewCall\data_dir() . "\n");
        break;
    case 'seed':
        $n = CrewCall\seed_demo();
        fwrite(STDERR, sprintf("Added %d sessions, %d groups, %d contacts, %d answers.\n", $n['sessions'], $n['groups'], $n['contacts'], $n['answers']));
        break;
    default:
        fwrite(STDERR, "usage: php bin/crewcall.php set-password | init | seed\n");
        exit(2);
}
