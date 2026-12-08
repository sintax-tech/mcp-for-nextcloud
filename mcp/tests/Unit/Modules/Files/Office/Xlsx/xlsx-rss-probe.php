<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Child process of XlsxSheetSizeTest: edits the workbook named by argv[1] (the cells of argv[2], JSON, or B2 and A1) and prints the resident set size it took, in
// bytes, then "ok" or the refusal. Run apart so libxml memory, which memory_limit does not see, is measured alone.
require __DIR__ . '/../../../../../bootstrap.php';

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
$rss = static fn (): int => PHP_OS_FAMILY === 'Darwin' ? getrusage()['ru_maxrss'] : getrusage()['ru_maxrss'] * 1024;
$bytes = (string)file_get_contents($argv[1]);
$before = $rss();
$edit = new \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit(new \OCA\Mcp\Modules\Files\Office\OfficePackages($temp));
try {
	$edit->apply($bytes, 'Plan', \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::parse(isset($argv[2]) ? json_decode($argv[2], true) : ['B2' => 'x', 'A1' => 1]), true);
	$result = 'ok';
} catch (\Throwable $error) {
	$result = $error->getMessage();
}
echo ($rss() - $before), ' ', $rss(), ' ', $result, "\n";
