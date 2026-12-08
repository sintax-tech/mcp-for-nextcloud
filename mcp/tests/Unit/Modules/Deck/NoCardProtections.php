<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot, CardRuleConfig, CardRuleEnforcement};
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Explicit empty official policy for legacy fixtures; production has no permissive default. */
final class NoCardProtections implements CardProtections {
	private CardRuleEnforcement $inner;
	/** @param TestCase $test Native config double owner. */
	public function __construct(?TestCase $test = null) {
		$config = $test === null
			? (new \ReflectionMethod(TestCase::class, 'createStub'))->invoke(null, IAppConfig::class)
			: (new \ReflectionMethod($test, 'createMock'))->invoke($test, IAppConfig::class);
		$config->method('hasKey')->willReturn(false);
		$this->inner = new CardRuleEnforcement(new CardRuleConfig($config));
	}
	/** {@inheritDoc} */
	public function snapshot(): CardProtectionSnapshot { return $this->inner->snapshot(); }
}
