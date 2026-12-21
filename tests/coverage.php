<?php
declare(strict_types=1);

$report = simplexml_load_file($argv[1], options: LIBXML_NONET);
if (!$report || (int) $report['lines-valid'] === 0) {
    throw new RuntimeException('Missing line coverage for the plugin');
}
$covered = (int) $report['lines-covered'];
$total = (int) $report['lines-valid'];
printf("Line coverage: %.2f%% (%d/%d)\n", 100 * $covered / $total, $covered, $total);
if ($covered * 100 < 85 * $total) {
    throw new RuntimeException('Plugin line coverage is below 85%');
}
