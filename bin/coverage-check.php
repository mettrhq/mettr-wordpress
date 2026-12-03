<?php

declare(strict_types=1);

// Fails unless every statement of the clover report is covered: PHPUnit
// has no minimum of its own. Usage: php bin/coverage-check.php clover.xml

$report = simplexml_load_file($argv[1] ?? 'clover.xml');

if (false === $report) {
    fwrite(STDERR, "No clover report.\n");
    exit(1);
}

$metrics = $report->project->metrics;
$total = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];

if (0 === $total || $covered < $total) {
    fwrite(STDERR, sprintf("Coverage %d of %d statements: 100%% is required.\n", $covered, $total));
    exit(1);
}

echo "Coverage 100% ({$total} statements).\n";
