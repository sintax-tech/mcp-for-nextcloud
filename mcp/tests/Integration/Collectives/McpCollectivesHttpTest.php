<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Collectives;

use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Mcp\Access\FileTypes\FileWritePolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Credential;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Collectives tools over the real MCP endpoint, with an app password, against the pinned Collectives release of
 * the cell (ci/collectives/cell.sh): the native page service is reached from an MCP request, outside any Collectives
 * controller, for the same account the session holds. Each write is planned, confirmed and then read back through the
 * tools, so what is asserted is what Collectives stored.
 */
#[Group('collectives')]
final class McpCollectivesHttpTest extends IntegrationTestCase {
	/** @var array<string, Credential> app passwords by account, never printed */
	private static array $credentials = [];

	/** @return void runs only in a cell provisioned with Collectives */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_COLLECTIVES') !== '1') {
			$this->markTestSkipped('Collectives cell only (MCP_IT_WITH_COLLECTIVES=1)');
		}
		$policy = Server::get(GrantPolicy::class);
		// MCP on and "Can connect" for both accounts, as the Exclusion world sets them up: what Collectives shows them is what is tested.
		$policy->setGlobalEnabled(true);
		foreach ([$this->owner(), (string)getenv('MCP_IT_COLLECTIVES_OUTSIDER')] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
		}
		foreach (['create', 'edit', 'move'] as $operation) {
			$policy->setGrant($this->owner(), 'collectives', $operation, true);
		}
	}

	/** @return string the collective's owner */
	private function owner(): string {
		return (string)getenv('MCP_IT_COLLECTIVES_OWNER');
	}

	/**
	 * @param string $uid account
	 * @return McpClient its client over the production endpoint
	 */
	private function client(string $uid): McpClient {
		return new McpClient(self::$credentials[$uid] ??= LoginFactory::basic($uid));
	}

	/**
	 * @param string $uid account
	 * @return list<string> the Collectives tools tools/list publishes for it
	 */
	private function published(string $uid): array {
		$this->client($uid);
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', ['Authorization: ' . self::$credentials[$uid]->authorization(),
			'Content-Type: application/json', 'Accept: application/json, text/event-stream'],
			json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status']);
		$names = array_column(json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['result']['tools'], 'name');
		return array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'collectives_')));
	}

	/**
	 * @param ToolReply $reply an answer that must be a success
	 * @return array<string, mixed> its JSON
	 */
	private function json(ToolReply $reply): array {
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply->json();
	}

	/**
	 * Plans a write, then confirms exactly that plan, as a client does after the person agrees.
	 * @param string $tool write tool
	 * @param array<string, mixed> $arguments arguments of the plan
	 * @return array<string, mixed> the receipt
	 */
	private function confirmed(string $tool, array $arguments): array {
		$plan = $this->client($this->owner())->tool($tool, $arguments);
		$this->assertFalse($plan->isError(), $plan->describe());
		$state = $plan->structured();
		$this->assertTrue($state['requiresConfirmation'] ?? false, $plan->describe());
		$confirm = $arguments + ['confirm' => true, 'plan_state' => $state['plan_state']] + (isset($state['etag']) ? ['etag' => $state['etag']] : []);
		return $this->json($this->client($this->owner())->tool($tool, $confirm));
	}

	/**
	 * Only the collective the cell provisions is this test's: others the owner has, such as those the C04 tests create,
	 * are left alone and not counted. Every page of the listing is read, following `next_cursor`, since the collectives
	 * the C04 tests leave behind sort before it and may push it off the first page.
	 * @return array<string, mixed> "MCP Wiki" as collectives_list shows it to the owner, listed exactly once
	 */
	private function wiki(): array {
		$collectives = [];
		$arguments = [];
		do {
			$page = $this->json($this->client($this->owner())->tool('collectives_list', $arguments));
			$collectives = [...$collectives, ...$page['collectives']];
			$arguments = ['cursor' => $page['next_cursor']];
		} while ($page['next_cursor'] !== null);
		$wiki = array_values(array_filter($collectives, static fn (array $collective): bool => $collective['name'] === 'MCP Wiki'));
		$this->assertCount(1, $wiki, 'the provisioned collective is listed once');
		return $wiki[0];
	}

	/** @return void copy a personal image once and verify its native attachment, Markdown and preserved source */
	public function testAttachingAnImageListsItInTheNativePage(): void {
		$uid = $this->owner();
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant($uid, 'files', 'read', true);
		$root = Server::get(IRootFolder::class)->getUserFolder($uid);
		$source = $root->newFile('ca1-source.png', "\x89PNG\r\n\x1a\n" . hex2bin(
			'0000000d49484452000000010000000108000000003a7e9b550000000a49444154789c636000000002000148afa4710000000049454e44ae426082',
		));
		$cid = $this->wiki()['id'];
		$page = $this->confirmed('collectives_create', ['collective_id' => $cid, 'parent_id' => 0, 'title' => 'Attachment proof'])['page'];
		$pid = $page['id'];
		$args = ['collective_id' => $cid, 'page_id' => $pid, 'source_path' => '/ca1-source.png', 'name' => 'Proof image.png'];
		$client = $this->client($uid);
		$before = $source->getContent();
		// A blank one-page PDF with a valid cross-reference table.
		$pdf = $root->newFile('ca1-proof.pdf', base64_decode(
			'JVBERi0xLjQKMSAwIG9iago8PCAvVHlwZSAvQ2F0YWxvZyAvUGFnZXMgMiAwIFIgPj4KZW5kb2JqCjIgMCBvYmoKPDwgL1R'
			. '5cGUgL1BhZ2VzIC9Db3VudCAxIC9LaWRzIFszIDAgUl0gPj4KZW5kb2JqCjMgMCBvYmoKPDwgL1R5cGUgL1BhZ2UgL1Bhcm'
			. 'VudCAyIDAgUiAvTWVkaWFCb3ggWzAgMCA3MiA3Ml0gPj4KZW5kb2JqCnhyZWYKMCA0CjAwMDAwMDAwMDAgNjU1MzUgZiAKM'
			. 'DAwMDAwMDAwOSAwMDAwMCBuIAowMDAwMDAwMDU4IDAwMDAwIG4gCjAwMDAwMDAxMTUgMDAwMDAgbiAKdHJhaWxlcgo8PCAv'
			. 'U2l6ZSA0IC9Sb290IDEgMCBSID4+CnN0YXJ0eHJlZgoxODQKJSVFT0YK', true,
		));
		try {
			$preview = $client->tool('collectives_attach_file', $args);
			$this->assertFalse($preview->isError(), $preview->describe());
			$this->assertTrue($preview->structured()['requiresConfirmation'] ?? false);
			$this->assertSame([], $this->nativeAttachments($cid, $pid));

			$this->assertAttachmentRefusals($uid, $args, $source);
			$this->assertSame([], $this->nativeAttachments($cid, $pid));
			$receipt = $this->confirmed('collectives_attach_file', $args);
			$this->assertSame('applied', $receipt['status'], json_encode($receipt));
			$this->assertTrue($receipt['verified']);
			$this->assertSame('Proof image.png', $receipt['name']);
			$this->assertSame('image/png', $receipt['mimetype']);
			$this->assertSame(strlen($before), $receipt['size']);
			$relative = '.attachments.' . $pid . '/Proof%20image.png';
			$this->assertSame('![Proof image.png](' . $relative . ')', $receipt['markdown']);

			$attachments = $this->nativeAttachments($cid, $pid);
			$this->assertCount(1, $attachments);
			$this->assertSame($relative, $attachments[0]['src']);
			$this->assertSame('Proof image.png', $attachments[0]['name']);
			$this->assertSame(strlen($before), $attachments[0]['filesize']);
			$this->assertSame($before, $source->getContent());
			$pageArgs = ['collective_id' => $cid, 'page_id' => $pid];
			$edit = $this->confirmed('collectives_edit', $pageArgs + ['append' => $receipt['markdown']]);
			$this->assertSame('applied', $edit['status']);
			$read = $this->json($client->tool('collectives_read', $pageArgs));
			$this->assertStringContainsString($receipt['markdown'], $read['content']);

			$conflict = $client->tool('collectives_attach_file', $args);
			$this->assertTrue($conflict->isError());
			$this->assertStringContainsString('Choose another attachment name', $conflict->text());
			$this->assertSame($attachments, $this->nativeAttachments($cid, $pid));
			$pdfReceipt = $this->confirmed('collectives_attach_file', $pageArgs + ['source_path' => '/ca1-proof.pdf']);
			$pdfRelative = '.attachments.' . $pid . '/ca1-proof.pdf';
			$this->assertTrue($pdfReceipt['verified']);
			$this->assertSame('application/pdf', $pdfReceipt['mimetype']);
			$this->assertSame('![ca1-proof.pdf](' . $pdfRelative . ')', $pdfReceipt['markdown']);
			$this->assertContains($pdfRelative, array_column($this->nativeAttachments($cid, $pid), 'src'));
			$this->assertSame('applied', $this->confirmed('collectives_edit', $pageArgs + ['append' => $pdfReceipt['markdown']])['status']);
			$this->assertStringContainsString($pdfReceipt['markdown'], $this->json($client->tool('collectives_read', $pageArgs))['content']);
		} finally {
			$pdf->delete();
			$source->delete();
		}
	}

	/** @param array<string,mixed> $args attachment request with a readable source and editable page */
	private function assertAttachmentRefusals(string $uid, array $args, File $source): void {
		$client = $this->client($uid);
		$missing = $client->tool('collectives_attach_file', array_replace($args, ['source_path' => '/ca1-missing.png']));
		$this->assertTrue($missing->isError(), $missing->describe());

		$policy = Server::get(FileWritePolicy::class);
		$originalPolicy = $policy->current();
		$config = Server::get(IAppConfig::class);
		$hadPolicy = $config->hasKey('mcp', $policy::KEY, null);
		try {
			$policy->save('allowlist', ['txt'], false);
			$denied = $client->tool('collectives_attach_file', $args);
			$this->assertTrue($denied->isError(), $denied->describe());
			$this->assertStringContainsString('file type', $denied->text());
		} finally {
			if ($hadPolicy) {
				$policy->save($originalPolicy['mode'], $originalPolicy['extensions'], $originalPolicy['allowExtensionless']);
			} else {
				$config->deleteKey('mcp', $policy::KEY);
			}
		}

		$visibility = Server::get(VisibilityGuard::class);
		$tags = Server::get(ISystemTagManager::class);
		$mapping = Server::get(ISystemTagObjectMapper::class);
		$previousTags = $visibility->getHiddenTagIds();
		$tag = $tags->createTag('ca1-attachment-source', true, false)->getId();
		try {
			$mapping->assignTags((string)$source->getId(), 'files', [$tag]);
			$visibility->setHiddenTagIds([...$previousTags, $tag]);
			$hidden = $client->tool('collectives_attach_file', $args);
			$this->assertSame($missing->fingerprint(), $hidden->fingerprint());
		} finally {
			$visibility->setHiddenTagIds($previousTags);
			$tags->deleteTags([$tag]);
		}

		$mapper = Server::get(ResourceScopeMapper::class);
		$writer = Server::get(PolicyWriter::class);
		$setScope = fn (?array $items) => $writer->runInternal([], static fn () => null,
			static function ($snapshot, array $state) use ($uid, $mapper, $items): bool {
				$mapper->replace($uid, 'files', $items, $state['revision']);
				return true;
			});
		try {
			$setScope([(string)$args['page_id']]);
			$outside = $client->tool('collectives_attach_file', $args);
			$this->assertSame($missing->fingerprint(), $outside->fingerprint());
		} finally {
			$setScope(null);
		}

		$outsider = (string)getenv('MCP_IT_COLLECTIVES_OUTSIDER');
		$grants = Server::get(GrantPolicy::class);
		$grants->setGrant($outsider, 'collectives', 'edit', true);
		try {
			$restricted = $this->client($outsider)->tool('collectives_attach_file', $args);
			$this->assertSame($missing->fingerprint(), $restricted->fingerprint());
		} finally {
			$grants->setGrant($outsider, 'collectives', 'edit', false);
		}
	}

	/** @param int $cid collective @param int $pid page @return list<array<string,mixed>> the native OCS attachment list */
	private function nativeAttachments(int $cid, int $pid): array {
		$response = Http::request('GET', Http::BASE . "/ocs/v2.php/apps/collectives/api/v1.0/collectives/$cid/pages/$pid/attachments?format=json", [
			'Authorization: ' . self::$credentials[$this->owner()]->authorization(),
			'OCS-APIRequest: true',
			'Accept: application/json',
		]);
		$this->assertSame(200, $response['status'], $response['body']);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['ocs']['data']['attachments'];
	}

	/** @return void discovery, reads, create, edit and move through the native services, each read back */
	public function testThePageServiceWorksFromTheMcpEndpoint(): void {
		$names = $this->published($this->owner());
		$this->assertSame(['collectives_list', 'collectives_pages', 'collectives_read', 'collectives_search', 'collectives_create',
			'collectives_edit', 'collectives_move', 'collectives_attach_file', 'collectives_attach_files'], $names, 'the probe accepts the pinned release');
		$wiki = $this->wiki();
		$this->assertTrue($wiki['can_edit']);
		$cid = $wiki['id'];
		$collectivesRoot = Server::get(CollectiveFolderManager::class)->getRootFolder();
		$this->assertFalse($collectivesRoot->nodeExists('indices'), 'the provisioned collective has no legacy index folder');
		$search = $this->json($this->client($this->owner())->tool('collectives_search', [
			'collective_id' => $cid, 'scope' => 'content', 'query' => 'cl49absentterm',
		]));
		$this->assertSame([], $search['pages']);
		$this->assertFalse($collectivesRoot->nodeExists('indices'), 'content search did not create a legacy index folder');
		$pages = $this->json($this->client($this->owner())->tool('collectives_pages', ['collective_id' => $cid]))['pages'];
		$landing = $pages[0]['id'];
		$this->assertSame(0, $pages[0]['parent_id']);

		$created = $this->confirmed('collectives_create', ['collective_id' => $cid, 'parent_id' => 0, 'title' => 'Runbook']);
		$this->assertSame('applied', $created['status'], json_encode($created));
		$runbook = $created['page']['id'];
		$this->assertSame($landing, $created['page']['parent_id']);
		$titles = $this->json($this->client($this->owner())->tool('collectives_search', [
			'collective_id' => $cid, 'query' => 'Runbook',
		]));
		$this->assertSame([$runbook], array_column($titles['pages'], 'id'));

		$edited = $this->confirmed('collectives_edit', ['collective_id' => $cid, 'page_id' => $runbook, 'append' => 'Step one']);
		$this->assertSame('applied', $edited['status'], json_encode($edited));
		$read = $this->json($this->client($this->owner())->tool('collectives_read', ['collective_id' => $cid, 'page_id' => $runbook]));
		$this->assertStringContainsString('Step one', $read['content']);
		$this->assertSame($this->owner(), $read['page']['last_user'], 'the native listener recorded the editor of the session');

		$child = $this->confirmed('collectives_create', ['collective_id' => $cid, 'parent_id' => 0, 'title' => 'Checklist'])['page']['id'];
		$moved = $this->confirmed('collectives_move', ['collective_id' => $cid, 'page_id' => $child, 'parent_id' => $runbook, 'index' => 0]);
		$this->assertSame('applied', $moved['status'], json_encode($moved));
		$this->assertSame(['parent_id' => $runbook, 'title' => 'Checklist', 'position' => 0, 'in_old_order' => false],
			array_intersect_key($moved['observed'], array_flip(['parent_id', 'title', 'position', 'in_old_order'])));
		$this->assertSame('checklist', strtolower((string)$moved['page']['slug']));
	}

	/**
	 * An outsider admitted by MCP (grant, app, session, Collectives folder all set) is refused by Collectives itself:
	 * the collective is not listed, and its id answers the not-found every unknown id gets, before any page is read.
	 * @return void
	 */
	public function testAnOutsiderIsRefusedByCollectives(): void {
		$cid = $this->wiki()['id'];
		$outsider = (string)getenv('MCP_IT_COLLECTIVES_OUTSIDER');
		$this->assertSame([], $this->json($this->client($outsider)->tool('collectives_list'))['collectives'], 'admitted, and Collectives lists nothing');
		foreach ([['collectives_pages', ['collective_id' => $cid]], ['collectives_pages', ['collective_id' => $cid + 1000]]] as [$tool, $arguments]) {
			$reply = $this->client($outsider)->tool($tool, $arguments);
			$this->assertTrue($reply->isError(), $reply->describe());
			$this->assertSame('Resource not found in Nextcloud.', $reply->text(), 'a known collective answers like an unknown one');
		}
	}
}
