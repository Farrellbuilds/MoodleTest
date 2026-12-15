<?php

declare(strict_types=1);

/**
 * Writes a large, messy enrolments CSV to stdout, for the performance check.
 * The same row count and seed always give the same file, so results can be repeated.
 *
 * Usage: php scripts/generate-csv.php [rows=200000] [seed=1] > var/large.csv
 *
 * About 1 row in 10 has a problem, picked at random:
 * invalid email, missing field, bad date, ends before start, an exact duplicate,
 * a role conflict with an earlier row, or a blank line before the row. Some valid rows have
 * upper-case or padded emails and course codes, quoted commas, or non-ASCII names.
 */

$rows = (int) ($argv[1] ?? 200_000);
$seed = (int) ($argv[2] ?? 1);

if ($rows < 1) {
    fwrite(STDERR, "Usage: php scripts/generate-csv.php [rows=200000] [seed=1]\n");
    exit(1);
}

mt_srand($seed);

$courses = [];
foreach (['MATH', 'CS', 'PHY', 'BIO', 'ENG', 'HIST', 'CHEM', 'ART'] as $subject) {
    foreach ([101, 150, 200, 210, 310] as $number) {
        $courses[] = $subject . $number;
    }
}

$firstNames = ['Jane', 'John', 'Mei', 'Linh', 'Omar', 'Aroha', 'Wiremu', 'Priya', 'Sofia', 'Minh', 'Māia', 'Zoë'];
$lastNames = ['Doe', 'Smith', 'Tran', "O'Brien", 'Patel', 'Garcia', 'Kowalski', 'Nakamura', 'Ngāti', 'Müller'];
$roles = ['student', 'student', 'student', 'student', 'teacher', 'assistant'];
$statuses = ['active', 'active', 'active', 'suspended'];

$out = fopen('php://stdout', 'w');
fputcsv($out, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at', 'notes'], escape: '');

/** @var list<list<string>> the last few rows, for duplicates and role conflicts */
$recent = [];

for ($i = 1; $i <= $rows; $i++) {
    $day = mt_rand(1, 28);
    $row = [
        "user$i@example.com",
        $firstNames[mt_rand(0, count($firstNames) - 1)],
        $lastNames[mt_rand(0, count($lastNames) - 1)],
        $courses[mt_rand(0, count($courses) - 1)],
        $roles[mt_rand(0, count($roles) - 1)],
        sprintf('2026-03-%02dT09:00:00', $day),
        sprintf('2026-11-%02dT17:00:00', $day),
        $statuses[mt_rand(0, count($statuses) - 1)],
        sprintf('2026-02-%02dT08:%02d:00', $day, mt_rand(0, 59)),
        '',
    ];

    $mess = mt_rand(1, 1000);

    if ($mess <= 100 && $recent !== []) {
        $earlier = $recent[mt_rand(0, count($recent) - 1)];

        $row = match (true) {
            $mess <= 15 => array_replace($row, [0 => str_replace('@example.com', '@@example.com', $row[0])]),
            $mess <= 30 => array_replace($row, [2 => '']),
            $mess <= 45 => array_replace($row, [5 => '2026-02-30T09:00:00']),
            $mess <= 60 => array_replace($row, [6 => '2026-01-01T09:00:00']),
            $mess <= 75 => $earlier,
            $mess <= 90 => array_replace($earlier, [4 => $earlier[4] === 'teacher' ? 'student' : 'teacher']),
            default => $row,
        };

        if ($mess > 90) {
            // A blank line before a normal row: ignored, and it does not count as a row.
            fwrite($out, "\n");
        }
    } elseif ($mess <= 130) {
        $row[0] = mt_rand(0, 1) === 0 ? strtoupper($row[0]) : "  $row[0] ";
        $row[3] = strtolower($row[3]);
    } elseif ($mess <= 140) {
        $row[9] = 'moved from "old" course, see ticket ' . mt_rand(1000, 9999);
    }

    fputcsv($out, $row, escape: '');

    $recent[] = $row;
    if (count($recent) > 50) {
        array_shift($recent);
    }
}
