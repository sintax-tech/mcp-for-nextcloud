<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use Closure;
use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Editing\SeriesSplitPolicy;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\PolicySplitExclusionGate;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The split consults the active item protections of the original series, by original identity, before reading it. */
final class PolicySplitExclusionGateTest extends TestCase {
	/** Current raw policy document, or null when no rule was ever saved. */
	private ?string $raw = null;

	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return iterable<string, array{string|null, bool}> Protected identity of series `split` (null: the whole series) and whether the split at 30 March is refused. */
	public static function protections(): iterable {
		yield 'protected series' => [null, true];
		yield 'protected occurrence before the cut stays untouched' => ['instant:2026-03-23T08:00:00Z', false];
		yield 'protected occurrence at the cut would migrate' => ['instant:' . SeriesSplitCalendars::CUT, true];
		yield 'protected occurrence after the cut would migrate' => ['instant:2026-04-13T07:00:00Z', true];
		yield 'protected occurrence of the other value type is undecidable' => ['date:20260413', true];
	}

	/** @param string|null $occurrence Protected occurrence, or null for the series. @param bool $refused Expected decision. @return void Refusal is generic and never names the rule or the identity. */
	#[DataProvider('protections')]
	public function testProtectedIdentityDecidesBeforeTheSeriesIsRead(?string $occurrence, bool $refused): void {
		$base = EventExclusionIdentity::personal('alice', 'split');
		if ($occurrence === null) {
			$identity = $base;
		} else {
			[$type, $value] = explode(':', $occurrence, 2);
			$identity = new OccurrenceExclusionIdentity($base, $type === 'date' ? OccurrenceRecurrenceId::date($value) : OccurrenceRecurrenceId::instant(new DateTimeImmutable($value)));
		}
		try {
			(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot($identity), 'alice', 'alice', 'split', $this->proof());
			self::assertFalse($refused, 'The split had to be refused');
		} catch (CalendarException $error) {
			self::assertTrue($refused, 'The split had to be allowed');
			self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage());
		}
	}

	/** @return void A protection of another series or another owner never blocks this split. */
	public function testProtectionOfAnotherSeriesDoesNotApply(): void {
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot(EventExclusionIdentity::personal('alice', 'other')), 'alice', 'alice', 'split', $this->proof());
		$this->addToAssertionCount(1);
	}

	/** @return void Without any applicable rule, the native proof is never asked, so no future recurrence is enumerated. */
	public function testEmptyPolicyAsksNoProof(): void {
		$asked = 0;
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot(null), 'alice', 'alice', 'split', static function () use (&$asked): ?bool { ++$asked; return false; });
		self::assertSame(0, $asked);
	}

	/** @return void A failing native proof is a generic refusal, never a permission and never its own error. */
	public function testFailingProofRefusesGenerically(): void {
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'split'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-03-23T08:00:00Z')));
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(CalendarException::notFound()->getMessage());
		(new PolicySplitExclusionGate())->assertSplitAllowed($this->snapshot($identity), 'alice', 'alice', 'split', static fn (): ?bool => throw new \RuntimeException('private recurrence detail'));
	}

	/** @param EventExclusionIdentity|OccurrenceExclusionIdentity|null $identity Single protected identity, or none. @return EventRuleSnapshot Complete operation snapshot over the real codec. */
	private function snapshot(EventExclusionIdentity|OccurrenceExclusionIdentity|null $identity): EventRuleSnapshot {
		$this->raw = $identity === null ? null : (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		return EventRuleDoubles::fromRaw($this, fn (): ?string => $this->raw)->snapshot();
	}

	/** @return Closure(string, string): ?bool The production proof of a split at 30 March. */
	private function proof(): Closure {
		return (new SeriesSplitPolicy($this->createMock(GrantPolicy::class), new AttendeeResolver($this->createMock(IUserManager::class))))->wouldMigrate(SeriesSplitCalendars::CUT);
	}
}
