<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{OccurrenceNativeAdmission, PersonalEventSource, PersonalOccurrenceReferences};
use OCA\Mcp\Access\Excluding\Personal\OccurrenceAdmissionReferences;
use OCA\Mcp\Modules\Calendar\CalendarRegistration;
use OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission;
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use OCA\Mcp\Tests\Unit\Access\Excluding\EventRuleFixture;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Both occurrence reference ports resolve the existing participant without native, session, clock or policy effects. */
final class OccurrenceReferenceBindingsTest extends TestCase {
	/** @return void Discovery resolves the two typed services without admitting an occurrence or opening the closed barrier. */
	public function testReferencePortsAreLazyAndDoNotReplaceThePolicyEngine(): void {
		$bindings = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$bindings): void { $bindings[$id] = $factory; });
		(new CalendarRegistration())->register($context);
		self::assertArrayHasKey(OccurrenceNativeAdmission::class, $bindings);
		self::assertArrayHasKey(OccurrenceAdmissionReferences::class, $bindings);
		$f = new EventRuleFixture($this, false);
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('read');
		$source->expects(self::never())->method('readPointer');
		$admission = new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader());
		$session = $this->createMock(IUserSession::class);
		$session->expects(self::never())->method('getUser');
		$time = $this->createMock(ITimeFactory::class);
		$time->expects(self::never())->method('getTime');
		$references = new PersonalOccurrenceReferences($f->references, $f->transaction, $f->document, $admission, $session, $time);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::exactly(2))->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			CalendarOccurrenceAdmission::class => $admission, PersonalOccurrenceReferences::class => $references,
			default => throw new \RuntimeException('Unexpected participant or native service'),
		});
		self::assertSame($admission, $bindings[OccurrenceNativeAdmission::class]($container));
		self::assertSame($references, $bindings[OccurrenceAdmissionReferences::class]($container));
		self::assertNull($f->raw());
		self::assertSame([], $f->policy->eventRows());
	}
}
