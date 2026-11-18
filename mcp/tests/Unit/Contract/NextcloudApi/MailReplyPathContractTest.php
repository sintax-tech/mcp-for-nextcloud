<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use OCA\Mcp\Modules\Mail\Integration\MailReplySupport;
use PHPUnit\Framework\TestCase;

/**
 * A reply in the thread relies on the Mail app's own reply path. mail-reply-path.json (generate-mail-reply-path.php,
 * through MailReplyPathReader) records it from the official archives pinned by SHA256: the Outbox takes the answered
 * message's Message-ID as inReplyToMessageId, the send sets In-Reply-To and References to exactly that value (the
 * parent, no ancestors), recipients and attachments are only the ones given and nothing is quoted, the Reply-To of a
 * received message comes from its IMAP envelope, the legacy draft save has no reply, and after the send
 * FlagRepliedMessageHandler flags the account's cached copies except those its read-only and Sent/Drafts tests skip.
 * MailReplySupport::MINIMUM_VERSION must be the first pinned release with that path, every later pinned release must
 * keep it, the pins of the CI runtime and of the API fixtures must be among the releases read, and the calls
 * MailReplySupport reflects on must be in the API fixtures of both majors with the parameters it expects.
 */
final class MailReplyPathContractTest extends TestCase {
	/** Directory of the fixtures. */
	private const FIXTURES = __DIR__ . '/../../../fixtures/nextcloud-api';
	/** The handlers of the send chain, the last of which flags the answered copies. */
	private const CHAIN = ['sentMailboxHandler', 'antiAbuseHandler', 'sendHandler', 'copySentMessageHandler', 'flagRepliedMessageHandler'];

