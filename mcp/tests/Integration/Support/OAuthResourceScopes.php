<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use Closure;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCP\Server;
use PHPUnit\Framework\Assert;
use Throwable;

/** Native policy fixture for one disposable OAuth actor; preserves unrestricted versus explicitly empty scopes. */
final class OAuthResourceScopes {
	/** @var array<string,list<string>|null> Original effective item sets, including absent modules. */
	private array $saved = [];

	/** @param string $uid Fresh account created and deleted by OAuthAccountTestCase. */
	public function __construct(private string $uid) {
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
	}

	/** @param string $module Registered scope family. @param list<string>|null $items Native resource identities, or unrestricted. @return void Persist through the shipped policy writer, never directly through SQL/mappers. */
	public function set(string $module, ?array $items): void {
		if (!array_key_exists($module, $this->saved)) { $this->saved[$module] = $this->read($module); }
		$this->write($module, $items);
	}

	/** @param Closure(self):void $action OAuth calls and independent native observations. @return void Restore each module independently without masking the original scenario error. */
	public function run(Closure $action): void {
		$failure = null;
		try { $action($this); }
		catch (Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			foreach ($this->saved as $module => $items) {
				try {
					$this->write($module, $items);
					Assert::assertSame($items, $this->read($module), 'The original scope mode and identities must be restored');
				} catch (Throwable $cleanup) {
					$failure ??= $cleanup;
					@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 scope cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
				}
			}
			$this->saved = [];
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param string $module Scope family. @return list<string>|null Stored items, with null representing no mode row. */
	private function read(string $module): ?array {
		return Server::get(ResourceScopeMapper::class)->forModule($this->uid, $module)['items'] ?? null;
	}

	/** @param string $module Scope family. @param list<string>|null $items Exact requested item set. @return void Use the current revision once; conflicts are errors, never retried. */
	private function write(string $module, ?array $items): void {
		Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', $this->uid, $module, $items);
	}
}
