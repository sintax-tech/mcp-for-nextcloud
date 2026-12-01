<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Legacy factories must receive the scoped boundary rather than reconstructing an unfiltered native gateway. */
final class MailScopeWiringTest extends TestCase {
	/** Existing work and legacy facades that formerly constructed raw message gateways. */
	private const FACTORIES = [
		\OCA\Mcp\Modules\Mail\Reading\MailMessageReading::class,
		\OCA\Mcp\Modules\Mail\Reading\MailMessageTools::class,
		\OCA\Mcp\Modules\Mail\Reading\MailAttachmentTools::class,
		\OCA\Mcp\Modules\Mail\Editing\FlagMessageContext::class,
		\OCA\Mcp\Modules\Mail\Editing\MailFlagTools::class,
		\OCA\Mcp\Modules\Mail\Moving\MoveMessageContext::class,
		\OCA\Mcp\Modules\Mail\Moving\MailMoveTools::class,
		\OCA\Mcp\Modules\Mail\Creation\MailDraftTools::class,
		\OCA\Mcp\Modules\Mail\Sending\MailSendTools::class,
	];

	/** @return void every factory's boundary is supplied by DI, never reconstructed as an unscoped native reader */
	public function testEveryManualFactoryReceivesTheMessageBoundary(): void {
		foreach (self::FACTORIES as $class) {
			$reflection = new ReflectionClass($class);
			$types = array_map(static fn (\ReflectionParameter $p): string => (string)$p->getType(), $reflection->getConstructor()->getParameters());
			self::assertContains(MailMessageGateway::class, $types, $class);
			self::assertDoesNotMatchRegularExpression('/new\s+(?:\\\\?[A-Za-z_][A-Za-z0-9_]*\\\\)*MailMessageGateway\s*\(/',
				(string)file_get_contents($reflection->getFileName()), $class . ' bypasses its supplied gateway');
		}
	}
}
