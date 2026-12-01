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
use Throwable;

/** Scope refusal before an existing OAuth lifecycle; the caller subsequently proves the positive effect after restoration. */
final class OAuthFilesScopeRefusal {
	/** Static assertion over a caller-owned disposable scene. */
	private function __construct() {
	}

	/** @param McpClient $client Endpoint-issued OAuth client. @param string $tool Published Files write. @param array<string,mixed> $arguments Valid intent against native fixture resources. @param array<string,mixed> $absent Same intent with a missing resource identity. @param string $grant Files operation required by this exact scene. @param Closure():mixed $snapshot Native files, metadata and app rows affected by the intent. @return void Refuse both phases as absent, restore scope/grant exactly, and leave the caller to run its explicit positive lifecycle. */
	public static function check(McpClient $client, string $tool, array $arguments, array $absent, string $grant, Closure $snapshot): void {
		$uid = $client->uid();
		$policy = Server::get(GrantPolicy::class);
		$values = Server::get(IConfig::class)->getUserValueForUsers('mcp', 'grant_files_' . $grant, [$uid]);
		$previous = $values[$uid] ?? null;
		$failure = null;
		try {
			$policy->setGrant($uid, 'files', $grant, true);
			$before = $snapshot();
			$plan = $client->tool($tool, $arguments);
			Assert::assertTrue($plan->ok(), $plan->describe());
			Assert::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $tool . ': positive admission precedes scope restriction');
			Assert::assertSame($before, $snapshot(), $tool . ': the admitted preview remains read-only');
			$confirmation = ['confirm' => true];
			foreach (['plan_state', 'file_state'] as $key) { if (isset($plan->structured()[$key])) { $confirmation[$key] = $plan->structured()[$key]; } }
			(new OAuthResourceScopes($uid))->run(function (OAuthResourceScopes $scopes) use ($client, $tool, $arguments, $absent, $snapshot, $before, $confirmation): void {
				$scopes->set('files', []);
				foreach ([[], $confirmation] as $phase) {
					$denied = $client->tool($tool, $arguments + $phase);
					$missing = $client->tool($tool, $absent + $phase);
					Assert::assertTrue($denied->isError(), $tool . ': scope refuses an otherwise admitted native target');
					Assert::assertTrue($missing->isError(), $tool . ': missing target is an independent refusal control');
					Assert::assertSame($missing->fingerprint(), $denied->fingerprint(), $tool . ': hidden and absent resources are indistinguishable');
					Assert::assertSame($missing->body['error'] ?? null, $denied->body['error'] ?? null);
					Assert::assertSame($before, $snapshot(), $tool . ': neither phase changes native state or app persistence');
				}
			});
			Assert::assertSame($before, $snapshot(), $tool . ': restoration itself has no domain effect');
		} catch (Throwable $error) { $failure = $error; throw $error; }
		finally {
			try {
				$previous === null ? Server::get(PolicyWriter::class)->resetOverride($uid, 'files', $grant) : $policy->setGrant($uid, 'files', $grant, $previous === '1');
				$restored = Server::get(IConfig::class)->getUserValueForUsers('mcp', 'grant_files_' . $grant, [$uid]);
				Assert::assertSame($previous, $restored[$uid] ?? null, 'Restore the exact original grant override, including absence');
			} catch (Throwable $cleanup) {
				if ($failure === null) { throw $cleanup; }
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Files scope grant cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
		}
	}
}
