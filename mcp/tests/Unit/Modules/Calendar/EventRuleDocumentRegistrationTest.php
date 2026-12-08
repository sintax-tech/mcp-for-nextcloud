<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\CalendarRegistration;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Runtime registration supplies the complete closed registry; a missing binding cannot silently discard occurrence rules. */
final class EventRuleDocumentRegistrationTest extends TestCase {
	/** @return void Real DI factory knows both families without opening DAV or accessing native content. */
	public function testRegisteredDocumentReadsSeriesAndOccurrenceTogether(): void {
		$bindings = [];
		$registration = $this->createMock(IRegistrationContext::class);
		$registration->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$bindings): void { $bindings[$id] = $factory; });
		(new CalendarRegistration())->register($registration);
		self::assertArrayHasKey(EventRuleDocument::class, $bindings);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$document = $bindings[EventRuleDocument::class]($container);
		self::assertInstanceOf(EventRuleDocument::class, $document);
		$rules = $document->decode($this->raw())['rules'];
		self::assertSame(['series', 'occurrence'], array_map(static fn ($rule) => $rule->identity->family(), $rules));
	}

	/** @return void Default construction without the runtime binding fails the entire mixed-family read. */
	public function testMissingCompleteBindingFailsClosed(): void {
		$this->expectException(PolicyUnavailable::class);
		(new EventRuleDocument())->decode($this->raw());
	}

	/** @return string Complete mixed-family envelope, including a canonical typed DATE RID. */
	private function raw(): string {
		$personal = EventExclusionIdentity::personal('alice', 'uid');
		return (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([
			new EventExclusionRule(str_repeat('a', 32), $personal, 1),
			new EventExclusionRule(str_repeat('b', 32), new OccurrenceExclusionIdentity($personal, OccurrenceRecurrenceId::date('20261201')), 2),
		], []);
	}
}
