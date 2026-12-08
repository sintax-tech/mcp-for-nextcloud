<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
/** Fresh-process RSS probe at all editable Word DOM ceilings, without PHPUnit resident in the child. */
require dirname(__DIR__, 6) . '/vendor/autoload.php';
use OCA\Mcp\Modules\Files\Office\Docx\DocxPreflight;
use OCA\Mcp\Modules\Files\Office\Docx\DocxText;
$prefix = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
$unit = '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>a</w:t></w:r></w:p>';
$limit = isset($argv[1]) ? (int)$argv[1] * 1024 * 1024 : DocxPreflight::MAX_BYTES;
$count = intdiv($limit - strlen($prefix) - 160, strlen($unit));
$xml = $prefix . str_replace('>a<', '>' . str_repeat('U', 100) . '<', $unit) . str_repeat($unit, $count - 1) . '<!--';
$xml .= str_repeat('z', $limit - strlen($xml) - strlen('--></w:body></w:document>')) . '--></w:body></w:document>';
$part = new DocxText($xml);
$matches = $part->matches(str_repeat('U', 100));
$part->replace(str_repeat('U', 100), '', 0);
$edited = $part->xml();
unset($part);
$usage = getrusage();
echo json_encode(['rss_bytes' => $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024), 'peak_php' => memory_get_peak_usage(true), 'xml_bytes' => strlen($xml), 'paragraphs' => $count, 'texts' => $count, 'elements' => 5 * $count + 2, 'matches' => count($matches)], JSON_THROW_ON_ERROR), "\n";
