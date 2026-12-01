<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Tests\Integration\Support\Http;

/** Framework authentication, administrator membership and CSRF stay enabled on every mutation route. */
final class ItemProtectionSessionHttpTest extends ItemProtectionHttpTestCase {
	/**
	 * Exercise test native session and csrf cannot be bypassed by json parameters.
	 * @return void No value is returned.
	 */
	public function testNativeSessionAndCsrfCannotBeBypassedByJsonParameters(): void {
		$before = $this->policyState();
		$revision = $this->revision();
		$id = bin2hex(random_bytes(16));
		$ref = 'event-admission:' . bin2hex(random_bytes(16));
		$personal = [
			['POST', '/api/my/marks', $this->target('event') + ['expectedRevision' => $revision]],
			['DELETE', '/api/my/marks/' . $id, ['expectedRevision' => $revision]],
			['POST', '/api/my/marks/undo', ['receiptId' => $id]],
			['POST', '/api/my/marks/references', $this->target('occurrence') + ['expectedRevision' => $revision]],
			['DELETE', '/api/my/marks/references/' . $ref, ['expectedRevision' => $revision]],
		];
		$administrative = [
			['POST', '/api/protections/items', ['kind' => 'card', 'identifier' => (string)$this->deck['card'], 'expectedRevision' => $revision]],
			['DELETE', '/api/protections/items/' . $id, ['expectedRevision' => $revision]],
			['POST', '/api/protections/items/undo', ['receiptId' => $id]],
		];
		foreach ([...$personal, ...$administrative] as [$method, $path, $body]) {
			$session = str_starts_with($path, '/api/protections/') ? $this->admin : $this->sessions[0];
			// Keep the real authenticated cookie and forge only the CSRF token. No OCS header or auth-service replacement.
			$session[1] = 'requesttoken: invalid';
			$response = Http::request($method, Http::BASE . '/index.php/apps/mcp' . $path,
				[...$session, 'Accept: application/json', 'Content-Type: application/json', 'Origin: http://localhost'],
				json_encode($body + ['uid' => 'admin'], JSON_THROW_ON_ERROR));
			self::assertSame(412, $response['status']);
			self::assertSame($before, $this->policyState());
		}
		foreach ($administrative as [$method, $path, $body]) {
			$response = $this->api($method, $path, $this->sessions[0], $body + ['uid' => 'admin']);
			self::assertSame(403, $response['status']);
		}
		$foreign = $this->api('GET', '/api/my/marks?uid=' . rawurlencode($this->scene->uid(1)), $this->sessions[0]);
		self::assertSame(['status' => 403, 'json' => ['error' => 'Forbidden']], $foreign);
		foreach (['/api/my/marks', '/api/my/marks/references', '/api/protections/items'] as $path) {
			$response = Http::request('GET', Http::BASE . '/index.php/apps/mcp' . $path, ['Accept: application/json']);
			self::assertContains($response['status'], [401, 403], 'Anonymous access must not redirect or serve a page.');
		}
		self::assertSame($before, $this->policyState());
	}
}
