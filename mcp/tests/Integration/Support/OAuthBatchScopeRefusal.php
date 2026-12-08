<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use Closure;
use OCP\Files\Folder;
use PHPUnit\Framework\Assert;
use Throwable;

/** The two batch operations retain their published refusal shapes while hidden and missing nodes remain indistinguishable. */
final class OAuthBatchScopeRefusal {
	/** Static assertions before each existing positive OAuth batch lifecycle. */
	private function __construct() {
	}

	/** @param McpClient $client Granted OAuth caller. @param array<string,mixed> $arguments Existing native sources and prospective destinations. @param Closure():mixed $snapshot Both native trees and batch persistence. @return void A refused preview plans zero moves; confirmation never creates a record or directory. */
	public static function move(McpClient $client, array $arguments, Closure $snapshot): void {
		$before = $snapshot();
		$positive = $client->tool('files_move_batch', $arguments);
		Assert::assertTrue($positive->ok(), $positive->describe());
		Assert::assertTrue($positive->structured()['ok']);
		Assert::assertSame($before, $snapshot());
		$absent = ['mkdirs' => ['/q3-scope-missing/out'], 'moves' => []];
		foreach ($arguments['moves'] as $i => $_) { $absent['moves'][] = ['from' => '/q3-scope-missing/' . $i . '.txt', 'to' => '/q3-scope-missing/out/' . $i . '.txt']; }
		(new OAuthResourceScopes($client->uid()))->run(function (OAuthResourceScopes $scopes) use ($client, $arguments, $absent, $snapshot, $before): void {
			$scopes->set('files', []);
			$blocked = $client->tool('files_move_batch', $arguments);
			$missing = $client->tool('files_move_batch', $absent);
			Assert::assertTrue($blocked->ok());
			Assert::assertTrue($missing->ok());
			$plan = $blocked->structured();
			Assert::assertFalse($plan['ok']);
			Assert::assertSame(0, $plan['summary']['planned']);
			Assert::assertSame([], $plan['moves']);
			Assert::assertCount(count($arguments['moves']), $plan['denied']);
			foreach ($plan['denied'] as $denied) { Assert::assertSame('Resource not found in Nextcloud.', $denied['reason']); }
			Assert::assertSame(self::withoutSubmittedPaths($missing->structured(), $absent), self::withoutSubmittedPaths($plan, $arguments));
			Assert::assertSame(self::envelope($missing, $absent), self::envelope($blocked, $arguments), 'The whole public envelope differs only by caller-submitted paths');
			Assert::assertSame($before, $snapshot());
			$blocked = $client->tool('files_move_batch', $arguments + ['confirm' => true]);
			$missing = $client->tool('files_move_batch', $absent + ['confirm' => true]);
			OAuthRefusal::tool($blocked);
			OAuthRefusal::tool($missing);
			Assert::assertSame($missing->fingerprint(), $blocked->fingerprint());
			Assert::assertSame($missing->body['error'] ?? null, $blocked->body['error'] ?? null);
			Assert::assertSame($before, $snapshot(), 'A rejected batch must not create files, directories or persistence');
		});
	}

