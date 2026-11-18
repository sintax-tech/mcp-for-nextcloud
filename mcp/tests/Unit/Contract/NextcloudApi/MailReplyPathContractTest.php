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
 * A reply in the thread relies on the Mail app's own reply path. mail-reply-path.json (generate-mail-reply-path.php)
 * records it from the official archives pinned by SHA256: the Outbox takes the Message-ID answered as
 * inReplyToMessageId and stores it, the Mail interface passes the answered message's own `messageId`, the send sets
 * In-Reply-To and References to exactly that value (the parent, no ancestor chain), and after the send
 * FlagRepliedMessageHandler adds \Answered to every copy with that Message-ID in the whole account except read-only
 * folders, Sent and Drafts. MailReplySupport::MINIMUM_VERSION must be the first pinned release with that path, with every
 * later pinned release keeping it, the pins of the CI runtime and of the API fixtures among the releases read, and the
 * names MailReplySupport looks up present in the API fixtures of both majors.
 */
final class MailReplyPathContractTest extends TestCase {
	/** Directory of the fixtures. */
	private const FIXTURES = __DIR__ . '/../../../fixtures/nextcloud-api';
	/** The handlers of the send chain, the last of which flags the answered copies. */
	private const CHAIN = ['sentMailboxHandler', 'antiAbuseHandler', 'sendHandler', 'copySentMessageHandler', 'flagRepliedMessageHandler'];
	/** What FlagRepliedMessageHandler does in every release of the recorded path. */
	private const FLAG_REPLIED = ['afterProcessed' => true, 'lookup' => true, 'skips' => ['readOnly', 'sent', 'drafts'], 'flag' => 'FLAG_ANSWERED',
		'cacheUpdated' => true, 'failureLoggedPerCopy' => true];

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
	 * Each release is pinned like the send path, was read by the generator, and the Mail pins of the API fixtures and of
	 * the CI cells (mail-cell.sh) are among them with the same SHA256.
	 *
	 * @return void
	 */
	public function testEveryReleaseIsPinnedAndReadWithTheFixtureAndCiPins(): void {
		$releases = self::json('mail-reply-path.json');
		$send = self::json('mail-send-path.json');
		self::assertSame(array_keys($send), array_keys($releases), 'the releases of the send path');
		foreach ($releases as $version => $release) {
			self::assertStringEndsWith('/v' . $version . '/mail-v' . $version . '.tar.gz', $release['url']);
			self::assertSame($send[$version]['sha256'], $release['sha256'], "Mail $version");
			self::assertIsArray($release['flagReplied'] ?? null, "$version: run generate-mail-reply-path.php");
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
	 * The minimum is the first release with the recorded path, every later release keeps it, and the version gate of
	 * MailReplySupport answers each release accordingly.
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
	 * The Message-ID, In-Reply-To/References and \Answered facts, release by release, for the messages of a failure.
	 *
	 * @return void
	 */
	public function testTheReplyHeadersAndTheAnsweredCopiesOfEveryRelease(): void {
		foreach (self::json('mail-reply-path.json') as $version => $release) {
			self::assertTrue($release['outboxInReplyTo'] && $release['localMessageInReplyTo'] && $release['outboxSavesAsGiven'], "Mail $version: Outbox");
			self::assertTrue($release['uiParentMessageId'] && $release['messageSerializesMessageId'], "Mail $version: the parent's own Message-ID");
			self::assertSame(['References', 'In-Reply-To'], $release['replyHeaders'], "Mail $version: the parent only");
			self::assertSame('account', $release['findByMessageId'], "Mail $version: every folder of the account");
			self::assertSame(self::FLAG_REPLIED, $release['flagReplied'], "Mail $version");
		}
	}

	/**
	 * The class, column and method MailReplySupport looks up are in the API fixtures of both majors, generated from the
	 * oldest Mail release each one covers.
	 *
	 * @return void
	 */
	public function testTheNamesTheSupportLooksUpAreInTheApiFixtures(): void {
		foreach (array_keys(NextcloudApiUsage::SOURCES) as $major) {
			$classes = (require self::FIXTURES . "/$major.php")['classes'];
			self::assertContains('inReplyToMessageId', $classes['OCA\\Mail\\Db\\LocalMessage']['fields'] ?? [], "NC$major");
			self::assertArrayHasKey('saveMessage', $classes['OCA\\Mail\\Service\\OutboxService']['methods'] ?? [], "NC$major");
			self::assertSame(['account', 'messageId'], $classes['OCA\\Mail\\Db\\MessageMapper']['methods']['findByMessageId'] ?? null, "NC$major");
		}
	}

	/**
	 * @param array<string, mixed> $release one release of mail-reply-path.json
	 * @return bool whether it has the whole reply path MailReplySupport stands for
	 */
	private static function recorded(array $release): bool {
		return $release['outboxInReplyTo'] && $release['localMessageInReplyTo'] && $release['outboxSavesAsGiven']
			&& $release['uiParentMessageId'] && $release['messageSerializesMessageId']
			&& $release['replyHeaders'] === ['References', 'In-Reply-To'] && $release['findByMessageId'] === 'account'
			&& $release['flagReplied'] === self::FLAG_REPLIED;
	}
}
