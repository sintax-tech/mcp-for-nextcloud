<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use PHPUnit\Framework\Assert;

/** OAuth negative scenes name the expected refusal layer; malformed confirmations cannot stand in for resource policy. */
final class OAuthRefusal {
	/** Static assertions over a real HTTP reply, never an alternative client or response mapper. */
	private function __construct() {
	}

	/** @param ToolReply $reply Public HTTP response. @param string $message Fixed failure context, without native data or signed state. @return void Demand a tool-level refusal, not a JSON-RPC validation or admission error. */
	public static function tool(ToolReply $reply, string $message = 'Expected a tool refusal'): void {
		Assert::assertFalse($reply->ok(), $message);
		Assert::assertSame(200, $reply->status, $message);
		Assert::assertArrayNotHasKey('error', $reply->body, $message);
		Assert::assertTrue($reply->isError(), $message);
	}

	/** @param ToolReply $reply Public HTTP response. @param int $code Expected protocol error code. @param string $message Fixed failure context. @return void Demand a protocol refusal explicitly, without accepting a successful or tool-error result. */
	public static function rpc(ToolReply $reply, int $code, string $message = 'Expected a JSON-RPC refusal'): void {
		Assert::assertFalse($reply->ok(), $message);
		Assert::assertSame(200, $reply->status, $message);
		Assert::assertArrayNotHasKey('result', $reply->body, $message);
		Assert::assertFalse($reply->isError(), $message);
		Assert::assertSame($code, $reply->body['error']['code'] ?? null, $message);
	}

	/** @param ToolReply $reply Public response to a stale confirmation. @param string $tool Expected write. @param string $previousState State previously approved. @return void Require a new approval plan, never an applied receipt or an unrelated error. */
	public static function replanned(ToolReply $reply, string $tool, string $previousState): void {
		Assert::assertTrue($reply->ok(), 'Expected a new plan without a write');
		$plan = $reply->structured();
		Assert::assertSame(true, $plan['requiresConfirmation'] ?? null, 'The changed state needs new approval');
		Assert::assertSame($tool, $plan['tool'] ?? null, 'The new plan belongs to the same write');
		Assert::assertTrue(is_string($plan['plan_state'] ?? null), 'The new plan has signed state');
		Assert::assertNotSame('', $plan['plan_state'], 'The new plan has nonempty signed state');
		Assert::assertFalse($previousState === '' || hash_equals($previousState, $plan['plan_state']), 'The new plan does not reuse the stale approval');
		Assert::assertArrayNotHasKey('status', $plan, 'A new plan is not an effect receipt');
		Assert::assertArrayNotHasKey('nativeCallAttempted', $plan, 'A new plan is not an attempted write');
	}

	/** @param ToolReply $reply HTTP response. @param string $source Fixed expected refusal reason. @return void A tool-level reason must not be supplied by an unrelated protocol error. */
	public static function toolText(ToolReply $reply, string $source): void {
		self::tool($reply);
		Assert::assertStringContainsString($source, $reply->text(), 'Expected the specific tool refusal');
	}

	/** @param ToolReply $reply HTTP response. @param string $source Fixed expected validation reason. @return void Invalid inputs explicitly expect JSON-RPC -32602 and its specific reason. */
	public static function argument(ToolReply $reply, string $source): void {
		self::rpc($reply, -32602);
		Assert::assertStringContainsString($source, $reply->body['error']['message'] ?? '', 'Expected the specific argument refusal');
	}
}
