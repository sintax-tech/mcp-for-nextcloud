<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Mail\Integration\MailReplyProbe;
use OCA\Mcp\Modules\Mail\Integration\MailReplySupport;
use OCA\Mcp\Modules\Mail\MailRegistration;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The capability mail.reply is lazy and has no effect: it reads the installed Mail version and looks class names up,
 * nothing else, and it holds only for a readable version from MailReplySupport::MINIMUM_VERSION on with the classes,
 * column and method of the reply path. A Mail without them is off, never a fatal error.
 */
final class MailReplyProbeTest extends TestCase {
	/**
	 * The module registers the probe, which answers mail.reply only.
	 *
	 * @return void
	 */
	public function testTheModuleRegistersTheProbeForMailReplyOnly(): void {
		self::assertContains(MailReplyProbe::class, (new MailRegistration())->probes());
		$probe = new MailReplyProbe($this->createStub(IAppManager::class));
		self::assertSame(['mail.reply'], $probe->keys());
		self::assertFalse($probe->supports('mail.attachments'));
	}

	/**
	 * The probe asks the app manager for the Mail version once and for nothing else: no account, message, Outbox entry or
	 * send is touched. Without the Mail classes, as in this unit runtime, the capability is off.
	 *
	 * @return void
	 */
	public function testTheProbeOnlyReadsTheMailVersionAndIsOffWithoutTheMailClasses(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::once())->method('getAppVersion')->with('mail')->willReturn('5.12.5');
		foreach (['isEnabledForUser', 'isEnabledForAnyone', 'loadApp', 'getAppInfo', 'enableApp', 'disableApp'] as $other) {
			$apps->expects(self::never())->method($other);
		}
		self::assertFalse((new MailReplyProbe($apps))->supports('mail.reply'));
	}

	/**
	 * A probe that cannot answer turns the capability off through the registry, without an exception.
	 *
	 * @return void
	 */
	public function testTheRegistryReportsTheCapabilityOffForAnOldOrUnreadableMail(): void {
		foreach (['4.9.9', '', 'dev-main', '5.0'] as $version) {
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn($version);
			$registry = new CapabilityRegistry([new MailReplyProbe($apps)], $this->createStub(LoggerInterface::class));
			self::assertFalse($registry->supportsAll(['mail.reply']), "'$version'");
		}
	}

	/**
	 * The version gate starts at the minimum, takes suffixed releases of a readable version and refuses anything else.
	 *
	 * @return void
	 */
	public function testTheVersionGate(): void {
		$cases = ['5.0.0' => true, '5.12.5' => true, '6.0.0-beta.1' => true, '4.9.9' => false, '' => false, 'unknown' => false, '5.0' => false, '5' => false];
		foreach ($cases as $version => $supported) {
			self::assertSame($supported, MailReplySupport::versionSupported((string)$version), "'$version'");
		}
	}

	/**
	 * The shape check needs the column on the outgoing message, the Outbox class and findByMessageId() on the mapper;
	 * a missing class, column or method is off.
	 *
	 * @return void
	 */
	public function testTheShapeNeedsTheColumnTheOutboxAndTheLookup(): void {
		$local = (new class {
			/** @var string|null the Message-ID answered */
			protected $inReplyToMessageId;
		})::class;
		$outbox = (new class {
		})::class;
		$messages = (new class {
			/** @return list<object> the copies */
			public function findByMessageId(): array {
				return [];
			}
		})::class;
		self::assertTrue(MailReplySupport::shapeOf($local, $outbox, $messages));
		self::assertFalse(MailReplySupport::shapeOf($outbox, $outbox, $messages), 'no inReplyToMessageId column');
		self::assertFalse(MailReplySupport::shapeOf($local, 'OCA\\Mail\\Service\\Missing', $messages), 'no Outbox');
		self::assertFalse(MailReplySupport::shapeOf($local, $outbox, $outbox), 'no findByMessageId()');
		self::assertFalse(MailReplySupport::shapeOf('OCA\\Mail\\Db\\Missing', $outbox, $messages), 'no outgoing message');
	}
}
