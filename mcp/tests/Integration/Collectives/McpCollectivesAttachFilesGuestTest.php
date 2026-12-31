<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Collectives;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Guests\GuestTestSupport;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Group;

/** A guest account and the list of attachments: the apps Guests allows and the members of the collective both decide. */
#[Group('collectives')]
final class McpCollectivesAttachFilesGuestTest extends IntegrationTestCase {
	use GuestTestSupport {
		setUpBeforeClass as private createGuest;
		tearDownAfterClass as private removeGuest;
	}

	private const GUEST = 'mcp-it-lt3-guest';
	private const TOOL = 'collectives_attach_files';

	/** @return void the guest exists only in a cell with Collectives */
	public static function setUpBeforeClass(): void {
		if (getenv('MCP_IT_WITH_COLLECTIVES') !== '1') {
			self::markTestSkipped('Collectives cell only (MCP_IT_WITH_COLLECTIVES=1)');
		}
		self::createGuest();
	}

	/** @return void removes the guest this class created */
	public static function tearDownAfterClass(): void {
		if (getenv('MCP_IT_WITH_COLLECTIVES') === '1') {
			self::removeGuest();
		}
	}

	/** @param GrantPolicy $policy policy of the disposable container @return void the guest holds every grant the tool needs */
	protected static function grantGuestControls(GrantPolicy $policy): void {
		$policy->setGrant(self::GUEST, 'files', 'read', true);
		$policy->setGrant(self::GUEST, 'collectives', 'edit', true);
	}

	/** @return void without Collectives among the apps of guests the tool is refused; with it, a page of others answers like a missing one */
	public function testAGuestReachesNoPageOfOthers(): void {
		$call = ['page_id' => 999999999, 'collective_id' => 999999999, 'files' => [['source_path' => '/any.png']]];
		$client = $this->mcp('bearer');
		$this->guests(['usewhitelist' => 'yes', 'whitelist' => 'files_sharing,activity,mcp']);
		$blocked = $client->tool(self::TOOL, $call);
		$this->assertFalse($blocked->ok(), $blocked->describe());
		$this->guests(['usewhitelist' => 'yes', 'whitelist' => 'files_sharing,activity,mcp,collectives']);
		$missing = $client->tool(self::TOOL, $call);
		$this->assertTrue($missing->isError(), $missing->describe());
		$this->assertNotSame($blocked->fingerprint(), $missing->fingerprint());
		$real = $client->tool(self::TOOL, ['collective_id' => (int)$this->collective(), 'page_id' => 1] + $call);
		$this->assertSame($missing->fingerprint(), $real->fingerprint());
	}

	/** @return int id of the provisioned collective, read natively */
	private function collective(): int {
		$query = $this->official()->getQueryBuilder();
		return (int)$query->select('id')->from('collectives')->setMaxResults(1)->executeQuery()->fetchOne();
	}
}
