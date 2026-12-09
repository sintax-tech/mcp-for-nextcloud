<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Unit\Modules\Files\Office\ProcessMemory;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;

// With "metadata" this probes the input size check before fetching bytes. Otherwise it runs a full workbook edit.
// The worker prints RSS growth, absolute peak and result. Both RSS figures include native allocations.
$metadata = ($argv[3] ?? '') === 'metadata';
require ($metadata ? dirname(__DIR__, 6) . '/vendor/autoload.php' : dirname(__DIR__, 5) . '/bootstrap.php');

$before = ProcessMemory::peak();
try {
	if ($metadata) {
		XlsxWorkbookEdit::assertPackageSize((int)filesize($argv[1]));
	} else {
		$bytes = (string)file_get_contents($argv[1]);
		$before = ProcessMemory::peak();
		$temp = new class implements \OCP\ITempManager {
			public function getTemporaryFile(string $postFix = ''): string|false {
				return tempnam(sys_get_temp_dir(), 'rss');
			}
			public function getTemporaryFolder(string $postFix = ''): string|false {
				return false;
			}
			public function clean() {
			}
			public function cleanOld() {
			}
			public function getTempBaseDir() {
				return sys_get_temp_dir();
			}
		};
		$edit = new XlsxWorkbookEdit(new \OCA\Mcp\Modules\Files\Office\OfficePackages($temp));
		$edit->apply($bytes, 'Plan', \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::parse(isset($argv[2]) ? json_decode($argv[2], true) : ['B2' => 'x', 'A1' => 1]), true);
	}
	$result = 'ok';
} catch (\Throwable $error) {
	$result = $error->getMessage();
}
$peak = ProcessMemory::peak();
echo ($peak - $before), ' ', $peak, ' ', $result, "\n";
