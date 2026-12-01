<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Support;

use OCA\Mcp\Tests\Integration\Support\ToolReply;
use PHPUnit\Framework\TestCase;

/** Comparing public replies retains protocol errors and nested identities while ignoring only the request correlation id. */
final class ToolReplyTest extends TestCase {
	/** @return void Two different protocol refusals must never collapse into an empty-result fingerprint. */
	public function testRpcErrorsRemainDistinctFromEachOtherAndFromToolRefusals(): void {
		$argument = self::reply(['error' => ['code' => -32602, 'message' => 'Invalid argument: plan_state', 'data' => ['field' => 'plan_state']]]);
		$unknown = self::reply(['error' => ['code' => -32602, 'message' => 'Unknown tool']]);
		$tool = self::reply(['result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Resource not found']]]]);
		self::assertFalse($argument->ok()); self::assertFalse($argument->isError());
		self::assertFalse($tool->ok()); self::assertTrue($tool->isError());
		self::assertNotSame($argument->fingerprint(), $unknown->fingerprint());
		self::assertNotSame($argument->fingerprint(), $tool->fingerprint());
		self::assertNotSame($unknown->fingerprint(), $tool->fingerprint());
	}

	/** @return void Correlation ids vary per call; ids and metadata inside the result or error remain observable. */
	public function testOnlyTheTopLevelRequestIdIsIgnored(): void {
		$payload = ['result' => ['content' => [], 'structuredContent' => ['id' => 7], '_meta' => ['proof' => 'one']]];
		self::assertSame(self::reply($payload, 1)->fingerprint(), self::reply($payload, 2)->fingerprint());
		$changed = $payload; $changed['result']['structuredContent']['id'] = 8;
		self::assertNotSame(self::reply($payload)->fingerprint(), self::reply($changed)->fingerprint());
		$changed = $payload; $changed['result']['_meta']['proof'] = 'two';
		self::assertNotSame(self::reply($payload)->fingerprint(), self::reply($changed)->fingerprint());
		self::assertNotSame(self::reply($payload)->fingerprint(), (new ToolReply(403, ['jsonrpc' => '2.0', 'id' => 1] + $payload, ''))->fingerprint());
	}

	/** @param array<string,mixed> $payload Public result or protocol error. @param int $id Request correlation. @return ToolReply Response with no credentials or native fixture data. */
	private static function reply(array $payload, int $id = 1): ToolReply {
		return new ToolReply(200, ['jsonrpc' => '2.0', 'id' => $id] + $payload, '');
	}
}
