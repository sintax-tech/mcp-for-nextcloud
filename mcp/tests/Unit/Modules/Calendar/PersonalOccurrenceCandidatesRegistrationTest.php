<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\PersonalEventSource;
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Modules\Calendar\CalendarRegistration;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalOccurrenceCandidates;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Native occurrence picker binding stays lazy during module discovery and resolves no policy or DAV effects. */
final class PersonalOccurrenceCandidatesRegistrationTest extends TestCase {
	/** @return void Constructing the bound port opens no native object and does not inspect session or policy. */
	public function testOccurrenceCandidatesBindingPerformsNoNativeOrSessionRead(): void {
		$bindings = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$bindings): void { $bindings[$id] = $factory; });
		(new CalendarRegistration())->register($context);
		self::assertArrayHasKey(PersonalOccurrenceCandidates::class, $bindings);
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('read');
		$source->expects(self::never())->method('readPointer');
		$session = $this->createMock(IUserSession::class);
		$session->expects(self::never())->method('getUser');
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::exactly(2))->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			PersonalEventSource::class => $source, IUserSession::class => $session,
			default => throw new \RuntimeException('Unexpected native or policy dependency'),
		});
		self::assertInstanceOf(NativePersonalOccurrenceCandidates::class, $bindings[PersonalOccurrenceCandidates::class]($container));
	}
}
