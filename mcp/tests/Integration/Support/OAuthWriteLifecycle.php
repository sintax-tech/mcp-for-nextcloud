<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Admission and confirmation protocol around a domain's independent native snapshot; never an effect oracle. */
final class OAuthWriteLifecycle {
	/**
	 * @param string $uid Disposable actor whose grants are changed and restored.
	 * @param McpClient $client Client initialized with the access token returned by HTTP consent/PKCE.
	 */
	public function __construct(private string $uid, private McpClient $client) {
	}

	/**
	 * The lifecycle of a write that declared `requiresConfirmation: false`: denied and revoked calls must preserve
	 * the same native state as before, and the one authorized call has the effect itself — no plan, no confirm
	 * argument, no interactive reply.
	 *
	 * @param string $tool Published write name.
	 * @param array<string,mixed> $arguments Exact change, without confirm or plan_state.
	 * @param string $module Grant module.
	 * @param string $operation Grant operation.
	 * @param Closure():mixed $snapshot Native state of the affected resources, also covering the other actor if relevant.
	 * @return ToolReply Successful effect receipt; the caller must verify its native effect separately.
	 */
	public function send(string $tool, array $arguments, string $module, string $operation, Closure $snapshot): ToolReply {
		$policy = Server::get(GrantPolicy::class);
		$key = 'grant_' . $module . '_' . $operation;
		$overrides = Server::get(IConfig::class)->getUserValueForUsers('mcp', $key, [$this->uid]);
		$previous = $overrides[$this->uid] ?? null;
		$before = $snapshot();
		try {
			$unknown = $this->client->tool('q3_nonexistent_write');
			OAuthRefusal::rpc($unknown, -32602);
			Assert::assertSame('Unknown tool', $unknown->body['error']['message'] ?? null);
			$policy->setGrant($this->uid, $module, $operation, false);
			$denied = $this->client->tool($tool, $arguments);
			OAuthRefusal::rpc($denied, -32602, $tool . ': denied grant');
			Assert::assertSame($unknown->fingerprint(), $denied->fingerprint());
			Assert::assertSame($unknown->body['error'], $denied->body['error'] ?? null, $tool . ': denied as an unknown tool');
			Assert::assertSame($before, $snapshot(), $tool . ': denied call has no native effect');
			$policy->setGrant($this->uid, $module, $operation, true);
			$done = $this->client->tool($tool, $arguments);
			Assert::assertTrue($done->ok(), $done->describe());
			Assert::assertArrayNotHasKey('requiresConfirmation', $done->structured(), $tool . ': an immediate write answers no plan');
			return $done;
		} finally {
			$previous === null ? Server::get(PolicyWriter::class)->resetOverride($this->uid, $module, $operation)
				: $policy->setGrant($this->uid, $module, $operation, $previous === '1');
		}
	}

	/**
	 * Denied and revoked calls must preserve the same native state as the preview. Only one authorized effect follows.
	 * @param string $tool Published write name.
	 * @param array<string,mixed> $arguments Exact change and any shared acknowledgement, without confirm or plan_state.
	 * @param string $module Grant module.
	 * @param string $operation Grant operation.
	 * @param Closure():mixed $snapshot Native state of the affected resources, also covering the other actor if relevant.
	 * @return ToolReply Successful effect receipt; the caller must verify its native effect separately.
	 */
	public function confirm(string $tool, array $arguments, string $module, string $operation, Closure $snapshot): ToolReply {
		$policy = Server::get(GrantPolicy::class);
		$key = 'grant_' . $module . '_' . $operation;
		$overrides = Server::get(IConfig::class)->getUserValueForUsers('mcp', $key, [$this->uid]);
		$previous = $overrides[$this->uid] ?? null;
		$before = $snapshot();
		try {
			$unknown = $this->client->tool('q3_nonexistent_write');
			OAuthRefusal::rpc($unknown, -32602);
			Assert::assertSame('Unknown tool', $unknown->body['error']['message'] ?? null);
			$policy->setGrant($this->uid, $module, $operation, false);
			$denied = $this->client->tool($tool, $arguments + ['confirm' => true]);
			OAuthRefusal::rpc($denied, -32602, $tool . ': denied grant');
			Assert::assertSame($unknown->fingerprint(), $denied->fingerprint());
			Assert::assertSame($unknown->body['error'], $denied->body['error'] ?? null, $tool . ': denied as an unknown tool');
			Assert::assertSame($before, $snapshot(), $tool . ': denied call has no native effect');
			$policy->setGrant($this->uid, $module, $operation, true);
			$plan = $this->client->tool($tool, $arguments);
			Assert::assertTrue($plan->ok(), $plan->describe());
			Assert::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $tool . ': separate confirmation');
			Assert::assertSame($before, $snapshot(), $tool . ': preview has no native effect');
			$confirmation = ['confirm' => true];
			foreach (['plan_state', 'file_state'] as $field) {
				if (isset($plan->structured()[$field])) {
					$confirmation[$field] = $plan->structured()[$field];
				}
			}
			$policy->setGrant($this->uid, $module, $operation, false);
			$revoked = $this->client->tool($tool, $arguments + $confirmation);
			OAuthRefusal::rpc($revoked, -32602, $tool . ': grant revoked after preview');
			Assert::assertSame($unknown->fingerprint(), $revoked->fingerprint());
			Assert::assertSame($unknown->body['error'], $revoked->body['error'] ?? null, $tool . ': revoked as an unknown tool');
			Assert::assertSame($before, $snapshot(), $tool . ': revoked call has no native effect');
			$policy->setGrant($this->uid, $module, $operation, true);
			$plan = $this->client->tool($tool, $arguments);
			Assert::assertTrue($plan->ok(), $plan->describe());
			Assert::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
			Assert::assertSame($before, $snapshot(), $tool . ': a fresh preview after restoring the grant still writes nothing');
			$confirmation = ['confirm' => true];
			foreach (['plan_state', 'file_state'] as $field) {
				if (isset($plan->structured()[$field])) {
					$confirmation[$field] = $plan->structured()[$field];
				}
			}
			$done = $this->client->tool($tool, $arguments + $confirmation);
			Assert::assertTrue($done->ok(), $done->describe());
			return $done;
		} finally {
			$previous === null ? Server::get(PolicyWriter::class)->resetOverride($this->uid, $module, $operation)
				: $policy->setGrant($this->uid, $module, $operation, $previous === '1');
		}
	}
}
