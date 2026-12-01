<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Status;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\UserStatus\Db\UserStatusMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/** Q3: real consent/PKCE Bearer, denied grant, preview, revocation before effect and native actor-only readback. */
final class StatusOAuthHttpTest extends OAuthAccountTestCase {
	/** @return iterable<string,array{string,array<string,string>,string,string}> Tool, input and native field/value. */
	public static function writes(): iterable {
		yield 'type' => ['status_set_type', ['status' => 'away'], 'status', 'away'];
		yield 'message' => ['status_set_message', ['message' => 'Q3 OAuth fixture'], 'message', 'Q3 OAuth fixture'];
	}

	/**
	 * Native mapper cleanup touches only this disposable actor, including its possible temporary backup row.
	 * @return void
	 */
	protected function tearDown(): void {
		try {
			if ($this->uid !== '') {
				$mapper = Server::get(UserStatusMapper::class);
				foreach ([false, true] as $backup) {
					try {
						$mapper->delete($mapper->findByUserId($this->uid, $backup));
					} catch (DoesNotExistException) {
						// A write need not have created either row.
					}
				}
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @param string $tool One of the existing status writes.
	 * @param array<string,string> $arguments Exact intended change.
	 * @param string $field Native field that must reflect the effect.
	 * @param string $expected Its expected stored value.
	 * @return void
	 */
	#[DataProvider('writes')]
	public function testOAuthWriteRevalidatesTheGrantAndChangesOnlyItsActor(string $tool, array $arguments, string $field, string $expected): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$policy = Server::get(GrantPolicy::class);
		$overrides = Server::get(IConfig::class)->getUserValueForUsers('mcp', 'grant_status_edit', [$this->uid]);
		$previous = $overrides[$this->uid] ?? null;
		try {
			$tokens = $session->authorize();
			$client = $session->mcp($tokens);
			$policy->setGrant($this->uid, 'status', 'edit', false);
			$before = $this->native($this->uid);
			$other = $this->native(Fixtures::BOB);
			self::assertFalse($client->tool($tool, $arguments + ['confirm' => true])->ok(), 'No write without status.edit');
			self::assertSame($before, $this->native($this->uid));
			$policy->setGrant($this->uid, 'status', 'edit', true);
			$plan = $client->tool($tool, $arguments);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation']);
			self::assertSame($before, $this->native($this->uid), 'Preview is not the effect');
			$policy->setGrant($this->uid, 'status', 'edit', false);
			self::assertFalse($client->tool($tool, $arguments + ['confirm' => true])->ok(), 'Revoked after preview');
			self::assertSame($before, $this->native($this->uid));
			$policy->setGrant($this->uid, 'status', 'edit', true);
			$written = $client->tool($tool, $arguments + ['confirm' => true]);
			self::assertTrue($written->ok(), $written->describe());
			self::assertSame($expected, $this->native($this->uid)[$field]);
			self::assertSame($other, $this->native(Fixtures::BOB), 'The authenticated actor cannot change Bob');
		} finally {
			try {
				$previous === null ? Server::get(PolicyWriter::class)->resetOverride($this->uid, 'status', 'edit')
					: $policy->setGrant($this->uid, 'status', 'edit', $previous === '1');
			} finally {
				$session->close();
			}
		}
	}

	/**
	 * @param string $uid Actor whose native configured row is read; never a tool receipt as its own oracle.
	 * @return array{user:string,status:string,message:?string,clearAt:?int}|null Selected native fields, or absence.
	 */
	private function native(string $uid): ?array {
		try {
			$row = Server::get(UserStatusMapper::class)->findByUserId($uid, false);
			return ['user' => $row->getUserId(), 'status' => $row->getStatus(), 'message' => $row->getCustomMessage(), 'clearAt' => $row->getClearAt()];
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
