<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

/** Real DOCX, XLSX and PPTX packages built with ZipArchive, part by part, as Office lays them out. */
final class OoxmlFixture {
	public const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
	public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	public const PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

	/** Static builders only. */
	private function __construct() {
	}

	/**
	 * @param array<string,string> $parts content per part name, in archive order
	 * @param array<string,int> $store parts stored without compression
	 * @return string the archive bytes
	 */
	public static function zip(array $parts, array $store = []): string {
		$path = tempnam(sys_get_temp_dir(), 'ooxml');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
			$zip->setCompressionName($name, isset($store[$name]) ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE);
			$zip->setMtimeName($name, 1700000000 + crc32($name) % 100000);
		}
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}

	/** @param array<string,string> $overrides part => content type @return string [Content_Types].xml */
	public static function types(array $overrides, string $extra = ''): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>' . $extra;
		foreach ($overrides as $part => $type) {
			$xml .= '<Override PartName="/' . $part . '" ContentType="' . $type . '"/>';
		}
		return $xml . '</Types>';
	}

	/** @param list<array{0:string,1:string,2:string}> $rels id, type suffix, target @return string a .rels part */
	public static function rels(array $rels): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
		foreach ($rels as [$id, $type, $target]) {
			$xml .= '<Relationship Id="' . $id . '" Type="' . self::REL . '/' . $type . '" Target="' . $target . '"/>';
		}
		return $xml . '</Relationships>';
	}

	/**
	 * @param string $body inside w:body
	 * @param array<string,string> $extra more parts (settings, signatures, macros)
	 * @return array<string,string> the parts of a DOCX
	 */
	public static function docxParts(string $body = '<w:p><w:r><w:t>Olá</w:t></w:r></w:p>', array $extra = []): array {
		return ['[Content_Types].xml' => self::types(['word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml']),
			'_rels/.rels' => self::rels([['rId1', 'officeDocument', 'word/document.xml']]),
			'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
				. $body . '</w:body></w:document>',
			'word/_rels/document.xml.rels' => self::rels([['rId9', 'styles', 'styles.xml']]),
			'word/styles.xml' => '<?xml version="1.0"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
			'word/media/image1.png' => "\x89PNG\r\n\x1a\n" . str_repeat("\x00\x01", 64)] + $extra;
	}

	/**
	 * @param array<string,string> $sheets sheet name => sheetData inner XML
	 * @param list<string> $strings shared strings
	 * @return string a real XLSX
	 */
	public static function xlsx(array $sheets, array $strings = []): string {
		$ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . self::REL . '"';
		$book = '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $ns . '><sheets>';
		$rels = [['rIdS', 'sharedStrings', 'sharedStrings.xml']];
		$parts = [];
		$i = 0;
		foreach ($sheets as $name => $data) {
			$i++;
			$book .= '<sheet name="' . htmlspecialchars($name, ENT_XML1) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
			$rels[] = ['rId' . $i, 'worksheet', 'worksheets/sheet' . $i . '.xml'];
			$parts['xl/worksheets/sheet' . $i . '.xml'] = '<?xml version="1.0" encoding="UTF-8"?><worksheet ' . $ns . '><sheetData>' . $data . '</sheetData></worksheet>';
		}
		$sst = '<?xml version="1.0" encoding="UTF-8"?><sst ' . $ns . '>';
		foreach ($strings as $s) {
			$sst .= '<si>' . $s . '</si>';
		}
		$types = ['xl/workbook.xml' => self::XLSX . '.main+xml', 'xl/sharedStrings.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml'];
		foreach (array_keys($parts) as $part) {
			$types[$part] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml';
		}
		return self::zip(['[Content_Types].xml' => self::types($types),
			'_rels/.rels' => self::rels([['rId1', 'officeDocument', 'xl/workbook.xml']]),
			'xl/workbook.xml' => $book . '</sheets></workbook>', 'xl/_rels/workbook.xml.rels' => self::rels($rels),
			'xl/sharedStrings.xml' => $sst . '</sst>'] + $parts);
	}

	/**
	 * @param list<array{0:string,1:string|null}> $slides slide body (p:spTree inner XML) and notes body, in presentation order
	 * @return string a real PPTX whose slide parts are numbered in reverse of their order
	 */
	public static function pptx(array $slides): string {
		$p = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="' . self::REL . '"';
		$list = '';
		$rels = [];
		$parts = [];
		$count = count($slides);
		foreach ($slides as $index => [$body, $notes]) {
			$file = $count - $index;
			$list .= '<p:sldId id="' . (256 + $index) . '" r:id="rId' . $file . '"/>';
			$rels[] = ['rId' . $file, 'slide', 'slides/slide' . $file . '.xml'];
			$parts['ppt/slides/slide' . $file . '.xml'] = '<?xml version="1.0"?><p:sld ' . $p . '><p:cSld><p:spTree>' . $body . '</p:spTree></p:cSld></p:sld>';
			if ($notes !== null) {
				$parts['ppt/slides/_rels/slide' . $file . '.xml.rels'] = self::rels([['rIdN', 'notesSlide', '../notesSlides/notesSlide' . $file . '.xml']]);
				$parts['ppt/notesSlides/notesSlide' . $file . '.xml'] = '<?xml version="1.0"?><p:notes ' . $p . '><p:cSld><p:spTree>' . $notes . '</p:spTree></p:cSld></p:notes>';
			}
		}
		$types = ['ppt/presentation.xml' => self::PPTX . '.main+xml'];
		foreach (array_keys($parts) as $part) {
			if (str_ends_with($part, '.xml')) {
				$types[$part] = 'application/vnd.openxmlformats-officedocument.presentationml.' . (str_contains($part, 'notesSlide') ? 'notesSlide' : 'slide') . '+xml';
			}
		}
		return self::zip(['[Content_Types].xml' => self::types($types),
			'_rels/.rels' => self::rels([['rId0', 'officeDocument', 'ppt/presentation.xml']]),
			'ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation ' . $p . '><p:sldIdLst>' . $list . '</p:sldIdLst></p:presentation>',
			'ppt/_rels/presentation.xml.rels' => self::rels($rels)] + $parts);
	}

	/** @param string ...$paragraphs texts @param string $placeholder ph type @return string one p:sp with those paragraphs */
	public static function shape(string $placeholder = '', string ...$paragraphs): string {
		$ph = $placeholder === '' ? '' : '<p:ph type="' . $placeholder . '"/>';
		$xml = '<p:sp><p:nvSpPr><p:cNvPr id="1" name="s"/><p:cNvSpPr/><p:nvPr>' . $ph . '</p:nvPr></p:nvSpPr><p:txBody>';
		foreach ($paragraphs as $text) {
			$xml .= '<a:p><a:r><a:t>' . $text . '</a:t></a:r></a:p>';
		}
		return $xml . '</p:txBody></p:sp>';
	}

	/**
	 * Reads the file in a PHP of its own with memory_limit=64M.
	 *
	 * @param string $bytes the file
	 * @param string $kind xlsx or pptx
	 * @param bool $rss whether to append " rss+N": the growth of the resident memory during the read, in MiB
	 * @return array{0:int,1:string} exit status and what it printed: "refused", "extracted" or the fatal error
	 */
	public static function readInLowMemory(string $bytes, string $kind, bool $rss = false): array {
		$input = tempnam(sys_get_temp_dir(), 'ooxml');
		file_put_contents($input, $bytes);
		$script = '<?php require ' . var_export(dirname(__DIR__, 4) . '/bootstrap.php', true) . ';'
			. ' $bytes = (string)file_get_contents($argv[1]); $before = \\OCA\\Mcp\\Tests\\Unit\\Modules\\Files\\Office\\ProcessMemory::peak();'
			. ' register_shutdown_function(static function () use ($argv, $before): void { if (($argv[3] ?? "") === "rss") {'
			. ' echo " rss+" . intdiv(max(0, \\OCA\\Mcp\\Tests\\Unit\\Modules\\Files\\Office\\ProcessMemory::peak() - $before), 1048576); } });'
			. ' $temp = new class implements \\OCP\\ITempManager { public function getTemporaryFile($postFix = ""): string|false { return tempnam(sys_get_temp_dir(), "x"); }'
			. ' public function getTemporaryFolder($postFix = ""): string|false { return false; } public function clean(): void {} public function cleanOld(): void {} public function getTempBaseDir(): string { return sys_get_temp_dir(); } };'
			. ' try { (new \\OCA\\Mcp\\Modules\\Files\\Office\\OfficeDocumentText(new \\OCA\\Mcp\\Modules\\Files\\Office\\OfficePackages($temp)))->read($bytes, $argv[2]); echo "extracted"; }'
			. ' catch (\\OCA\\Mcp\\Modules\\Files\\Extraction\\SpreadsheetTooLarge $e) { echo "refused"; }'
			. ' catch (\\OCA\\Mcp\\Modules\\Files\\Office\\OfficeRefusal $e) { echo $e->reason === "too_large" ? "refused" : $e->reason; }';
		$runner = tempnam(sys_get_temp_dir(), 'xrun');
		file_put_contents($runner, $script);
		try {
			exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M ' . escapeshellarg($runner) . ' ' . escapeshellarg($input) . ' ' . escapeshellarg($kind) . ($rss ? ' rss' : '') . ' 2>&1', $output, $status);
		} finally {
			unlink($input);
			unlink($runner);
		}
		return [$status, implode("\n", $output)];
	}

	/**
	 * @param string $bytes a package
	 * @param array<string,string> $parts content per part name, replacing or adding those parts
	 * @return string the package with them
	 */
	public static function replace(string $bytes, array $parts): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'ooxml');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}

	/**
	 * @param string $bytes a transitional package built here
	 * @param string $base what replaces the transitional namespaces: the ISO Strict ones by default
	 * @return string the same package in those namespaces (relationship types included; the OPC package ones stay)
	 */
	public static function strict(string $bytes, string $base = 'http://purl.oclc.org/ooxml/'): string {
		$map = ['http://schemas.openxmlformats.org/spreadsheetml/2006/main' => $base . 'spreadsheetml/main',
			'http://schemas.openxmlformats.org/presentationml/2006/main' => $base . 'presentationml/main',
			'http://schemas.openxmlformats.org/drawingml/2006/main' => $base . 'drawingml/main',
			'http://schemas.openxmlformats.org/wordprocessingml/2006/main' => $base . 'wordprocessingml/main',
			'http://schemas.openxmlformats.org/officeDocument/2006/relationships' => $base . 'officeDocument/relationships'];
		$path = (string)tempnam(sys_get_temp_dir(), 'ooxml');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$parts = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$parts[(string)$zip->getNameIndex($i)] = strtr((string)$zip->getFromIndex($i), $map);
		}
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}
}
