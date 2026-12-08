<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Record native draft attachment retention from fixed, SHA256-verified MailTransmission.php files, read as text.
 * Usage: php tests/fixtures/nextcloud-api/generate-mail-draft-files.php <source directory>
 * The directory contains MailTransmission-<version>.php downloaded from each URL in mail-draft-files.json.
 * Unknown method shapes stop generation rather than declaring attachment support from a version guess.
 */
[, $directory] = $argv + [null, null];
if (!is_dir((string)$directory)) { throw new RuntimeException('Pass the pinned source directory'); }
$file = __DIR__ . '/mail-draft-files.json';
$releases = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
foreach ($releases as $version => &$release) {
	$source = (string)file_get_contents($directory . '/MailTransmission-' . $version . '.php');
	if (hash('sha256', $source) !== $release['sha256']) { throw new RuntimeException('Source SHA256 mismatch: ' . $version); }
	if (preg_match('/\tpublic function saveLocalDraft\([^\n]+\n.*?^\t\}/ms', $source, $method, PREG_OFFSET_CAPTURE) !== 1) {
		throw new RuntimeException('Native draft method not found: ' . $version);
	}
	$body = $method[0][0];
	$release['line'] = substr_count(substr($source, 0, $method[0][1]), "\n") + 1;
	$release['endLine'] = $release['line'] + substr_count($body, "\n");
	if (str_contains($body, '$mail->setBasePart($this->buildMimePart($account, $message, false));')
		&& preg_match('/private function buildMimePart\(.*?\$attachmentParts\[\] = \$part;/s', $source) === 1) {
		$release['attachmentsKept'] = true;
		$release['path'] = 'buildMimePart';
	} elseif (preg_match('/^\s*\$this->transmissionService->handleAttachment\(\$account, \$attachment\);$/m', $body) === 1) {
		$release['attachmentsKept'] = false;
		$release['path'] = 'discardedHandleAttachment';
	} else { throw new RuntimeException('Unknown attachment draft handling: ' . $version); }
}
unset($release);
file_put_contents($file, json_encode($releases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'Read saveLocalDraft() of Mail ' . implode(', ', array_keys($releases)) . "\n";
