<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailDraftMime;
use OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailDraftThreadTest extends TestCase {
	/** @return void Preserve the same value through a folded header. */
	public function testNativeParentSurvivesHeaderFolding(): void {
		self::assertSame('<parent@example.org>', MailDraftMime::parent(
			"Subject: Example\r\nin-reply-to:\r\n\t<parent@example.org>\r\nReferences: <parent@example.org>", true,
		));
		self::assertNull(MailDraftMime::parent('Subject: A new draft', false));
	}

	/** @return void A legacy profile refuses a thread explicitly. */
	public function testOlderProfileRefusesThreadWithSpecificReason(): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailDraftMessages::threadUnsupported());
		MailDraftMime::parent('In-Reply-To : <parent@example.org>', false);
	}

	/** @return iterable<string,array{string}> Shapes the native Outbox cannot reproduce from one parent ID. */
	public static function incompatibleThreads(): iterable {
		yield 'missing references' => ['In-Reply-To: <parent@example.org>'];
		yield 'different parents' => ["In-Reply-To: <parent@example.org>\nReferences: <other@example.org>"];
		yield 'full ancestry' => ["In-Reply-To: <parent@example.org>\nReferences: <ancestor@example.org> <parent@example.org>"];
		yield 'duplicates' => ["In-Reply-To: <parent@example.org>\nReferences: <other@example.org>\nReferences: <parent@example.org>"];
		yield 'invalid message ID' => ["In-Reply-To: parent\nReferences: parent"];
	}

	/** @param string $headers Raw headers with a thread the Outbox cannot recreate. @return void */
	#[DataProvider('incompatibleThreads')]
	public function testDoesNotDiscardThreadHeaders(string $headers): void {
		$this->expectException(ToolFailure::class);
		MailDraftMime::parent($headers, true);
	}
}
