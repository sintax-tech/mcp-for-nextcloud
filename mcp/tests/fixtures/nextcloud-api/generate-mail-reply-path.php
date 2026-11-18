<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Fills tests/fixtures/nextcloud-api/mail-reply-path.json: for each official Mail release pinned there (URL and SHA256),
 * how the Mail app answers an email in its thread, which is what a reply tool relies on:
 * - `outboxInReplyTo`: OutboxController::create() takes `?string $inReplyToMessageId` and puts it on the LocalMessage;
 * - `localMessageInReplyTo`: LocalMessage keeps it in the column inReplyToMessageId, as a nullable string;
 * - `outboxSavesAsGiven`: OutboxService::saveMessage() stores the LocalMessage it is given, with its recipients;
 * - `uiParentMessageId`: the Mail interface fills it with the `messageId` of the message answered, which is
 *   Db\Message::getMessageId() (`messageSerializesMessageId`);
 * - `replyHeaders`: the headers MailTransmission::sendMessage() sets from that value, each to exactly that value (the
 *   parent only: no References chain of earlier ancestors);
 * - `findByMessageId`: what Db\MessageMapper::findByMessageId() selects, every message of the account with that
 *   Message-ID, in any folder (`account`);
 * - `flagReplied`: what FlagRepliedMessageHandler does once the message is processed (sent and copied): which folders
 *   it skips, the IMAP flag it adds to every other copy, that it updates the cached flag and that a failure on one copy
 *   is logged and the next one tried.
 * Any other shape stops the generator. MailReplyPathContractTest checks the reply support against it. The archives are
 * checked against their SHA256 first and only read as text, never executed or unpacked to disk.
 *
 * Usage: php -d memory_limit=1G tests/fixtures/nextcloud-api/generate-mail-reply-path.php <archive directory>
 *
 * <archive directory> holds mail-<version>.tar.gz of every release of the file.
 */

[, $archives] = $argv + [null, null];
if (!is_dir((string)$archives)) {
	fwrite(STDERR, "usage: php generate-mail-reply-path.php <archive directory>\n");
	exit(2);
}
$file = __DIR__ . '/mail-reply-path.json';
$releases = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

/**
 * The content of a path of the archive.
 *
 * @param PharData $phar the archive
 * @param string $path path inside the archive
 * @return string the content
 * @throws RuntimeException when it does not exist
 */
$read = static function (PharData $phar, string $path): string {
	if (!isset($phar[$path])) {
		throw new RuntimeException('Missing ' . $path);
	}
	return (string)$phar[$path]->getContent();
};

/**
 * The body of one method, from its signature to the closing brace at class indentation.
 *
 * @param string $source the class
 * @param string $signature the start of the signature, as written
 * @param string $archive the archive, for the error
 * @return string the method
 * @throws RuntimeException when the method is not found
 */
$method = static function (string $source, string $signature, string $archive): string {
	$start = strpos($source, $signature);
	$end = $start === false ? false : strpos($source, "\n\t}\n", $start);
	if ($start === false || $end === false) {
		throw new RuntimeException($signature . ' not found in ' . $archive);
	}
	return substr($source, $start, $end - $start);
};