	/** @param McpClient $client Granted OAuth caller. @param int $id Same owned batch in both cohorts. @param Folder $root Native actor root. @param string $relative Existing batch target. @param string $parked Relative fixture parking path, not a tool destination. @param Closure():mixed $snapshot Native trees and all relevant rows. @param Closure():mixed $records App records that must stay identical even during native fixture moves. @return void Compare hidden versus removed node, then restore the fixture once before the caller's positive undo. */
	public static function undo(McpClient $client, int $id, Folder $root, string $relative, string $parked, Closure $snapshot, Closure $records): void {
		$identity = ['batch_id' => $id];
		$before = $snapshot();
		$positive = $client->tool('files_undo_batch', $identity);
		Assert::assertTrue($positive->ok(), $positive->describe());
		Assert::assertTrue($positive->structured()['ok']);
		Assert::assertSame($before, $snapshot());
		$nativeId = (int)$root->get($relative)->getId();
		$bytes = $root->get($relative)->getContent();
		Assert::assertFalse($root->nodeExists($parked));
		$stored = $records();
		(new OAuthResourceScopes($client->uid()))->run(function (OAuthResourceScopes $scopes) use ($client, $identity, $root, $relative, $parked, $snapshot, $records, $stored, $nativeId, $bytes): void {
			$scopes->set('files', []);
			$before = $snapshot();
			$hidden = [];
			foreach ([[], ['confirm' => true]] as $i => $phase) {
				$hidden[$i] = $client->tool('files_undo_batch', $identity + $phase);
				OAuthRefusal::tool($hidden[$i]);
				Assert::assertSame('This batch can no longer be undone because one of its items is not available to the MCP tools. Nothing was undone.', $hidden[$i]->text());
				Assert::assertSame($before, $snapshot());
			}
			$failure = null;
			try {
				NativeActorContext::run($client->uid(), fn () => $root->get($relative)->move($root->getPath() . '/' . $parked));
				Assert::assertFalse($root->nodeExists($relative));
				Assert::assertSame($nativeId, (int)$root->get($parked)->getId());
				Assert::assertSame($stored, $records(), 'The missing-node cohort retains exactly the same batch record');
				$absentBefore = $snapshot();
				foreach ([[], ['confirm' => true]] as $i => $phase) {
					$missing = $client->tool('files_undo_batch', $identity + $phase);
					OAuthRefusal::tool($missing);
					Assert::assertSame($hidden[$i]->fingerprint(), $missing->fingerprint(), 'Same batch: hidden and removed node must not be distinguishable');
					Assert::assertSame($hidden[$i]->body['error'] ?? null, $missing->body['error'] ?? null);
					Assert::assertSame($absentBefore, $snapshot());
				}
			} catch (Throwable $error) { $failure = $error; throw $error; }
			finally {
				try {
					if ($root->nodeExists($parked)) {
						Assert::assertFalse($root->nodeExists($relative), 'Never overwrite another file during native fixture restoration');
						NativeActorContext::run($client->uid(), fn () => $root->get($parked)->move($root->getPath() . '/' . $relative));
					}
					Assert::assertSame($nativeId, (int)$root->get($relative)->getId());
					Assert::assertSame($bytes, $root->get($relative)->getContent());
					Assert::assertSame($stored, $records());
				} catch (Throwable $cleanup) {
					if ($failure === null) { throw $cleanup; }
					@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 batch scope fixture cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
				}
			}
		});
	}

	/** @param array<string,mixed> $plan Public structured preview. @param array<string,mixed> $arguments Its submitted paths. @return array<string,mixed> Remove only path values supplied by the caller; retain every other observable field. */
	private static function withoutSubmittedPaths(array $plan, array $arguments): array {
		$paths = $arguments['mkdirs'] ?? [];
		foreach ($arguments['moves'] as $move) { $paths[] = $move['from']; $paths[] = $move['to']; }
		$strip = static function (array $data) use (&$strip, $paths): array {
			foreach ($data as $key => $value) {
				if (in_array($key, ['from', 'to', 'path'], true) && is_string($value) && in_array($value, $paths, true)) { unset($data[$key]); }
				elseif (is_array($value)) { $data[$key] = $strip($value); }
			}
			return $data;
		};
		return $strip($plan);
	}

	/** @param ToolReply $reply Complete preview response. @param array<string,mixed> $arguments Its submitted paths. @return string Preserve every envelope field and refusal layer, normalizing only exact path fields and their bold caller echoes in the rendered plan. */
	private static function envelope(ToolReply $reply, array $arguments): string {
		$paths = $arguments['mkdirs'] ?? [];
		foreach ($arguments['moves'] as $move) { $paths[] = $move['from']; $paths[] = $move['to']; }
		$normalize = static function (array $data) use (&$normalize, $paths): array {
			foreach ($data as $key => $value) {
				if (is_array($value)) { $data[$key] = $normalize($value); }
				elseif (is_string($value)) {
					if (in_array($key, ['from', 'to', 'path'], true) && in_array($value, $paths, true)) { $data[$key] = '<submitted path>'; }
					elseif ($key === 'text') {
						foreach ($paths as $path) { $value = str_replace('**' . $path . '**', '**<submitted path>**', $value); }
						$data[$key] = $value;
					}
				}
			}
			return $data;
		};
		return (new ToolReply($reply->status, $normalize($reply->body), ''))->fingerprint();
	}
}
