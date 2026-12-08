<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Status;

use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\UserStatus\Db\UserStatusMapper;
use OCP\AppFramework\Db\DoesNotExistException;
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
		$failure = null;
		try {
			$tokens = $session->authorize();
			$client = $session->mcp($tokens);
			(new OAuthWriteLifecycle($this->uid, $client))->confirm($tool, $arguments, 'status', 'edit',
				fn (): array => [$this->native($this->uid), $this->native(Fixtures::BOB)]);
			self::assertSame($expected, $this->native($this->uid)[$field]);
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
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
