<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\PolicySplitExclusionGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The split consults the active item protections of the original series, by original identity, before reading it. */
final class PolicySplitExclusionGateTest extends TestCase {
	/** Current raw policy document, or null when no rule was ever saved. */
	private ?string $raw = null;

	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return iterable<string, array{string|null}> Protected identity of series `split`; null is the whole series. Every one refuses. */
	public static function protections(): iterable {
		yield 'protected series' => [null];
		yield 'protected occurrence before the cut' => ['instant:2026-03-23T08:00:00Z'];
		yield 'protected occurrence at the cut' => ['instant:' . SeriesSplitCalendars::CUT];
		yield 'protected occurrence after the cut' => ['instant:2026-04-13T07:00:00Z'];
		yield 'protected occurrence of a day' => ['date:20260413'];
	}

	/** @param string|null $occurrence Protected occurrence, or null for the series. @return void Any applicable protection refuses generically, wherever its occurrence lies, naming no rule or identity. */
	#[DataProvider('protections')]
	public function testAnyProtectionOfTheSeriesRefuses(?string $occurrence): void {
		$base = EventExclusionIdentity::personal('alice', 'split');
		if ($occurrence === null) {
			$identity = $base;
		} else {
			[$type, $value] = explode(':', $occurrence, 2);
			$identity = new OccurrenceExclusionIdentity($base, $type === 'date' ? OccurrenceRecurrenceId::date($value) : OccurrenceRecurrenceId::instant(new DateTimeImmutable($value)));
		}
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(CalendarException::notFound()->getMessage());
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot($identity), 'alice', 'alice', 'split');
	}

	/** @return void A protection of another series or another owner never blocks this split. */
	public function testProtectionOfAnotherSeriesDoesNotApply(): void {
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot(EventExclusionIdentity::personal('alice', 'other')), 'alice', 'alice', 'split');
		$this->addToAssertionCount(1);
	}

	/** @return void Without any rule the split may go on. */
	public function testEmptyPolicyAllowsTheSplit(): void {
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot(null), 'alice', 'alice', 'split');
		$this->addToAssertionCount(1);
	}

	/** @param EventExclusionIdentity|OccurrenceExclusionIdentity|null $identity Single protected identity, or none. @return EventRuleSnapshot Complete operation snapshot over the real codec. */
	private function snapshot(EventExclusionIdentity|OccurrenceExclusionIdentity|null $identity): EventRuleSnapshot {
		$this->raw = $identity === null ? null : (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		return EventRuleDoubles::fromRaw($this, fn (): ?string => $this->raw)->snapshot();
	}
}
