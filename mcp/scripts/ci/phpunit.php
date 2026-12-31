<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Scripts\Ci\PhpunitCoverage;
use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use OCA\Mcp\Scripts\Ci\PhpunitIntegrationApps;
use OCA\Mcp\Scripts\Ci\PhpunitMatrix;
use OCA\Mcp\Scripts\Ci\PhpunitProfiles;

require_once __DIR__ . '/PhpunitCoverage.php';
require_once __DIR__ . '/PhpunitIntegration.php';
require_once __DIR__ . '/PhpunitIntegrationApps.php';
require_once __DIR__ . '/PhpunitMatrix.php';
require_once __DIR__ . '/PhpunitProfiles.php';

// Usage (unit): phpunit.php prepare|verify|run|run-group <report-directory> [sharded|profile|group]
// Usage (matrix): phpunit.php verify-unit-matrix|verify-integration-matrix <download-directory>
//                 phpunit.php integration-filter <shard-count> <shard-number>
//                 phpunit.php integration-apps <shard-count> <shard-number or 0> [phpunit-arguments]
try {
	$app = dirname(__DIR__, 2);
	$work = $argv[2] ?? throw new RuntimeException('A report directory or integration shard count is required');
	switch ($argv[1] ?? '') {
		case 'prepare':
			if (!is_dir($work) && !mkdir($work, 0777, true)) { throw new RuntimeException('Cannot create report directory'); }
			PhpunitProfiles::configure($app, $work);
			$status = PhpunitProfiles::execute([PHP_BINARY, '-d', 'opcache.enable_cli=1', $app . '/vendor/bin/phpunit',
				'-c', $app . '/phpunit.xml', '--list-tests-xml', $work . '/inventory.xml']);
			if ($status !== 0) { exit($status); }
			PhpunitCoverage::prepare($work, PhpunitProfiles::filters(sharded: ($argv[3] ?? '') === 'sharded'));
			break;
		case 'run':
			exit(PhpunitProfiles::run($app, $work, $argv[3] ?? ''));
		case 'run-group':
			exit(PhpunitProfiles::runGroup($app, $work, $argv[3] ?? ''));
		case 'verify':
			PhpunitCoverage::verify($work);
			break;
		case 'verify-unit-matrix':
			PhpunitMatrix::verifyUnit($work);
			break;
		case 'verify-integration-matrix':
			PhpunitMatrix::verifyIntegration($work);
			break;
		case 'integration-filter':
			$filters = PhpunitIntegration::filters((int)$work);
			echo $filters[$argv[3] ?? ''] ?? throw new RuntimeException('Unknown integration shard');
			break;
		case 'integration-apps':
			echo implode("\n", PhpunitIntegrationApps::required($app . '/tests/Integration', (int)$work, $argv[3] ?? '0', $argv[4] ?? '')), "\n";
			break;
		default:
			throw new RuntimeException('Unknown PHPUnit CI command');
	}
} catch (Throwable $error) {
	fwrite(STDERR, $error->getMessage() . "\n");
	exit(1);
}
