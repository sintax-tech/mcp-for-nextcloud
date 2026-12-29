<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Collectives;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Modules\Collectives\Attaching\{AttachFilesDestination, AttachFilesHandler, AttachFilesPlan, AttachmentBudget};
use OCA\Mcp\Modules\Collectives\Integration\PageAttachments;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient, ToolReply};
use OCP\Files\{Folder, IRootFolder};
use OCP\{IUserManager, IUserSession, Server};
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * A list of files attached to one page of the pinned Collectives release: nineteen files through the MCP endpoint, read
 * back from the attachment list Collectives itself serves, and a call whose world changes between two of its files.
 */
#[Group('collectives')]
final class McpCollectivesAttachFilesTest extends IntegrationTestCase {
	private const TOOL = 'collectives_attach_files';
	/** Name of the folder in the owner's Files that holds the sources. */
	private const FOLDER = 'lt3-photos';

	private static ?Credential $credential = null;
	private Folder $sources;

	/** @return void runs only in a cell provisioned with Collectives; the owner may create, edit and read Files */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_COLLECTIVES') !== '1') {
			$this->markTestSkipped('Collectives cell only (MCP_IT_WITH_COLLECTIVES=1)');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($this->owner(), true);
		$policy->setConnected($this->owner(), true);
		$policy->setGrant($this->owner(), 'collectives', 'create', true);
		$policy->setGrant($this->owner(), 'collectives', 'edit', true);
		$policy->setGrant($this->owner(), 'files', 'read', true);
		$this->sources = Server::get(IRootFolder::class)->getUserFolder($this->owner())->newFolder(self::FOLDER);
	}

	/** @return void removes the sources; the page and its attachments stay in the cell */
	protected function tearDown(): void {
		if (isset($this->sources)) {
			$this->sources->delete();
		}
		parent::tearDown();
	}

	/** @return void one plan and one confirmation for nineteen files, and a list that repeats a name writes nothing */
	public function testNineteenFilesAreAttachedWithOneConfirmation(): void {
		[$cid, $pid] = $this->page('LT-3 photos');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(19)];
		$etag = $this->json($this->client()->tool('collectives_read', ['collective_id' => $cid, 'page_id' => $pid]))['etag'];
		$preview = $this->client()->tool(self::TOOL, $arguments);
		$this->assertFalse($preview->isError(), $preview->describe());
		$this->assertSame(19, $preview->structured()['count']);
		$this->assertSame([], $this->nativeAttachments($cid, $pid), 'the plan copies nothing');

		$started = hrtime(true);
		$receipt = $this->json($this->client()->tool(self::TOOL, $arguments + ['confirm' => true, 'plan_state' => $preview->structured()['plan_state']]));
		$seconds = (hrtime(true) - $started) / 1e9;
		$this->assertSame(['total' => 19, 'applied' => 19, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertLessThan(BatchClock::WINDOW, $seconds);
		$this->assertSame('created', $receipt['attachment_folder']);
		$native = array_column($this->nativeAttachments($cid, $pid), 'src');
		$this->assertCount(19, $native);
		foreach ($receipt['applied'] as $copy) {
			$this->assertContains('.attachments.' . $pid . '/' . $copy['name'], $native);
		}
		$page = ['collective_id' => $cid, 'page_id' => $pid];
		$this->assertSame($etag, $this->json($this->client()->tool('collectives_read', $page))['etag'], 'attachments do not change the page');

		$edit = $this->client()->tool('collectives_edit', $page + ['append' => $receipt['markdown']])->structured();
		$this->json($this->client()->tool('collectives_edit', $page + ['append' => $receipt['markdown'], 'confirm' => true,
			'plan_state' => $edit['plan_state'], 'etag' => $edit['etag']]));
		$this->assertStringContainsString($receipt['markdown'], $this->json($this->client()->tool('collectives_read', $page))['content']);

		$again = $this->client()->tool(self::TOOL, $arguments);
		$this->assertTrue($again->isError(), $again->describe());
		$this->assertStringContainsString('files[0]', $again->text());
		$this->assertCount(19, $this->nativeAttachments($cid, $pid));
	}

	/** @return void a name taken and a source deleted by somebody else during the call fail alone, and the rest is attached */
	public function testAWorldThatChangesDuringTheCallFailsOnlyThoseFiles(): void {
		[$cid, $pid] = $this->page('LT-3 partial');
		$user = Server::get(IUserManager::class)->get($this->owner());
		$session = Server::get(IUserSession::class);
		$previous = $session->getUser();
		$session->setUser($user);
		try {
			$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(4)];
			$plan = Server::get(AttachFilesPlan::class)->build($this->owner(), $arguments);
			$files = $this->interrupted('/' . self::FOLDER . '/photo-2.png', function () use ($pid): void {
				$file = Server::get(IRootFolder::class)->getUserFolder($this->owner())->getFirstNodeById($pid);
				$file->getParent()->get('.attachments.' . $pid)->newFile('photo-2.png', 'somebody else');
				$this->sources->get('photo-3.png')->delete();
			});
			$handler = new AttachFilesHandler(Server::get(AttachFilesPlan::class), Server::get(PlanConfirmation::class), $files, Server::get(PageAttachments::class),
				Server::get(AttachFilesDestination::class), Server::get(AttachmentBudget::class), Server::get(BatchClock::class), Server::get(LoggerInterface::class));
			$receipt = $handler->handle($this->owner(), $arguments + ['confirm' => true, 'plan_state' => $plan['plan']['plan_state']]);
		} finally {
			$session->setUser($previous);
		}
		$this->assertSame(['total' => 4, 'applied' => 2, 'failed' => 2, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame([0, 3], array_column($receipt['applied'], 'index'));
		$this->assertSame([1, 2], array_column($receipt['failed'], 'index'));
		$sizes = array_column($this->nativeAttachments($cid, $pid), 'filesize', 'name');
		ksort($sizes);
		$this->assertSame(['photo-1.png', 'photo-2.png', 'photo-4.png'], array_keys($sizes));
		$this->assertSame(strlen('somebody else'), $sizes['photo-2.png'], 'the other file was not overwritten');
	}

	/** @param string $path source after which the world changes @param \Closure(): void $change the change @return AttachmentFiles the real Files reads */
	private function interrupted(string $path, \Closure $change): AttachmentFiles {
		return new class (Server::get(AttachmentFiles::class), $path, $change) implements AttachmentFiles {
			/** @param AttachmentFiles $files real reads @param string $path source @param \Closure $change change */
			public function __construct(private AttachmentFiles $files, private string $path, private \Closure $change) {
			}

			/** {@inheritDoc} */
			public function inspect(string $userId, array $paths): array {
				return $this->files->inspect($userId, $paths);
			}

			/** {@inheritDoc} */
			public function contents(string $userId, array $snapshots, int $limit): array {
				$bytes = $this->files->contents($userId, $snapshots, $limit);
				if ($snapshots[0]['path'] === $this->path) {
					($this->change)();
				}
				return $bytes;
			}
		};
	}

	/** @return string the collective's owner */
	private function owner(): string {
		return (string)getenv('MCP_IT_COLLECTIVES_OWNER');
	}

	/** @return McpClient the owner's client over the production endpoint */
	private function client(): McpClient {
		return new McpClient(self::$credential ??= LoginFactory::basic($this->owner()));
	}

	/** @param ToolReply $reply an answer that must be a success @return array<string, mixed> its JSON */
	private function json(ToolReply $reply): array {
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply->json();
	}

	/** @param int $count how many @return list<array{source_path:string}> new valid images, each with its own content */
	private function images(int $count): array {
		$png = "\x89PNG\r\n\x1a\n" . hex2bin('0000000d49484452000000010000000108000000003a7e9b550000000a49444154789c636000000002000148afa4710000000049454e44ae426082');
		$files = [];
		for ($i = 1; $i <= $count; $i++) {
			$this->sources->newFile('photo-' . $i . '.png', $png . str_repeat('x', $i));
			$files[] = ['source_path' => '/' . self::FOLDER . '/photo-' . $i . '.png'];
		}
		return $files;
	}

	/** @param string $title new page @return array{int, int} the provisioned collective and the page */
	private function page(string $title): array {
		$cid = null;
		$arguments = [];
		do {
			$listing = $this->json($this->client()->tool('collectives_list', $arguments));
			$cid ??= array_column($listing['collectives'], 'id', 'name')['MCP Wiki'] ?? null;
			$arguments = ['cursor' => $listing['next_cursor']];
		} while ($cid === null && $listing['next_cursor'] !== null);
		$this->assertNotNull($cid, 'the provisioned collective is listed');
		$create = ['collective_id' => $cid, 'parent_id' => 0, 'title' => $title];
		$plan = $this->client()->tool('collectives_create', $create)->structured();
		$receipt = $this->json($this->client()->tool('collectives_create', $create + ['confirm' => true, 'plan_state' => $plan['plan_state']]));
		return [$cid, $receipt['page']['id']];
	}

	/** @param int $cid collective @param int $pid page @return list<array<string, mixed>> what Collectives lists beside the page */
	private function nativeAttachments(int $cid, int $pid): array {
		$this->client();
		$response = Http::request('GET', Http::BASE . "/ocs/v2.php/apps/collectives/api/v1.0/collectives/$cid/pages/$pid/attachments?format=json",
			['Authorization: ' . self::$credential->authorization(), 'OCS-APIRequest: true', 'Accept: application/json']);
		$this->assertSame(200, $response['status'], $response['body']);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['ocs']['data']['attachments'];
	}
}
