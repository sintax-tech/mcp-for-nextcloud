<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventRuleActivation, EventRuleCommands, EventRuleConfig, EventRuleTransaction};
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCA\Mcp\Modules\Calendar\CalendarRegistration;
use OCA\Mcp\Tests\Unit\Access\Excluding\EventRuleFixture;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Calendar DI supplies only its participant, using the existing shared PolicyWriter rather than another engine or a global execution alias. */
final class EventRuleCompositionRegistrationTest extends TestCase {
	/** @return void The real factory advances the existing engine's revision and writes its same config/outbox atomically. */
	public function testRegisteredParticipantUsesTheExistingWriterAndConnection(): void {
		$bindings = $this->bindings();
		self::assertArrayHasKey(EventRuleTransaction::class, $bindings);
		self::assertArrayNotHasKey(PolicyExecutionContract::class, $bindings);
		$f = new EventRuleFixture($this);
		$writer = $f->policy->writer();
		$config = new EventRuleConfig($f->config, $f->document);
		$activation = new EventRuleActivation(true);
		$time = $this->createMock(ITimeFactory::class); $time->method('getTime')->willReturnCallback(fn () => $f->policy->now);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			PolicyWriter::class => $writer, EventRuleConfig::class => $config, EventRuleActivation::class => $activation, ITimeFactory::class => $time,
			default => throw new \RuntimeException('Unexpected DI dependency'),
		});
		$transaction = $bindings[EventRuleTransaction::class]($container);
		self::assertSame($writer, (new \ReflectionProperty($transaction, 'execution'))->getValue($transaction));
		self::assertSame($time, (new \ReflectionProperty($transaction, 'time'))->getValue($transaction));
		$time = $this->createMock(ITimeFactory::class); $time->method('getTime')->willReturnCallback(fn () => $f->policy->now);
		$commands = new EventRuleCommands($transaction, $f->document, $time);
		$before = $f->policy->revision();
		$result = $commands->addPersonal($before, 'alice', EventExclusionIdentity::personal('alice', 'uid'), static function (): void {});
		self::assertTrue($result['changed']); self::assertNotSame($before, $result['revision']);
		self::assertSame($result['revision'], $f->policy->revision());
		self::assertCount(1, $f->document->decode($f->raw())['rules']);
		self::assertCount(2, $f->policy->eventRows());
	}

	/** @return void Missing writer resolution cannot silently create another policy engine. */
	public function testMissingWriterFailsInsteadOfConstructingAnIndependentEngine(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(PolicyWriter::class)->willThrowException(new \RuntimeException('writer unavailable'));
		$this->expectException(\RuntimeException::class);
		($this->bindings()[EventRuleTransaction::class])($container);
	}

	/** @return void The owner picker port has a real mandatory native binding, independent of policy activation. */
	public function testPickerBindingCannotBeResolvedWithoutItsNativeImplementation(): void {
		$bindings = $this->bindings(); self::assertArrayHasKey(PersonalEventCandidates::class, $bindings);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(\OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventCandidates::class)->willThrowException(new \RuntimeException('native picker unavailable'));
		$this->expectException(\RuntimeException::class);
		$bindings[PersonalEventCandidates::class]($container);
	}

	/** @return void The child registry composes both explicit native adapters without reads; an actually unbound occurrence still fails closed. */
	public function testRegisteredPreparationHasBothExplicitNativeFamilies(): void {
		$source = $this->createMock(\OCA\Mcp\Access\Excluding\Events\PersonalEventSource::class);
		$source->expects(self::never())->method('read');
		$series = new \OCA\Mcp\Modules\Calendar\Integration\CalendarSeriesNativePreparation($source);
		$occurrence = new \OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission($source,
			new \OCA\Mcp\Modules\Calendar\Locating\EventExpander(), new \OCA\Mcp\Modules\Calendar\Locating\OccurrenceRecurrenceIdReader());
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::exactly(2))->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			\OCA\Mcp\Modules\Calendar\Integration\CalendarSeriesNativePreparation::class => $series,
			\OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission::class => $occurrence,
			default => throw new \RuntimeException('Unexpected native preparation'),
		});
		$registry = ($this->bindings()[\OCA\Mcp\Access\Excluding\Events\EventRulePreparations::class])($container);
		self::assertSame(['series', 'occurrence'], array_keys((new \ReflectionProperty($registry, 'providers'))->getValue($registry)));
		self::assertSame([$series, $occurrence], array_values((new \ReflectionProperty($registry, 'providers'))->getValue($registry)));
		$query = new \OCA\Mcp\Access\Excluding\Events\PersonalEventQuery(new \DateTimeImmutable('2026-12-01T00:00:00Z'), new \DateTimeImmutable('2026-12-02T00:00:00Z'));
		$event = new \OCA\Mcp\Access\Excluding\Events\PersonalEventSelection('personal', 'event.ics', 'uid', $query);
		$selection = new \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection($event, \OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId::date('20261201'));
		$this->expectException(\OCA\Mcp\Access\Policy\PolicyUnavailable::class);
		(new \OCA\Mcp\Access\Excluding\Events\EventRulePreparations([$series]))->prepare('alice', $selection);
	}

	/** @return array<string,callable> Real service registrations, without invoking DAV/native factories. */
	private function bindings(): array {
		$bindings = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$bindings): void { $bindings[$id] = $factory; });
		(new CalendarRegistration())->register($context);
		return $bindings;
	}
}
