<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use Closure;
use OCA\Mcp\Access\Excluding\Events\{EventRuleConfig, EventRuleDocument, EventRuleEnforcement, EventRuleRegistry};
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Explicit official-config boundary for legacy Calendar assemblies, never a production bypass or a second policy engine. */
final class EventRuleDoubles {
	/** Static test assembly only. */
	private function __construct() {}

	/** @param TestCase $test Owning test. @return EventRuleEnforcement Real codec/reader over actual key absence in this fixture. */
	public static function empty(TestCase $test): EventRuleEnforcement { return self::fromRaw($test, static fn () => null); }

	/** @param TestCase $test Owning test. @param Closure():?string $raw Current strict raw policy or actual absence.
	 * @return EventRuleEnforcement Real operation reader, complete series/occurrence registry and official config API.
	 */
	public static function fromRaw(TestCase $test, Closure $raw): EventRuleEnforcement {
		$config = (new \ReflectionMethod($test, 'createMock'))->invoke($test, IAppConfig::class);
		$config->method('hasKey')->willReturnCallback(static fn () => $raw() !== null);
		$config->method('getValueString')->willReturnCallback(static fn () => $raw() ?? '');
		return new EventRuleEnforcement(new EventRuleConfig($config, new EventRuleDocument(EventRuleRegistry::calendar())));
	}
}
