<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Fills tests/fixtures/nextcloud-api/mail-reply-path.json: for each official Mail release pinned there (URL, SHA256 and
 * whether GitHub publishes that SHA256 as the asset digest or it was only checked on the download), how the Mail app
 * answers an email in its thread, as MailReplyPathReader reads it:
 * - `thread`: OutboxController::create() takes the answered message's Message-ID as inReplyToMessageId and puts it on
 *   the LocalMessage; the Mail interface sends the answered Db\Message's own `messageId`; MailTransmission::sendMessage()
 *   sets In-Reply-To and References to exactly that value (the parent, no ancestors);
 * - `limits`: inReplyToMessageId only threads: recipients and attachments are the ones given, nothing is quoted;
 *   OutboxService::saveMessage() stores and OutboxService::sendMessage() runs the send chain; the legacy
 *   MailTransmission::saveDraft(NewMessageData) path has no reply at all;
 * - `replyTo`: the Reply-To of a received message comes from the IMAP envelope (ImapMessageFetcher, then
 *   IMAPMessage::getReplyTo()); the cached Db\Message has none;
 * - `flagReplied`: after the send, FlagRepliedMessageHandler takes the cached copies of the account with that
 *   Message-ID (MessageMapper::findByMessageId()), skips those its read-only test or the Sent and Drafts special uses
 *   name, and adds \Answered to the rest on IMAP and in the cache, logging a failure per copy.
 * MailReplyPathReader says how strictly each fact is checked: whole methods token for token where the releases agree
 * (MailReplyForms), the decisive statements token for token where they do not (MailReplyDecisions), and presence for
 * the rest. A release that does not match stops the generator: all releases are read first and the file is replaced
 * only at the end. The archives are checked against their SHA256 first and only read as text, never executed or
 * unpacked to disk.
 *
 * Usage: php -d memory_limit=1G tests/fixtures/nextcloud-api/generate-mail-reply-path.php <archive directory>
 *
 * <archive directory> holds mail-<version>.tar.gz of every release of the file.
 */

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\MailReplyPathReader;

require __DIR__ . '/../../../vendor/autoload.php';

[, $archives] = $argv + [null, null];
if (!is_dir((string)$archives)) {
	fwrite(STDERR, "usage: php -d memory_limit=1G generate-mail-reply-path.php <archive directory>\n");
	exit(2);
}
$file = __DIR__ . '/mail-reply-path.json';
$pins = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

$releases = [];
foreach ($pins as $version => $pin) {
	if (!in_array($pin['digest'] ?? null, ['published', 'download-only'], true)) {
		throw new RuntimeException("Mail $version: say whether the SHA256 is the published asset digest or only the download's");
	}
	$archive = $archives . '/mail-' . $version . '.tar.gz';
	if (!is_file($archive) || hash_file('sha256', $archive) !== $pin['sha256']) {
		throw new RuntimeException('Source SHA256 mismatch: ' . $archive);
	}
	$phar = new PharData($archive);
	if ((string)simplexml_load_string((string)$phar['mail/appinfo/info.xml']->getContent())->version !== $version) {
		throw new RuntimeException('Source app version mismatch in ' . $archive);
	}
	$sources = [];
	foreach (MailReplyPathReader::FILES as $key => $path) {
		if (!isset($phar[$path])) {
			throw new RuntimeException("Missing $path in $archive");
		}
		$sources[$key] = (string)$phar[$path]->getContent();
	}
	$interface = '';
	foreach (new DirectoryIterator('phar://' . $archive . '/mail/js') as $entry) {
		if (str_ends_with($entry->getFilename(), '.js.map')) {
			$interface .= (string)file_get_contents($entry->getPathname());
		}
	}
	try {
		$releases[$version] = ['url' => $pin['url'], 'sha256' => $pin['sha256'], 'digest' => $pin['digest']] + MailReplyPathReader::read($sources, $interface);
	} catch (UnexpectedValueException $e) {
		throw new RuntimeException("Mail $version: " . $e->getMessage(), 0, $e);
	}
}
$temporary = $file . '.tmp';
file_put_contents($temporary, json_encode($releases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
rename($temporary, $file);
echo 'Read the reply path of Mail ' . implode(', ', array_keys($releases)) . "\n";
