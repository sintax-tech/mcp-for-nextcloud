<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use PHPUnit\Framework\TestCase;
use Throwable;

/** Scope and room values without any optional Talk class or native side effect. */
final class ConversationScopeScene {
	/** Static fixtures only. */
	private function __construct() {}
	/** @param TestCase $test owner @param list<string>|null|Throwable $items policy answer @return ConversationScope boundary */
	public static function scope(TestCase $test, array|null|Throwable $items): ConversationScope {
		$policy = (new \ReflectionMethod($test, 'createMock'))->invoke($test, GrantPolicy::class);
		$method = $policy->method('scopeItems')->with('alice', 'talk');
		if ($items instanceof Throwable) $method->willThrowException($items);
		else $method->willReturn($items);
		return new ConversationScope($policy);
	}
	/** @param string $token public identity @return Conversation already native-admitted test room */
	public static function room(string $token = 'room1'): Conversation {
		return new Conversation(new class($token) {
			/** @param string $token fixture identity */
			public function __construct(private string $token) {}
			/** @return string public identity */
			public function getToken(): string { return $this->token; }
		}, new \stdClass(), 'Existing conversation');
	}
}
