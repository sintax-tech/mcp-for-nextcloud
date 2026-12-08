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

/** @param string $case compression profile @param int $reserved bytes occupied by other runs @return string one text run just below the part byte ceiling */
function largeText(string $case, int $reserved): string {
	$size = DocxPreflight::MAX_BYTES - 2048 - $reserved;
	if ($case !== 'large-compressed') {
		$text = substr(base64_encode(random_bytes((int)ceil($size * 0.75))), 0, $size);
	} else {
		// A block short enough for DEFLATE backreferences, with enough entropy to remain below the ZIP ratio ceiling.
		$block = base64_encode(random_bytes(18000));
		$text = substr(str_repeat($block, (int)ceil($size / strlen($block))), 0, $size);
	}
	return '<w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p>';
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
	'large-compressed', 'large-low-compression', 'large-hybrid', 'large-hybrid-attributes' => ['', 1, ''],
	'attributes' => ['<x a="" b="" c="" d=""/>', 11, ''],
};
$count = intdiv(DocxPreflight::MAX_UNITS, $weight) + ($over ? 1000 : -1000);
$stories = $case === 'mixed' ? 7 : 1;
$large = str_starts_with($case, 'large-');
$hybrid = str_starts_with($case, 'large-hybrid');
if ($large) { $stories = $over && !$hybrid ? 5 : 4; }
$parts = OoxmlFixture::docxParts();
$mainFragments = $stories === 1 ? $count : intdiv(3 * $count, 4);
for ($i = 0; $i < $stories; $i++) {
	$root = $i === 0 ? 'document' : ($i < 4 ? 'hdr' : 'ftr');
	$name = $i === 0 ? 'document' : ($i < 4 ? 'header' . $i : 'footer' . ($i - 3));
	$body = $i === 0 ? '<w:body>' : '';
	$tail = $i === 0 ? '</w:body>' : '';
	$target = $i === 0 ? '<w:p><w:r><w:t>Needle target</w:t></w:r></w:p>' : '';
	$ns = ' xmlns:w="' . DocxPreflight::WORD . '"';
	$storyFragments = $i === 0 ? $mainFragments : intdiv($count - $mainFragments + $stories - 2, $stories - 1);
	$dense = $i !== 0 ? '' : match ($case) {
		'large-hybrid' => str_repeat('<w:p><w:r><w:t>x</w:t></w:r></w:p>', 17000),
		'large-hybrid-attributes' => str_repeat('<x a="" b="" c="" d=""/>', 21000),
		default => '',
	};
	$parts['word/' . $name . '.xml'] = "<w:$root$ns$container>" . $body . $target . $dense
		. ($large ? largeText($case, strlen($dense)) : str_repeat($fragment, $storyFragments)) . $tail . "</w:$root>";
}
$xmlBytes = array_sum(array_map('strlen', $parts));
if ($hybrid) {
	// Concurrent pressure from large stories, dense editable runs, and almost-full raw and expanded ZIP budgets.
	$parts['word/media/proof.bin'] = random_bytes(2600000) . str_repeat('A', $over ? 17300000 : 11900000);
}
if ($case === 'mixed' && !$over) {
	// Three large opaque parts force the real ZIP rewrite near both byte ceilings.
	for ($i = 0; $i < 3; $i++) {
		$parts["word/media/proof$i.bin"] = random_bytes(3700000) . str_repeat("A", 6540000);
	}
}
$expanded = array_sum(array_map('strlen', $parts));
$store = array_fill_keys(array_filter(array_keys($parts), static fn (string $name): bool => !str_ends_with($name, '.bin') && (!$large || !str_starts_with($name, 'word/'))), 1);
$raw = OoxmlFixture::zip($parts, $store);
unset($parts);
$status = 'edited';
try {
	$built = (new DocxReplacement((new DocxMemoryProbeCase('codec'))->codec()))->build($raw, 'Needle target', 'Confirmed', null);
	if ($built['bytes'] === null) { throw new RuntimeException('Probe did not edit'); }
} catch (ToolFailure $e) {
	if (!str_contains($e->getMessage(), 'Nextcloud editor')) { throw $e; }
	$status = 'refused';
}
$usage = getrusage();
echo json_encode([
	'case' => $case, 'status' => $status, 'stories' => $stories, 'fragments' => $large ? ((match ($case) { 'large-hybrid' => 17000, 'large-hybrid-attributes' => 21000, default => 0 }) + $stories) : $count, 'xml_bytes' => $xmlBytes,
	'expanded_bytes' => $expanded, 'stored_bytes' => strlen($raw),
	'rss_bytes' => $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
	'peak_php' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR), "\n";
