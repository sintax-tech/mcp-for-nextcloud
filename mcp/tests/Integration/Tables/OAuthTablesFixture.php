<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Tables;

use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory};
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Official Tables REST setup/readback/cleanup as fresh owners; Basic never calls MCP. */
final class OAuthTablesFixture {
	/** @var array<string,Credential> In-memory native credentials, scoped to the disposable owners. */
	private array $credentials = [];

	/** @param list<string> $owners Only these fresh owners may be observed or cleaned. */
	public function __construct(private array $owners) {
		foreach ($owners as $uid) {
			Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
			$this->credentials[$uid] = LoginFactory::basic($uid);
		}
	}

	/** @param string $uid Owned actor. @param string $method Native method. @param string $path Route after api/1/. @param array<string,mixed> $body Explicit setup data. @return array<string|int,mixed> Fresh native response; bodies never enter exceptions. */
	public function api(string $uid, string $method, string $path, array $body = []): array {
		if (!isset($this->credentials[$uid])) { throw new \RuntimeException('Not an owned Tables actor'); }
		try {
			$reply = Http::request($method, Http::BASE . '/index.php/apps/tables/api/1/' . $path,
				['Authorization: ' . $this->credentials[$uid]->authorization(), 'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'],
				json_encode($body, JSON_THROW_ON_ERROR));
		} catch (\Throwable $error) { throw new \RuntimeException('Native Tables transport failed: ' . $error::class); }
		if ($reply['status'] !== 200) { throw new \RuntimeException('Native Tables request failed: status=' . $reply['status']); }
		$decoded = json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR);
		return $decoded['ocs']['data'] ?? $decoded;
	}

	/** @param string $uid Owned actor. @return list<int> Read-only owner lookup also finds a creation whose receipt was lost. */
	public function ids(string $uid): array {
		if (!isset($this->credentials[$uid])) { throw new \RuntimeException('Not an owned Tables actor'); }
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('id')->from('tables_tables')->where($qb->expr()->eq('ownership', $qb->createNamedParameter($uid)))->orderBy('id')->executeQuery();
		try { return array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN)); }
		finally { $result->closeCursor(); }
	}

	/** @param \Throwable|null $previous Primary failure. @return void Native deletes and absence checks are attempted for every owned table. */
	public function close(?\Throwable $previous): void {
		$failure = null;
		foreach ($this->owners as $uid) {
			try {
				foreach ($this->ids($uid) as $id) {
					try { $this->api($uid, 'DELETE', "tables/$id"); }
					catch (\Throwable $error) { $failure ??= $error; self::record($error); }
				}
				Assert::assertSame([], $this->ids($uid), 'Native Tables cleanup leaves no owned table');
			} catch (\Throwable $error) { $failure ??= $error; self::record($error); }
		}
		if ($previous === null && $failure !== null) { throw $failure; }
	}

	/** @param \Throwable $error Cleanup error. @return void No native contents or auth data is logged. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Tables cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