	/**
	 * A JSON fixture of this directory.
	 *
	 * @param string $name file name
	 * @return array<string, mixed> the decoded fixture
	 */
	private static function json(string $name): array {
		return json_decode((string)file_get_contents(self::FIXTURES . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * Each release is pinned like the send path and says whether its SHA256 is GitHub's published asset digest or was
	 * only checked on the download (5.0.0 has no published digest); the Mail pins of the API fixtures and of the CI
	 * cells (mail-cell.sh) are among them with the same SHA256.
	 *
	 * @return void
	 */
	public function testEveryReleaseIsPinnedWithItsDigestSourceAndTheFixtureAndCiPins(): void {
		$releases = self::json('mail-reply-path.json');
		$send = self::json('mail-send-path.json');
		self::assertSame(array_keys($send), array_keys($releases), 'the releases of the send path');
		foreach ($releases as $version => $release) {
			self::assertStringEndsWith('/v' . $version . '/mail-v' . $version . '.tar.gz', $release['url']);
			self::assertSame($send[$version]['sha256'], $release['sha256'], "Mail $version");
			self::assertSame($version === '5.0.0' ? 'download-only' : 'published', $release['digest'], "Mail $version");
			self::assertSame(['url', 'sha256', 'digest', 'thread', 'limits', 'replyTo', 'flagReplied'], array_keys($release), "$version: run generate-mail-reply-path.php");
		}
		foreach (self::json('mail-sources.json') as $major => $source) {
			self::assertSame($source['mail']['sha256'], $releases[$source['mail']['version']]['sha256'] ?? null, "NC$major Mail pin");
		}
		$cell = (string)file_get_contents(dirname(__DIR__, 3) . '/Integration/ci/mail-cell.sh');
		self::assertSame(1, preg_match('/^MAIL_TAG=v(\S+)$/m', $cell, $tag));
		self::assertSame(1, preg_match('/^MAIL_SHA=([0-9a-f]{64})$/m', $cell, $sha));
		self::assertSame($sha[1], $releases[$tag[1]]['sha256'] ?? null, 'the Mail release of the CI cells');
		self::assertTrue(MailReplySupport::versionSupported($tag[1]), 'the CI cells run a supported Mail');
	}

	/**
	 * The minimum is the first release with the recorded path and the send chain that ends with the replied flag, every
	 * later release keeps it, and the version gate of MailReplySupport answers each release accordingly.
	 *
	 * @return void
	 */
	public function testTheMinimumIsTheFirstReleaseWithTheRecordedPath(): void {
		$releases = self::json('mail-reply-path.json');
		$send = self::json('mail-send-path.json');
		uksort($releases, 'version_compare');
		$first = null;
		foreach ($releases as $version => $release) {
			$recorded = self::recorded($release) && $send[$version]['chain'] === self::CHAIN;
			$first ??= $recorded ? (string)$version : null;
			if ($first !== null) {
				self::assertTrue($recorded, "Mail $version keeps the reply path of $first");
			}
			self::assertSame($first !== null, MailReplySupport::versionSupported((string)$version), "Mail $version");
		}
		self::assertSame(MailReplySupport::MINIMUM_VERSION, $first);
	}

	/**
	 * Release by release: what threads the reply, what it does not do, where Reply-To comes from and which copies the
	 * replied flag reaches, with the read-only test written as the handler writes it.
	 *
	 * @return void
	 */
	public function testThreadLimitsReplyToAndAnsweredCopiesOfEveryRelease(): void {
		foreach (self::json('mail-reply-path.json') as $version => $release) {
			self::assertSame(['References', 'In-Reply-To'], $release['thread']['headers'], "Mail $version: the parent only");
			self::assertFalse($release['thread']['ancestors'], "Mail $version");
			self::assertSame(['explicit', 'explicit', false], [$release['limits']['recipients'], $release['limits']['attachments'], $release['limits']['quote']], "Mail $version");
			self::assertStringStartsWith('MailTransmission::saveDraft(NewMessageData)', $release['limits']['legacyDraft'], "Mail $version: drafts are another path");
			self::assertSame('IMAPMessage::getReplyTo()', $release['replyTo']['read'], "Mail $version");
			self::assertSame("\$mailbox->getMyAcls() !== null && !strpos(\$mailbox->getMyAcls(), 'w')", $release['flagReplied']['skipped']['readOnly'], "Mail $version");
			self::assertSame(['sent', 'drafts'], $release['flagReplied']['skipped']['specialUse'], "Mail $version");
			self::assertStringStartsWith('MessageMapper::findByMessageId(account, Message-ID): cached messages of the account', $release['flagReplied']['copies'], "Mail $version");
			self::assertContains($release['flagReplied']['client'], ['own', 'chain'], "Mail $version");
		}
	}

	/**
	 * The calls MailReplySupport reflects on are in the API fixtures of both majors, generated from the oldest Mail
	 * release each one covers, with the parameters it expects in that order.
	 *
	 * @return void
	 */
	public function testTheCallsTheSupportReflectsOnAreInTheApiFixtures(): void {
		foreach (array_keys(NextcloudApiUsage::SOURCES) as $major) {
			$classes = (require self::FIXTURES . "/$major.php")['classes'];
			self::assertContains('inReplyToMessageId', $classes['OCA\\Mail\\Db\\LocalMessage']['fields'] ?? [], "NC$major");
			self::assertSame(['account', 'message', 'to', 'cc', 'bcc', 'attachments?'], $classes['OCA\\Mail\\Service\\OutboxService']['methods']['saveMessage'] ?? null, "NC$major");
			self::assertSame(['message', 'account'], $classes['OCA\\Mail\\Service\\OutboxService']['methods']['sendMessage'] ?? null, "NC$major");
			self::assertSame(['account', 'messageId'], $classes['OCA\\Mail\\Db\\MessageMapper']['methods']['findByMessageId'] ?? null, "NC$major");
		}
	}

	/**
	 * @param array<string, mixed> $release one release of mail-reply-path.json
	 * @return bool whether it has the whole reply path MailReplySupport stands for, compared with the expected facts
	 *     written here and not with another release of the same file
	 */
	private static function recorded(array $release): bool {
		$flag = $release['flagReplied'];
		return $release['thread'] === ['parameter' => 'inReplyToMessageId', 'interfaceValue' => 'messageId of the answered Db\\Message',
				'headers' => ['References', 'In-Reply-To'], 'ancestors' => false]
			&& [$release['limits']['recipients'], $release['limits']['attachments'], $release['limits']['quote']] === ['explicit', 'explicit', false]
			&& [$release['limits']['save'], $release['limits']['send']] === ['OutboxService::saveMessage', 'OutboxService::sendMessage']
			&& $release['replyTo']['read'] === 'IMAPMessage::getReplyTo()' && $release['replyTo']['cache'] === 'none in Db\\Message'
			&& [$flag['after'], $flag['flag'], $flag['skipped']['specialUse']] === ['STATUS_PROCESSED', 'FLAG_ANSWERED', ['sent', 'drafts']]
			&& $flag['skipped']['readOnly'] === "\$mailbox->getMyAcls() !== null && !strpos(\$mailbox->getMyAcls(), 'w')"
			&& in_array($flag['client'], ['own', 'chain'], true);
	}
}