foreach ($releases as $version => $release) {
	$archive = $archives . '/mail-' . $version . '.tar.gz';
	if (!is_file($archive) || hash_file('sha256', $archive) !== $release['sha256']) {
		throw new RuntimeException('Source SHA256 mismatch: ' . $archive);
	}
	$phar = new PharData($archive);
	if ((string)simplexml_load_string($read($phar, 'mail/appinfo/info.xml'))->version !== $version) {
		throw new RuntimeException('Source app version mismatch in ' . $archive);
	}

	$create = $method($read($phar, 'mail/lib/Controller/OutboxController.php'), 'public function create(', $archive);
	$local = $read($phar, 'mail/lib/Db/LocalMessage.php');
	$save = $method($read($phar, 'mail/lib/Service/OutboxService.php'), 'public function saveMessage(', $archive);
	$ui = '';
	foreach (new DirectoryIterator('phar://' . $archive . '/mail/js') as $entry) {
		if (str_ends_with($entry->getFilename(), '.js.map')) {
			$ui .= (string)file_get_contents($entry->getPathname());
		}
	}

	$send = $method($read($phar, 'mail/lib/Service/MailTransmission.php'), 'public function sendMessage(Account $account, LocalMessage $localMessage)', $archive);
	if (preg_match('/if \(\(\$inReplyTo = \$localMessage->getInReplyToMessageId\(\)\) !== null\) \{(.*?)\n\t\t\}/s', $send, $block) !== 1) {
		throw new RuntimeException('In-Reply-To block of sendMessage() not found in ' . $archive);
	}
	$headers = [];
	foreach (array_filter(array_map('trim', explode("\n", $block[1]))) as $statement) {
		if (preg_match('/^\$\w+->addHeader\(\'([\w-]+)\', \$inReplyTo\);$/', $statement, $header) === 1
			|| preg_match('/^\$headers\[\'([\w-]+)\'\] = \$inReplyTo;$/', $statement, $header) === 1) {
			$headers[] = $header[1];
			continue;
		}
		throw new RuntimeException('Unknown statement in the In-Reply-To block of ' . $archive . ': ' . $statement);
	}

	$finder = $method($read($phar, 'mail/lib/Db/MessageMapper.php'), 'public function findByMessageId(Account $account, string $messageId)', $archive);
	$finderWhere = preg_replace('/\s+/', ' ', $finder);
	if (str_contains($finderWhere, "->join('messages', 'mail_mailboxes', 'mailboxes', \$qb->expr()->eq('messages.mailbox_id', 'mailboxes.id', IQueryBuilder::PARAM_INT))")
		&& str_contains($finderWhere, "\$qb->expr()->eq('mailboxes.account_id', \$qb->createNamedParameter(\$account->getId(), IQueryBuilder::PARAM_INT), IQueryBuilder::PARAM_INT), \$qb->expr()->eq('messages.message_id', \$qb->createNamedParameter(\$messageId, IQueryBuilder::PARAM_STR), IQueryBuilder::PARAM_STR) );")) {
		$scope = 'account';
	} else {
		throw new RuntimeException('Unknown findByMessageId() in ' . $archive);
	}

	$handler = $method($read($phar, 'mail/lib/Send/FlagRepliedMessageHandler.php'), 'public function process(', $archive);
	$skips = [];
	if (str_contains($handler, "if (\$mailbox->getMyAcls() !== null && !strpos(\$mailbox->getMyAcls(), 'w')) {\n")) {
		$skips[] = 'readOnly';
	}
	if (str_contains($handler, "if (\$mailbox->isSpecialUse('sent') || \$mailbox->isSpecialUse('drafts')) {\n")) {
		array_push($skips, 'sent', 'drafts');
	}
	if (preg_match('/\$this->messageMapper->addFlag\(\s*\$client,\s*\$mailbox,\s*\[\$message->getUid\(\)\],\s*Horde_Imap_Client::(FLAG_\w+)\s*\);/', $handler, $flag) !== 1) {
		throw new RuntimeException('addFlag() of FlagRepliedMessageHandler not found in ' . $archive);
	}

	$releases[$version]['outboxInReplyTo'] = str_contains($create, '?string $inReplyToMessageId = null,')
		&& str_contains($create, '$message->setInReplyToMessageId($inReplyToMessageId);');
	$releases[$version]['localMessageInReplyTo'] = str_contains($local, 'protected $inReplyToMessageId;')
		&& preg_match('/@method void setInReplyToMessageId\(\?string \$\w+\)/', $local) === 1;
	$releases[$version]['outboxSavesAsGiven'] = str_contains($save, '$message = $this->mapper->saveWithRecipients($message, $toRecipients, $ccRecipients, $bccRecipients);');
	$releases[$version]['uiParentMessageId'] = str_contains($ui, 'inReplyToMessageId: this.inReplyToMessageId ?? (this.replyTo ? this.replyTo.messageId : undefined)');
	$releases[$version]['messageSerializesMessageId'] = str_contains($read($phar, 'mail/lib/Db/Message.php'), "'messageId' => \$this->getMessageId(),");
	$releases[$version]['replyHeaders'] = $headers;
	$releases[$version]['findByMessageId'] = $scope;
	$releases[$version]['flagReplied'] = [
		'afterProcessed' => preg_match('/if \(\$localMessage->getStatus\(\) !== LocalMessage::STATUS_PROCESSED\) \{\s*return \$localMessage;/', $handler) === 1,
		'lookup' => str_contains($handler, '$this->dbMessageMapper->findByMessageId($account, $localMessage->getInReplyToMessageId());'),
		'skips' => $skips,
		'flag' => $flag[1],
		'cacheUpdated' => str_contains($handler, "\$message->setFlagAnswered(true);\n") && str_contains($handler, '$this->dbMessageMapper->update($message);'),
		'failureLoggedPerCopy' => preg_match('/\} catch \(DoesNotExistException\|Horde_Imap_Client_Exception \$e\) \{\s*\$this->logger->warning\(/', $handler) === 1,
	];
}
file_put_contents($file, json_encode($releases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'Read the reply path of Mail ' . implode(', ', array_keys($releases)) . "\n";
