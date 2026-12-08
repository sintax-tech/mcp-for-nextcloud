<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\PersonalEventSource;
use OCA\Mcp\Modules\Calendar\CalendarRegistration;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventSource;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** The source port has a real lazy binding, without constructing DAV or reading a native event at registration. */
final class PersonalEventSourceRegistrationTest extends TestCase {
	/** @return void The real registration constructs the source from only a session and a still-lazy embedded factory. */
	public function testPersonalSourceIsBoundWithoutOpeningTheDavApp(): void {
		$bindings = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$bindings): void { $bindings[$id] = $factory; });
		(new CalendarRegistration())->register($context);
		self::assertArrayHasKey(PersonalEventSource::class, $bindings);
		$session = $this->createMock(IUserSession::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(IUserSession::class)->willReturn($session);
		self::assertInstanceOf(NativePersonalEventSource::class, $bindings[PersonalEventSource::class]($container));
	}
}
