<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Routines;

use OCA\Mcp\Tests\Integration\Support\ToolReply;

/**
 * What MailCardTest checks of a card, of a mail card that wrote nothing and of a file, for a test case built on
 * ExclusionTestCase (which provides node()).
 */
trait MailCardAssertions {
	/**
	 * @param string $description the card as Deck keeps it
	 * @param int $folder the Mail folder of the email
	 * @param int $message the email
	 * @param string $path the saved file
	 * @param int $fileId the saved file's id
	 * @param string $label the case
	 * @return void
	 */
	private function assertReferences(string $description, int $folder, int $message, string $path, int $fileId, string $label): void {
		self::assertStringContainsString('Check the cities', $description, $label);
		self::assertStringContainsString('Attachment csv', $description, $label);
		self::assertStringContainsString(ltrim($path, '/'), $description, $label);
		self::assertSame(1, preg_match_all('#/apps/mail/box/(\d+)/thread/(\d+)$#m', $description, $mail, PREG_SET_ORDER), "$label: one Mail link");
		self::assertSame([(string)$folder, (string)$message], [$mail[0][1], $mail[0][2]], "$label: the Mail link opens this email in its folder");
		self::assertSame(1, preg_match_all('#/f/(\d+)$#m', $description, $link, PREG_SET_ORDER), "$label: one file link");
		self::assertSame((string)$fileId, $link[0][1], "$label: the private link opens exactly the saved file");
	}

	/**
	 * @param ToolReply $reply a confirmed mail card that must have written nothing
	 * @param string $label the case
	 * @return void
	 */
	private function assertNothingDone(ToolReply $reply, string $label): void {
		self::assertTrue($reply->isError(), $reply->describe());
		self::assertContains($reply->json()['status'], ['refused', 'stopped'], $label);
		self::assertSame(['file', 'card'], $reply->json()['not_done'], "$label: neither the file nor the card");
	}

	/**
	 * @param string $path a file of Alice
	 * @return array{int, string, string} its id, ETag and bytes, read fresh
	 */
	private function fileState(string $path): array {
		$node = $this->node(self::ALICE, $path);
		return [(int)$node->getId(), (string)$node->getEtag(), $node->getContent()];
	}
}
