<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Forms;

use OCP\Server;

/** Native OCS fixture/readback only; Basic credentials never execute MCP and native response bodies never enter errors. */
final class OAuthFormsFixture {
	/** Native HTTP client keeps its generated credentials in memory only. */
	private FormsApiScene $native;

	/** @param list<string> $owners Only disposable owners whose complete Forms resources this fixture may clean. */
	public function __construct(private array $owners) {
		foreach ($owners as $uid) {
			if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) {
				throw new \RuntimeException('Forms OAuth fixture requires disposable owners');
			}
		}
		$this->native = new FormsApiScene();
	}

	/** @param string $uid Native fixture owner. @param string $method HTTP method. @param string $path Native Forms v3 route. @param array<string,mixed> $body Explicit fixture change. @return mixed Native data; hashes/links remain in memory. */
	public function api(string $uid, string $method, string $path, array $body = []): mixed {
		if (!in_array($uid, $this->owners, true)) { throw new \RuntimeException('Not an owned Forms fixture actor'); }
		try { return $this->native->api($uid, $method, $path, $body); }
		catch (\Throwable $error) {
			// FormsApiScene includes the native body in an exception. A body may contain a link/hash credential.
			throw new \RuntimeException('Native Forms request failed: ' . $error::class . ' (code ' . (int)$error->getCode() . ')');
		}
	}

	/** @param string $uid Disposable owner. @return list<int> Native owner lookup includes creations even if a receipt was lost. */
	public function ids(string $uid): array {
		if (!in_array($uid, $this->owners, true)) { throw new \RuntimeException('Not an owned Forms fixture actor'); }
		$ids = array_map(static fn ($form): int => (int)$form->getId(), Server::get(\OCA\Forms\Db\FormMapper::class)->findAllByOwnerId($uid));
		sort($ids);
		return $ids;
	}

	/** @param \Throwable|null $previous Primary test failure. @return void Attempt native deletion of every owned form; retain an earlier error and log only class/code. */
	public function close(?\Throwable $previous): void {
		$failure = null;
		foreach ($this->owners as $uid) {
			try {
				foreach ($this->ids($uid) as $id) {
					try { $this->api($uid, 'DELETE', "forms/$id"); }
					catch (\Throwable $error) { $failure ??= $error; self::record($error); }
				}
			} catch (\Throwable $error) { $failure ??= $error; self::record($error); }
		}
		if ($previous === null && $failure !== null) { throw $failure; }
	}

	/** @param \Throwable $error Cleanup failure. @return void No native object, response body or auth material is logged. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Forms cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
