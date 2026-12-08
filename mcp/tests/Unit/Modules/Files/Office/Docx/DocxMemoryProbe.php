<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\Docx\DocxPreflight;
use OCA\Mcp\Modules\Files\Office\Docx\DocxReplacement;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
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

$case = $argv[1] ?? 'text';
$over = ($argv[2] ?? '') === 'over';
[$fragment, $weight, $container] = match ($case) {
	'text', 'mixed' => ['<w:p><w:r><w:t>x</w:t></w:r></w:p>', 13, ''],
	'cdata' => ['<![CDATA[x]]><x/>', 5, ''],
	'comment' => ['<!---->x', 4, ''],
	'pi' => ['<?a?>x', 4, ''],
	'whitespace' => ["\n <x/>", 5, ''],
	'significant' => ["\n <x/>", 5, ' xml:space="preserve"'],
	'attributes' => ['<x a="" b="" c="" d=""/>', 11, ''],
};
$count = intdiv(DocxPreflight::MAX_UNITS, $weight) + ($over ? 1000 : -1000);
$stories = $case === 'mixed' ? 7 : 1;
$parts = OoxmlFixture::docxParts();
$mainFragments = $stories === 1 ? $count : intdiv(3 * $count, 4);
for ($i = 0; $i < $stories; $i++) {
	$root = $i === 0 ? 'document' : ($i < 4 ? 'hdr' : 'ftr');
	$name = $i === 0 ? 'document' : ($i < 4 ? 'header' . $i : 'footer' . ($i - 3));
	$body = $i === 0 ? '<w:body>' : '';
	$tail = $i === 0 ? '</w:body>' : '';
	$target = $i === 0 ? '<w:p><w:r><w:t>Needle</w:t></w:r></w:p>' : '';
	$ns = ' xmlns:w="' . DocxPreflight::WORD . '"';
	$storyFragments = $i === 0 ? $mainFragments : intdiv($count - $mainFragments + $stories - 2, $stories - 1);
	$parts['word/' . $name . '.xml'] = "<w:$root$ns$container>" . $body . $target
		. str_repeat($fragment, $storyFragments) . $tail . "</w:$root>";
}
$xmlBytes = array_sum(array_map('strlen', $parts));
if ($case === 'mixed' && !$over) {
	// Three large opaque parts force the real ZIP rewrite near both byte ceilings.
	for ($i = 0; $i < 3; $i++) {
		$parts["word/media/proof$i.bin"] = random_bytes(3700000) . str_repeat("A", 6540000);
	}
}
$expanded = array_sum(array_map('strlen', $parts));
$store = array_fill_keys(array_filter(array_keys($parts), static fn (string $name): bool => !str_ends_with($name, '.bin')), 1);
$raw = OoxmlFixture::zip($parts, $store);
unset($parts);
$status = 'edited';
try {
	$built = (new DocxReplacement((new DocxMemoryProbeCase('codec'))->codec()))->build($raw, 'Needle', 'Confirmed', null);
	if ($built['bytes'] === null) { throw new RuntimeException('Probe did not edit'); }
} catch (ToolFailure $e) {
	if (!str_contains($e->getMessage(), 'Nextcloud editor')) { throw $e; }
	$status = 'refused';
}
$usage = getrusage();
echo json_encode([
	'case' => $case, 'status' => $status, 'fragments' => $count, 'xml_bytes' => $xmlBytes,
	'expanded_bytes' => $expanded, 'stored_bytes' => strlen($raw),
	'rss_bytes' => $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
	'peak_php' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR), "\n";
