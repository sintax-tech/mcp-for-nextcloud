<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;

/** Deliberate native admission, owner revocation and atomic single-use admin consumption through the actual routes. */
final class OccurrenceReferencesHttpTest extends ItemProtectionHttpTestCase {
	/**
	 * Exercise test owner reference can be revoked but never used by another owner.
	 * @return void No value is returned.
	 */
	public function testOwnerReferenceCanBeRevokedButNeverUsedByAnotherOwner(): void {
		self::assertTrue((new EventRuleActivation())->isActive(), 'Joint activation commit only.');
		$missing = $this->target('occurrence');
		$missing['objectUri'] = 'absent-' . bin2hex(random_bytes(8)) . '.ics';
		$denied = $this->refused('POST', '/api/my/marks/references', $this->sessions[0],
			$this->target('occurrence', 3) + ['expectedRevision' => $this->revision()]);
		self::assertSame($denied, $this->refused('POST', '/api/my/marks/references', $this->sessions[0],
			$missing + ['expectedRevision' => $this->revision()]));
		$issued = $this->issue();
		$listed = $this->references();
		self::assertCount(1, $listed['items']);
		self::assertSame($issued['reference'], $listed['items'][0]['reference']);
		self::assertSame($this->events[0]['uid'], $listed['items'][0]['uid']);
		self::assertSame('instant:20300102T100000Z', $listed['items'][0]['rid']);
		self::assertSame([], $this->references(1)['items']);
		self::assertSame([], $this->marks()['items'], 'Issuing an admin admission reference never creates a personal mark.');

		$foreign = $this->refused('DELETE', '/api/my/marks/references/' . rawurlencode($issued['reference']), $this->sessions[1],
			['expectedRevision' => $this->revision()]);
		$unknown = 'event-admission:' . bin2hex(random_bytes(16));
		self::assertSame($foreign, $this->refused('DELETE', '/api/my/marks/references/' . rawurlencode($unknown), $this->sessions[1],
			['expectedRevision' => $this->revision()]));
		$this->refused('POST', '/api/my/marks/undo', $this->sessions[0], ['receiptId' => $issued['reference']]);
		$response = $this->api('DELETE', '/api/my/marks/references/' . rawurlencode($issued['reference']), $this->sessions[0],
			['expectedRevision' => $this->revision()]);
		self::assertSame(200, $response['status']);
		self::assertSame(['changed', 'revision'], self::keys($response['json']));
		self::assertTrue($response['json']['changed']);
		self::assertSame($this->revision(), $response['json']['revision']);
		self::assertSame([], $this->references()['items']);
		$this->refused('POST', '/api/protections/items', $this->admin,
			['kind' => 'occurrence', 'identifier' => $issued['reference'], 'expectedRevision' => $this->revision()]);
	}

	/**
	 * Exercise test admin consumption undo does not resurrect the reference.
	 * @return void No value is returned.
	 */
	public function testAdminConsumptionUndoDoesNotResurrectTheReference(): void {
		self::assertTrue((new EventRuleActivation())->isActive());
		$native = $this->nativeEvent();
		$before = $this->directory();
		$issued = $this->issue();
		$consumed = $this->mutate('POST', '/api/protections/items', $this->admin,
			['kind' => 'occurrence', 'identifier' => $issued['reference'], 'expectedRevision' => $this->revision()]);
		$this->assertOpaque($consumed);
		self::assertStringNotContainsString($issued['reference'], json_encode($consumed, JSON_THROW_ON_ERROR));
		self::assertSame([], $this->references()['items']);
		$protected = $this->directory();
		self::assertSame($before['totalRules'] + 1, $protected['totalRules']);
		self::assertTrue($this->candidate('occurrence')['protectedByAdministrator']);
		self::assertFalse($this->candidate('occurrence', 1)['protectedByAdministrator']);
		$this->refused('DELETE', '/api/my/marks/references/' . rawurlencode($issued['reference']), $this->sessions[0],
			['expectedRevision' => $this->revision()]);

		$undo = $this->mutate('POST', '/api/protections/items/undo', $this->admin, ['receiptId' => $consumed['receiptId']], false);
		$this->assertOpaque($undo);
		self::assertSame($before['entries'], $this->directory()['entries']);
		self::assertSame([], $this->references()['items'], 'Undo restores only rules, never admission references.');
		self::assertFalse($this->candidate('occurrence')['protectedByAdministrator']);
		$reused = $this->refused('POST', '/api/protections/items', $this->admin,
			['kind' => 'occurrence', 'identifier' => $issued['reference'], 'expectedRevision' => $this->revision()]);
		self::assertSame($reused, $this->refused('POST', '/api/protections/items', $this->admin,
			['kind' => 'occurrence', 'identifier' => 'event-admission:' . bin2hex(random_bytes(16)), 'expectedRevision' => $this->revision()]));
		self::assertSame($native, $this->nativeEvent());
	}

	/** @return array<string,mixed> Explicit owner request; no personal mark id or receipt is promoted. */
	private function issue(): array {
		$response = $this->api('POST', '/api/my/marks/references', $this->sessions[0],
			$this->target('occurrence') + ['expectedRevision' => $this->revision()]);
		self::assertSame(200, $response['status']);
		self::assertSame(['expiresAt', 'reference', 'revision'], self::keys($response['json']));
		self::assertMatchesRegularExpression('/^event-admission:[0-9a-f]{32}$/D', $response['json']['reference']);
		self::assertIsInt($response['json']['expiresAt']);
		self::assertGreaterThan(time(), $response['json']['expiresAt']);
		self::assertSame($this->revision(), $response['json']['revision']);
		return $response['json'];
	}

	/**
	 * @return array<string,mixed> Only the issuer's active references, with the same-snapshot revision.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 */
	private function references(int $index = 0): array {
		$response = $this->api('GET', '/api/my/marks/references', $this->sessions[$index]);
		self::assertSame(200, $response['status']);
		self::assertSame($this->revision(), $response['json']['revision']);
		self::assertLessThanOrEqual(50, count($response['json']['items']));
		return $response['json'];
	}
}
