<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Collectives;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Modules\Collectives\Attaching\{AttachFilesDestination, AttachFilesHandler, AttachFilesPlan, AttachmentBudget, AttachmentSources};
use OCA\Mcp\Modules\Collectives\Integration\PageAttachments;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient, NativeActorContext, ToolReply};
use OCP\{Constants, IUserManager, Server};
use OCP\EventDispatcher\{GenericEvent, IEventDispatcher};
use OCP\Files\{Folder, IRootFolder, Node};
use OCP\Share\{IManager, IShare};
use OCP\SystemTag\{ISystemTagManager, ISystemTagObjectMapper};
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use Psr\Log\LoggerInterface;

/**
 * A list of files attached to one page of the pinned Collectives release: nineteen files through the MCP endpoint, read
 * back from the attachment list Collectives itself serves, and calls that meet another client at an exact moment.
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
		$this->observe(sprintf('19 files attached over HTTP in %.1f s', $seconds));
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

	/** @return array<string, array{int, int}> files and bytes of each: a small list, nineteen photos and the ceiling of the tool */
	public static function lists(): array {
		return ['small' => [3, 1024], 'nineteen' => [19, 1024 * 1024], 'ceiling' => [BatchPlan::MAX_ITEMS, intdiv(AttachFilesPlan::MAX_TOTAL, BatchPlan::MAX_ITEMS)]];
	}

	/**
	 * The time and the memory of one confirmed list, written to the observations of the run.
	 *
	 * @param int $count files
	 * @param int $bytes size of each
	 */
	#[DataProvider('lists')]
	public function testAListFitsTheWindowAndHoldsOneFileInMemory(int $count, int $bytes): void {
		[$cid, $pid] = $this->page('LT-3 cost ' . $count);
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images($count, $bytes)];
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$started = hrtime(true);
		$receipt = $this->attached($arguments, Server::get(AttachmentFiles::class));
		$seconds = (hrtime(true) - $started) / 1e9;
		$peak = memory_get_peak_usage() - $before;
		$this->observe(sprintf('%d files of %d bytes: %.1f s, peak of %.1f MiB', $count, $bytes, $seconds, $peak / 1048576));
		$this->assertSame($count, $receipt['batch']['applied'], json_encode($receipt));
		$this->assertLessThan(BatchClock::WINDOW - BatchClock::RESERVE, $seconds);
		$this->assertLessThan(3 * $bytes + 16 * 1024 * 1024, $peak, 'the same room the memory ceiling of one file leaves');
	}

	/** @return void a storage that takes three seconds per file: the call stops in time, and the receipt names what was not tried */
	public function testASlowStorageStopsInTimeAndAccountsForTheRest(): void {
		[$cid, $pid] = $this->page('LT-3 slow');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(19)];
		$slow = $this->interrupted(null, static fn () => sleep(3));
		$started = hrtime(true);
		$receipt = $this->attached($arguments, $slow, new BatchClock(null, 2 * BatchClock::RESERVE));
		$seconds = (hrtime(true) - $started) / 1e9;
		$this->observe(sprintf('slow storage, window of %d s: %d of 19 files in %.1f s', 2 * BatchClock::RESERVE, $receipt['batch']['applied'], $seconds));
		$this->assertLessThan(2 * BatchClock::RESERVE, $seconds);
		$applied = $receipt['batch']['applied'];
		$this->assertGreaterThan(0, $applied);
		$this->assertSame(['total' => 19, 'applied' => $applied, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 19 - $applied], $receipt['batch'], json_encode($receipt));
		$this->assertCount($applied, $this->nativeAttachments($cid, $pid));
	}

	/** @return void a name taken, a source deleted and a source hidden by somebody else during the call fail alone, and the rest is attached */
	public function testAWorldThatChangesDuringTheCallFailsOnlyThoseFiles(): void {
		[$cid, $pid] = $this->page('LT-3 partial');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(5)];
		$visibility = Server::get(VisibilityGuard::class);
		$tags = Server::get(ISystemTagManager::class);
		$previous = $visibility->getHiddenTagIds();
		$tag = $tags->createTag('lt3-source', true, false)->getId();
		$visibility->setHiddenTagIds([...$previous, $tag]);
		$put = null;
		try {
			// The change comes after the destination of the second file was found free, right before its write.
			$receipt = $this->attached($arguments, $this->interrupted('/' . self::FOLDER . '/photo-2.png', function () use ($pid, $tag, &$put): void {
				$put = $this->dav('PUT', $this->folderPath($pid) . '/photo-2.png', 'somebody else');
				$this->dav('DELETE', '/' . self::FOLDER . '/photo-3.png');
				Server::get(ISystemTagObjectMapper::class)->assignTags((string)$this->sources->get('photo-4.png')->getId(), 'files', [$tag]);
			}));
		} finally {
			$visibility->setHiddenTagIds($previous);
			$tags->deleteTags([$tag]);
		}
		$this->assertSame(201, $put);
		$this->assertSame(['total' => 5, 'applied' => 2, 'failed' => 3, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame([[0, 4], [1, 2, 3]], [array_column($receipt['applied'], 'index'), array_column($receipt['failed'], 'index')]);
		$sizes = array_column($this->nativeAttachments($cid, $pid), 'filesize', 'name');
		ksort($sizes);
		$this->assertSame(['photo-1.png', 'photo-2.png', 'photo-5.png'], array_keys($sizes));
		$this->assertSame(strlen('somebody else'), $sizes['photo-2.png'], 'the other file was not overwritten');
	}

	/** @return void a source hidden after its own content was read is not attached, and a copy another client replaced is not called done */
	public function testAChangeAfterTheReadOrTheCopyIsNotReportedAsDone(): void {
		[$cid, $pid] = $this->page('LT-3 last look');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(3)];
		$visibility = Server::get(VisibilityGuard::class);
		$tags = Server::get(ISystemTagManager::class);
		$previous = $visibility->getHiddenTagIds();
		$tag = $tags->createTag('lt3-last-look', true, false)->getId();
		$visibility->setHiddenTagIds([...$previous, $tag]);
		$statuses = [];
		try {
			$receipt = $this->attached($arguments, $this->interrupted('/' . self::FOLDER . '/photo-2.png', function () use ($pid, $tag, &$statuses): void {
				Server::get(ISystemTagObjectMapper::class)->assignTags((string)$this->sources->get('photo-2.png')->getId(), 'files', [$tag]);
				$copy = $this->folderPath($pid) . '/photo-1.png';
				$statuses = [$this->dav('DELETE', $copy), $this->dav('PUT', $copy, 'somebody else')];
			}, afterRead: true));
		} finally {
			$visibility->setHiddenTagIds($previous);
			$tags->deleteTags([$tag]);
		}
		$this->assertSame([204, 201], $statuses);
		$this->assertSame([[2], [1], [0]], [array_column($receipt['applied'], 'index'), array_column($receipt['failed'], 'index'),
			array_column($receipt['uncertain'], 'index')], json_encode($receipt));
		$this->assertArrayNotHasKey('label', $receipt['uncertain'][0]);
		$this->assertStringNotContainsString('photo-1', $receipt['markdown']);
		$this->assertEqualsCanonicalizing(['photo-1.png', 'photo-3.png'], array_column($this->nativeAttachments($cid, $pid), 'name'));
	}

	/** @return void an attachment folder another client swapped ends the call, although the new one already has the next name */
	public function testASwappedFolderEndsTheCall(): void {
		[$cid, $pid] = $this->page('LT-3 swapped folder');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(3)];
		$statuses = [];
		$receipt = $this->attached($arguments, $this->interrupted('/' . self::FOLDER . '/photo-2.png', function () use ($pid, &$statuses): void {
			$folder = $this->folderPath($pid);
			$statuses = [$this->dav('DELETE', $folder), $this->dav('MKCOL', $folder), $this->dav('PUT', $folder . '/photo-2.png', 'somebody else')];
		}, afterRead: true));
		$this->assertSame([204, 201, 201], $statuses);
		$this->assertSame(['total' => 3, 'applied' => 1, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 2], $receipt['batch'], json_encode($receipt));
		$this->assertSame([['index' => 0]], $receipt['applied'], 'a copy that is gone is not named');
		$this->assertSame(['photo-2.png'], array_column($this->nativeAttachments($cid, $pid), 'name'));
	}

	/** @return void a folder another client makes just before the native creation takes its lock is not adopted: the call writes nothing and asks again */
	public function testAFolderOfAnotherClientIsNotAdopted(): void {
		[$cid, $pid] = $this->page('LT-3 folder race');
		$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $this->images(2)];
		$folder = '/' . $this->owner() . '/files' . $this->folderPath($pid);
		$status = null;
		$listener = function (GenericEvent $event) use ($folder, $pid, &$status): void {
			$node = $event->getSubject();
			if ($status === null && $node instanceof Node && $node->getPath() === $folder) {
				$status = $this->dav('MKCOL', $this->folderPath($pid));
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener('\\OCP\\Files::preCreate', $listener);
		try {
			$this->attached($arguments, Server::get(AttachmentFiles::class));
			$this->fail('The folder of another client was adopted');
		} catch (PlanChanged $changed) {
			$this->assertFalse($changed->plan['creates_attachment_folder']);
		} finally {
			$dispatcher->removeListener('\\OCP\\Files::preCreate', $listener);
		}
		$this->assertSame(201, $status);
		$this->assertSame([], $this->nativeAttachments($cid, $pid));
	}

	/** @return void two confirmations of the same plan at the same time attach every file at most once and account for it in one receipt */
	public function testTwoConfirmationsAtTheSameTimeNeverRepeatACopy(): void {
		$files = $this->images(6);
		// Who gets which lock changes from run to run, so one round would prove only one of the orders.
		for ($round = 1; $round <= 8; $round++) {
			[$cid, $pid] = $this->page('LT-3 twice ' . $round);
			$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => $files];
			$plan = $this->client()->tool(self::TOOL, $arguments)->structured();
			$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => self::TOOL,
				'arguments' => $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']]]], JSON_THROW_ON_ERROR);
			$applied = [];
			$answers = [];
			foreach ($this->together($body) as $reply) {
				$receipt = $reply->ok() ? $reply->json() : [];
				if (!isset($receipt['batch'])) {
					// A refusal or a new plan: this call wrote nothing.
					$answers[] = $reply->isError() ? $reply->text() : 'new plan';
					continue;
				}
				$answers[] = json_encode($receipt['batch']) . ' ' . $receipt['attachment_folder'] . ' ' . ($receipt['stopped'] ?? '');
				$this->assertSame([6, 0], [array_sum(array_diff_key($receipt['batch'], ['total' => true])), $receipt['batch']['uncertain']], $reply->describe());
				$this->assertNotSame('uncertain', $receipt['attachment_folder'], $reply->describe());
				array_push($applied, ...array_column($receipt['applied'], 'name'));
			}
			$this->observe('two confirmations at once: ' . implode(' | ', $answers));
			$native = array_column($this->nativeAttachments($cid, $pid), 'name');
			sort($applied);
			sort($native);
			$this->assertSame($native, $applied, 'every attachment belongs to exactly one receipt');

			// Both may refuse each other a lock; whatever is missing is still attached by asking again.
			$missing = array_values(array_filter($files, static fn (array $file): bool => !in_array(basename($file['source_path']), $native, true)));
			if ($missing !== []) {
				$again = ['files' => $missing] + $arguments;
				$plan = $this->client()->tool(self::TOOL, $again)->structured();
				$receipt = $this->json($this->client()->tool(self::TOOL, $again + ['confirm' => true, 'plan_state' => $plan['plan_state']]));
				$this->assertSame(count($missing), $receipt['batch']['applied'], json_encode($receipt));
			}
			$this->assertCount(6, $this->nativeAttachments($cid, $pid));
		}
	}

	/** @return void a source whose download was denied by its owner after the plan is refused, and nothing is written */
	public function testARevokedDownloadRefusesTheList(): void {
		[$cid, $pid] = $this->page('LT-3 download');
		$peer = Server::get(IUserManager::class)->createUser('mcp-it-lt3-' . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		$this->assertNotFalse($peer);
		try {
			$manager = Server::get(IManager::class);
			$share = $manager->newShare()->setNode(Server::get(IRootFolder::class)->getUserFolder($peer->getUID())->newFile('received.png', 'received'))
				->setShareType(IShare::TYPE_USER)->setSharedBy($peer->getUID())->setSharedWith($this->owner())->setPermissions(Constants::PERMISSION_READ);
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', true));
			$share = $manager->createShare($share);
			$manager->acceptShare($share, $this->owner());
			$arguments = ['collective_id' => $cid, 'page_id' => $pid, 'files' => [...$this->images(1), ['source_path' => $share->getTarget()]]];
			$plan = $this->client()->tool(self::TOOL, $arguments);
			$this->assertFalse($plan->isError(), $plan->describe());
			$share = $manager->getShareById($share->getFullId());
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', false));
			$manager->updateShare($share);
			$refused = $this->client()->tool(self::TOOL, $arguments + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			$this->assertTrue($refused->isError(), $refused->describe());
			$this->assertStringContainsString('files[1]', $refused->text());
			$this->assertSame([], $this->nativeAttachments($cid, $pid));
		} finally {
			$peer->delete();
		}
	}

	/**
	 * Plans and confirms in this process, with the filesystem and the policy snapshot of one MCP request.
	 *
	 * @param array<string, mixed> $arguments call
	 * @param AttachmentFiles $files reads of the confirmed call
	 * @param BatchClock|null $clock time of the call; null is the one the app registers
	 * @return array<string, mixed> receipt
	 */
	private function attached(array $arguments, AttachmentFiles $files, ?BatchClock $clock = null): array {
		return NativeActorContext::run($this->owner(), fn (): array => Server::get(GrantPolicy::class)->within($this->owner(), function () use ($arguments, $files, $clock): array {
			$plan = Server::get(AttachFilesPlan::class)->build($this->owner(), $arguments)['plan'];
			$handler = new AttachFilesHandler(Server::get(AttachFilesPlan::class), Server::get(PlanConfirmation::class), new AttachmentSources($files), Server::get(PageAttachments::class),
				Server::get(AttachFilesDestination::class), Server::get(AttachmentBudget::class), $clock ?? Server::get(BatchClock::class), Server::get(LoggerInterface::class));
			return $handler->handle($this->owner(), $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		}));
	}

	/** @param string $body one JSON-RPC message @return list<ToolReply> the answers to two identical requests sent at the same time */
	private function together(string $body): array {
		$this->client();
		$multi = curl_multi_init();
		$handles = [];
		foreach ([0, 1] as $i) {
			$handles[$i] = curl_init(Http::BASE . '/index.php/apps/mcp/');
			curl_setopt_array($handles[$i], [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_POSTFIELDS => $body,
				CURLOPT_HTTPHEADER => ['Authorization: ' . self::$credential->authorization(), 'Content-Type: application/json', 'Accept: application/json, text/event-stream']]);
			curl_multi_add_handle($multi, $handles[$i]);
		}
		do {
			curl_multi_exec($multi, $running);
			curl_multi_select($multi, 0.2);
		} while ($running > 0);
		return array_map(static function (\CurlHandle $handle): ToolReply {
			$raw = (string)curl_multi_getcontent($handle);
			return new ToolReply((int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), json_decode($raw, true) ?? [], $raw);
		}, $handles);
	}

	/** @param string $method WebDAV method @param string $path absolute path in the owner's Files @param string|null $body content @return int status another client gets */
	private function dav(string $method, string $path, ?string $body = null): int {
		return Http::request($method, Http::BASE . '/remote.php/dav/files/' . rawurlencode($this->owner()) . implode('/', array_map('rawurlencode', explode('/', $path))),
			['Authorization: ' . LoginFactory::basic($this->owner())->authorization(), 'Content-Type: application/octet-stream'], $body)['status'];
	}

	/** @param int $pid page @return string path of its attachment folder in the owner's Files */
	private function folderPath(int $pid): string {
		$root = Server::get(IRootFolder::class)->getUserFolder($this->owner());
		return $root->getRelativePath($root->getFirstNodeById($pid)->getParent()->getPath()) . '/.attachments.' . $pid;
	}

	/** @param string|null $path source before whose write the world changes, null for each one @param \Closure(): void $change the change @param bool $afterRead right after its content was read instead @return AttachmentFiles the real Files reads */
	private function interrupted(?string $path, \Closure $change, bool $afterRead = false): AttachmentFiles {
		return new class (Server::get(AttachmentFiles::class), $path, $change, $afterRead) implements AttachmentFiles {
			/** @param AttachmentFiles $files real reads @param string|null $path source, null for each one @param \Closure $change change @param bool $afterRead when */
			public function __construct(private AttachmentFiles $files, private ?string $path, private \Closure $change, private bool $afterRead) {
			}

			/** {@inheritDoc} */
			public function inspect(string $userId, array $paths): array {
				$facts = $this->files->inspect($userId, $paths);
				if (!$this->afterRead && ($this->path === null ? count($paths) === 1 : $paths === [$this->path])) {
					($this->change)();
				}
				return $facts;
			}

			/** {@inheritDoc} */
			public function contents(string $userId, array $snapshots, int $limit): array {
				$contents = $this->files->contents($userId, $snapshots, $limit);
				if ($this->afterRead && array_column($snapshots, 'path') === [$this->path]) {
					($this->change)();
				}
				return $contents;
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

	/** @param string $line what this run measured @return void adds it to the observations the harness collects */
	private function observe(string $line): void {
		file_put_contents('/tmp/mcp-it-observations.txt', '[' . self::class . '] ' . $line . "\n", FILE_APPEND);
	}

	/** @param int $count how many @param int $bytes least size of each @return list<array{source_path:string}> new valid images, each with its own content */
	private function images(int $count, int $bytes = 0): array {
		$png = "\x89PNG\r\n\x1a\n" . hex2bin('0000000d49484452000000010000000108000000003a7e9b550000000a49444154789c636000000002000148afa4710000000049454e44ae426082');
		$files = [];
		for ($i = 1; $i <= $count; $i++) {
			$this->sources->newFile('photo-' . $i . '.png', str_pad($png . $i, $bytes, 'x'));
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
