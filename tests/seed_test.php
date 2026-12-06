<?php
// Crew Call seed tests: php tests/seed_test.php   (uses a fresh temporary data folder and the sample config)
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/crewcall-seed-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
putenv("CREWCALL_DATA=$dir");
putenv('CREWCALL_LAYOUT=' . dirname(__DIR__) . '/public/config.json');
require dirname(__DIR__) . '/lib/crewcall.php';

$fails = 0;
function ok(bool $cond, string $what): void
{
    global $fails;
    if (!$cond) {
        $fails++;
        echo "FAIL: $what\n";
    }
}
$count = fn(string $t) => (int) CrewCall\db()->query("SELECT COUNT(*) FROM $t")->fetchColumn();

// An existing contact is left alone.
CrewCall\upsert_contact('Existing Person', 'demo.operator1@example.com', '', 'admin');
$first = CrewCall\seed_demo();
ok($first['sessions'] === 3 && $first['groups'] === 1 && $first['contacts'] === 7, 'first run adds the demo rows');
ok($first['answers'] >= 10, 'first run adds answers');
$tables = ['sessions', 'groups', 'contacts', 'contact_groups', 'rsvps'];
$before = array_map($count, $tables);
$second = CrewCall\seed_demo();
ok(array_sum($second) === 0, 'second run adds nothing');
ok(array_map($count, $tables) === $before, 'row counts unchanged by second run');
$name = CrewCall\db()->query('SELECT name FROM contacts WHERE email = "demo.operator1@example.com"')->fetchColumn();
ok($name === 'Existing Person', 'existing contact not overwritten');
ok((int) CrewCall\db()->query('SELECT COUNT(*) FROM contacts WHERE email NOT LIKE "%@example.com"')->fetchColumn() === 0, 'only example.com addresses');
ok((int) CrewCall\db()->query('SELECT COUNT(*) FROM contacts WHERE phone != ""')->fetchColumn() === 0, 'no phone numbers');
ok((int) CrewCall\db()->query('SELECT COUNT(*) FROM sessions WHERE date <= date("now")')->fetchColumn() === 0, 'sessions are upcoming');
$answers = CrewCall\db()->query('SELECT DISTINCT answer FROM rsvps ORDER BY answer')->fetchAll(PDO::FETCH_COLUMN);
ok($answers === ['maybe', 'no', 'yes'], 'yes, no and maybe all present');

$fails = (int) $GLOBALS['fails']; // ok() counts through `global`, which static analysis does not follow
echo $fails === 0 ? "seed tests passed\n" : "$fails seed test(s) failed\n";
exit($fails === 0 ? 0 : 1);
