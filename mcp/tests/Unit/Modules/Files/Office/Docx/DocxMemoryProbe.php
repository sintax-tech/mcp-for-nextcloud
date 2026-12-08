<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\Docx\DocxReplacement;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

require dirname(__DIR__, 5) . '/bootstrap.php';

/** Supplies disposable ZIPs without loading a Nextcloud server into the measured process. */
final class DocxMemoryProbeCase extends TestCase {
	/** @return OfficePackages real codec with test temp allocation */
	public function codec(): OfficePackages {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'docx-rss-'));
		return new OfficePackages($temp);
	}
}

$raw = file_get_contents($argv[1]);
if ($raw === false) {
	throw new RuntimeException('Could not read the prepared DOCX fixture.');
}
$status = 'edited';
try {
	$built = (new DocxReplacement((new DocxMemoryProbeCase('codec'))->codec()))->build($raw, $argv[2] ?? 'Needle target', 'Confirmed', null);
	if ($built['bytes'] === null) { throw new RuntimeException('Probe did not edit'); }
} catch (ToolFailure $e) {
	if (!str_contains($e->getMessage(), 'Nextcloud editor')) { throw $e; }
	$status = 'refused';
}
$usage = getrusage();
echo json_encode([
	'status' => $status,
	'rss_bytes' => $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
	'peak_php' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR), "\n";
