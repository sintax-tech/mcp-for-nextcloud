<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\OAuth;

use OCA\Mcp\OAuth\Clients\Assertions\TokenClientAuthentication;
use ReflectionClass;

/** Supports public-client endpoint tests that exercise no assertion dependencies. */
final class AssertionTestFixture {
	/** @return TokenClientAuthentication Stub that fails if a public test accidentally exercises client authentication. */
	public static function unusedAuthentication(): TokenClientAuthentication {
		return (new ReflectionClass(TokenClientAuthentication::class))->newInstanceWithoutConstructor();
	}
}
