<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Modules\Notes\NotesModule;
use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\FileAccessException;
use OCA\Mcp\Modules\Talk\Presentation\Messages as TalkMessages;
use OCA\Mcp\Modules\Talk\TalkModule;
use OCA\Mcp\Modules\Talk\Locating\UserFileResolver;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class VisibilityContractTest extends TestCase {
	private const HIDDEN_TAG = '999';

	/**
	 * Explicit registry mapping every tool that touches files to its hidden scenarios.
	 * Any tool added to files/notes (or talk file tools) MUST be registered here.
	 */
	public const FILE_TOUCHING_TOOLS = [
		'files_list' => 'list',
		'files_search' => 'search',
		'files_tree' => 'tree',
		'files_mkdir' => 'mkdir',
		'files_copy' => 'copy',
		'files_move' => 'move',
		'files_move_batch' => 'move_batch',
		'files_undo_batch' => 'undo_batch',
		'files_read' => 'read',
		'files_delete' => 'delete',
		'files_edit' => 'edit',
		'files_replace' => 'replace',
		'files_office_docx_replace' => 'office_docx_replace',
		'files_office_pptx_replace' => 'pptx_replace',
		'files_checkout' => 'checkout',
		'files_versions_list' => 'versions_list',
		'files_version_read' => 'version_read',
		'files_version_restore' => 'version_restore',
		'files_image_view' => 'image_view',
		'files_images_view' => 'images_view',
		'files_image_search' => 'image_search',
		'files_list_shares' => 'list_shares',
		'files_share' => 'share',
		'files_unshare' => 'unshare',
		'files_upload' => 'upload',
		'files_create' => 'create',
		'files_list_tags' => 'list_tags',
		'files_read_comments' => 'read_comments',
		'files_set_tag' => 'set_tag',
		'files_add_comment' => 'add_comment',
		'files_list_visible_tags' => 'list_visible_tags',
		'files_search_by_tag' => 'search_by_tag',
		'files_list_favorites' => 'list_favorites',
		'files_set_favorite' => 'set_favorite',
		'files_hash' => 'hash',
		'files_office_xlsx_set_cells' => 'office_xlsx_set_cells',
		'files_import_attachment' => 'import_attachment',
		'files_replace_with_attachment' => 'replace_with_attachment',
		'files_upload_base64' => 'upload_base64',
		'files_replace_base64' => 'replace_base64',
		'files_download' => 'download',
		'notes_list' => 'notes_list',
		'notes_search' => 'notes_search',
		'notes_read' => 'notes_read',
		'notes_create' => 'notes_create',
		'notes_edit' => 'notes_edit',
		'notes_move' => 'notes_move',
		'notes_delete' => 'notes_delete',
		'talk_attach_file' => 'talk_attach',
		'talk_quote_file' => 'talk_quote',
	];

	private InMemoryConfig $config;
	private $tagMapper;
	private $tagManager;
	private array $tagAssignments = [];
	private FakeTree $tree;
	private VisibilityGuard $guard;
	/** @var list<\OCP\Share\IShare> what getSharesBy() answers for a listing of every share (no node) */
	private array $listedShares = [];
	/** @var array<string, \OCP\Share\IShare> what getShareById() answers, by full share id */
	private array $sharesById = [];
	private ?GrantPolicy $policy = null;
	/** alice's native favorites */
	private \OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites $favorites;

	protected function setUp(): void {
		parent::setUp();
		$this->config = new InMemoryConfig();
		$this->tree = new FakeTree($this, '/alice/files');
		$this->favorites = new \OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites();
		$this->tagAssignments = [];

		$this->tagMapper = $this->createMock(ISystemTagObjectMapper::class);
		$this->tagMapper->method('getTagIdsForObjects')->willReturnCallback(function (array $objIds, string $objectType = 'files'): array {
			$result = [];
			foreach ($objIds as $id) {
				$result[(string)$id] = $this->tagAssignments[(string)$id] ?? [];
			}
			return $result;
		});
		$this->tagMapper->method('assignTags')->willReturnCallback(function (string $objId, string $objectType, array $tagIds): void {
			$existing = $this->tagAssignments[$objId] ?? [];
			$this->tagAssignments[$objId] = array_values(array_unique(array_merge($existing, array_map(strval(...), $tagIds))));
		});

		$this->tagManager = $this->createMock(ISystemTagManager::class);
		$hiddenTag = $this->createMock(ISystemTag::class);
		$hiddenTag->method('getId')->willReturn(self::HIDDEN_TAG);
		$this->tagManager->method('getTagsByIds')->willReturn([self::HIDDEN_TAG => $hiddenTag]);

		$this->config->app['mcp'][VisibilityGuard::CONFIG_KEY] = json_encode([self::HIDDEN_TAG]);
		$this->guard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $this->tagMapper, $this->tree->filesystemRoot(), $this->tagManager);
	}

	private function build(string $class): object {
		$constructor = (new \ReflectionClass($class))->getConstructor();
		$args = [];
		foreach ($constructor?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			$name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
			if ($name === null || $type->isBuiltin() || $name === \Closure::class) {
				$args[] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : ($name === 'string' ? 'mcp' : null);
				continue;
			}
			if ($name === \Psr\Container\ContainerInterface::class) {
				// A catalog module resolves its tools lazily; they are built here the same way as everything else.
				$args[] = new class(fn (string $id): object => $this->build($id)) implements \Psr\Container\ContainerInterface {
					public function __construct(private \Closure $build) {
					}
					public function get(string $id): mixed {
						return ($this->build)($id);
					}
					public function has(string $id): bool {
						return class_exists($id);
					}
				};
				continue;
			}
			if ($name === \OCA\Mcp\Platform\FileAccess\ActorRoot::class) {
				$args[] = FilesActorRootFixture::create($this, $this->tree->rootFolder());
				continue;
			}
			if ($name === \OCA\Mcp\Modules\Files\Creation\ExclusiveFileCreation::class) {
				$args[] = $this->tree->exclusiveCreation();
				continue;
			}
			if ($name === \OCA\Mcp\Platform\FileAccess\FileReplacement::class) {
				// The port Files registers for itself, as in the app: the guarded replacement of files_replace.
				$args[] = $this->build(\OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement::class);
				continue;
			}
			if ($name === VisibilityGuard::class || $name === \OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class) {
				$args[] = $this->guard;
				continue;
			}
			if ($name === \OCP\IConfig::class) {
				$args[] = $this->config->mock($this);
				continue;
			}
			if ($name === ISystemTagObjectMapper::class) {
				$args[] = $this->tagMapper;
				continue;
			}
			if ($name === ISystemTagManager::class) {
				$args[] = $this->tagManager;
				continue;
			}
			if ($name === IDBConnection::class) {
				$db = $this->createMock(IDBConnection::class);
				$db->method('escapeLikeParameter')->willReturnCallback(fn ($s) => addcslashes($s, '%_\\'));
				$args[] = $db;
				continue;
			}
			if ($name === IAppManager::class) {
				$apps = $this->createMock(IAppManager::class);
				$apps->method('isEnabledForUser')->willReturn(true);
				$args[] = $apps;
				continue;
			}
			if ($name === IUserManager::class) {
				$users = $this->createMock(IUserManager::class);
				$user = $this->createMock(IUser::class);
				$user->method('getUID')->willReturn('alice');
				$users->method('get')->willReturn($user);
				$args[] = $users;
				continue;
			}
			if ($name === \OCP\Share\IManager::class) {
				// Only a listing without node gets shares, so the move reports and NodeAccessInfo stay as before.
				$shares = $this->createMock(\OCP\Share\IManager::class);
				$shares->method('getSharesBy')->willReturnCallback(fn (string $uid, int $type, ?\OCP\Files\Node $node = null): array
					=> $node === null && $type === \OCP\Share\IShare::TYPE_USER ? $this->listedShares : []);
				$shares->method('getShareById')->willReturnCallback(fn (string $id): \OCP\Share\IShare
					=> $this->sharesById[$id] ?? throw new \OCP\Share\Exceptions\ShareNotFound());
				$args[] = $shares;
				continue;
			}
			if ($name === GrantPolicy::class) {
				// The policy every tool reads, also from inside a module (a share type): alice holds every grant.
				$args[] = $this->policy();
				continue;
			}
			if ($name === \OCP\ITagManager::class) {
				// alice's own favorites, the hidden files among them.
				$args[] = $this->favorites;
				continue;
			}
			if ($name === IRootFolder::class) {
				$rootFolder = $this->createMock(IRootFolder::class);
				$rootFolder->method('getUserFolder')->willReturn($this->tree->rootFolder());
				$args[] = $rootFolder;
				continue;
			}
			$reflection = new \ReflectionClass($name);
			$args[] = str_starts_with($name, 'OCA\\Mcp\\') && $reflection->isInstantiable() ? $this->build($name) : $this->createMock($name);
		}
		return \OCA\Mcp\Tests\Unit\Service\BackupDocumentFixture::construct($this, $class, $args, $this->config);
	}

	/**
	 * A user share of alice's own file, as the core would hand it back by id.
	 *
	 * @param string $path user-relative path of the node
	 * @param int $nodeId id of the node
	 * @param string $id provider id of the share
	 * @return \OCP\Share\IShare share created and owned by alice, for bruno
	 */
	private function ownShareOf(string $path, int $nodeId, string $id): \OCP\Share\IShare {
		$share = $this->createMock(\OCP\Share\IShare::class);
		$share->method('getShareType')->willReturn(\OCP\Share\IShare::TYPE_USER);
		$share->method('getSharedWith')->willReturn('bruno');
		$share->method('getSharedBy')->willReturn('alice');
		$share->method('getShareOwner')->willReturn('alice');
		$share->method('getNodeId')->willReturn($nodeId);
		$share->method('getNode')->willReturn($this->tree->node('/alice/files' . $path));
		$share->method('getFullId')->willReturn('ocinternal:' . $id);
		return $share;
	}

	/** @return GrantPolicy one policy for the registry and the modules, with every grant allowed to alice */
	private function policy(): GrantPolicy {
		if ($this->policy !== null) {
			return $this->policy;
		}
		$policy = \OCA\Mcp\Tests\Unit\InMemoryConfig::policy($this->config->mock($this), new \OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore());
		foreach (GrantCatalog::CATALOG as $module => $operations) {
			foreach ($operations as $operation) {
				$policy->setGrant('alice', $module, $operation, true);
			}
		}
		return $this->policy = $policy;
	}

	private function registry(array $modules): ToolRegistry {
		$policy = $this->policy();
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('get')->willReturn($user);

		return new ToolRegistry($modules, $policy, $apps, $users, $this->createMock(LoggerInterface::class));
	}

	/**
	 * Requirement 1: The contract FAILS if ANY tool in Application::MODULES that touches files
	 * is missing from the explicit FILE_TOUCHING_TOOLS audit list.
	 */
	public function testContractFailsIfAnyFileTouchingToolIsMissingFromExplicitMatrix(): void {
		$fileTouchingDiscovered = [];

		foreach (Application::MODULES as $moduleClass) {
			$module = $this->build($moduleClass);
			$this->assertInstanceOf(ToolModule::class, $module);
			foreach ($module->definitions() as $def) {
				$name = $def['name'];
				$mod = $def['module'] ?? '';

				// Identify tools that touch Nextcloud files/folders
				$isFilesModule = ($mod === 'files');
				$isNotesModule = ($mod === 'notes');
				$isTalkFileTool = in_array($name, ['talk_attach_file', 'talk_quote_file'], true);

				if ($isFilesModule || $isNotesModule || $isTalkFileTool) {
					$fileTouchingDiscovered[$name] = true;
				}
			}
		}

		// 1. Every discovered tool MUST be explicitly in the matrix
		foreach (array_keys($fileTouchingDiscovered) as $toolName) {
			$this->assertArrayHasKey(
				$toolName,
				self::FILE_TOUCHING_TOOLS,
				"Tool '{$toolName}' touches files but has NO scenario registered in FILE_TOUCHING_TOOLS matrix!"
			);
		}

		// 2. The matrix must match exactly the set of file-touching tools
		$matrixKeys = array_keys(self::FILE_TOUCHING_TOOLS);
		sort($matrixKeys);
		$discoveredKeys = array_keys($fileTouchingDiscovered);
		sort($discoveredKeys);

		$this->assertSame($discoveredKeys, $matrixKeys, 'Audit matrix and discovered file tools must have 100% parity.');
	}

	/**
	 * Requirement 1: Each tool scenario must hide nodes with DIRECT tag AND ANCESTRAL tag.
	 * In both cases it must return notFound and NEVER leak the secret name in error/result.
	 */
	public function testEveryFileTouchingToolHidesTaggedNodeDirectlyAndViaAncestralFolder(): void {
		// Setup direct tagged file and ancestor folder with tagged ancestral file
		$directFileId = $this->tree->addFile('/alice/files/secret_direct.txt', 'secret direct content');
		$this->tagAssignments[(string)$directFileId] = [self::HIDDEN_TAG];

		$ancestorFolderId = $this->tree->addFolder('/alice/files/SecretFolder');
		$this->tagAssignments[(string)$ancestorFolderId] = [self::HIDDEN_TAG];
		$ancestralFileId = $this->tree->addFile('/alice/files/SecretFolder/secret_ancestral.txt', 'ancestral content');

		// Images
		$directImgId = $this->tree->addFile('/alice/files/secret_direct.jpg', 'img direct', 'image/jpeg');
		$this->tagAssignments[(string)$directImgId] = [self::HIDDEN_TAG];
		$ancestralImgId = $this->tree->addFile('/alice/files/SecretFolder/secret_ancestral.jpg', 'img ancestral', 'image/jpeg');

		// Notes
		$this->tree->addFolder('/alice/files/Notes');
		$directNoteId = $this->tree->addFile('/alice/files/Notes/secret_direct.md', 'note direct');
		$this->tagAssignments[(string)$directNoteId] = [self::HIDDEN_TAG];
		$secretNoteCatId = $this->tree->addFolder('/alice/files/Notes/SecretFolder');
		$this->tagAssignments[(string)$secretNoteCatId] = [self::HIDDEN_TAG];
		$ancestralNoteId = $this->tree->addFile('/alice/files/Notes/SecretFolder/secret_ancestral.md', 'note ancestral');

		/** @var FilesModule $filesModule */
		$filesModule = $this->build(FilesModule::class);
		/** @var NotesModule $notesModule */
		$notesModule = $this->build(NotesModule::class);
		$registry = $this->registry([$filesModule, $notesModule]);

		$secretTokens = ['secret_direct', 'secret_ancestral', 'SecretFolder'];

		// Helper to assert no leaked secret names
		$assertNoLeak = function (string $text) use ($secretTokens): void {
			foreach ($secretTokens as $token) {
				$this->assertStringNotContainsString(
					$token,
					$text,
					"Output leaked hidden token '{$token}': {$text}"
				);
			}
		};

		\OCA\Mcp\Tests\Unit\Tools\Files\Deletion\DeleteVisibilityContract::verify($registry);

		// 1. files_read
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			$res = $registry->call('files_read', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 2. files_edit
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_edit', ['path' => $p, 'content' => 'new', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 3. files_replace
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_replace', ['path' => $p, 'old' => 'foo', 'new' => 'bar', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// PPTX follows the identical direct and ancestor exclusion guards.
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_office_pptx_replace', ['path' => $p, 'find' => 'foo', 'replace' => 'bar', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 3a. files_office_xlsx_set_cells: hidden like a missing file, before the type or the content is looked at
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_office_xlsx_set_cells', ['path' => $p, 'sheet' => 'Plan', 'cells' => ['A1' => 'x'], 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 4. files_checkout
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_checkout', ['path' => $p, 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 5. files_versions_list
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			$res = $registry->call('files_versions_list', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 5a. files_hash: refused before the content is read, like a missing file
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			$res = $registry->call('files_hash', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}
		$this->tree->addFile('/alice/files/hash_control.txt', 'abc');
		$control = $registry->call('files_hash', ['path' => '/hash_control.txt'], 'alice');
		$this->assertSame(md5('abc'), $control['structuredContent']['hashes']['md5']['value'] ?? null, 'positive control: ' . json_encode($control));

		// 5b. files_list_tags
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt', '/SecretFolder'] as $p) {
			$res = $registry->call('files_list_tags', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 5c. files_read_comments: refused before the comments REPORT, like a missing file
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt', '/SecretFolder'] as $p) {
			$res = $registry->call('files_read_comments', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 5d. files_set_tag
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt', '/SecretFolder'] as $p) {
			foreach ([[], ['confirm' => true, 'plan_state' => str_repeat('a', 64), 'confirm_shared' => true]] as $confirm) {
				$res = $registry->call('files_set_tag', ['path' => $p, 'tag' => 'Contract', 'assigned' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// Personal favorites still obey all Files exclusions before either plan or effect.
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt', '/SecretFolder'] as $p) {
			foreach ([[], ['confirm' => true, 'plan_state' => str_repeat('a', 64)]] as $confirm) {
				$res = $registry->call('files_set_favorite', ['path' => $p, 'favorite' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 5e. files_add_comment: plan and confirmed call refused before any DAV request, like a missing file
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt', '/SecretFolder'] as $p) {
			foreach ([[], ['confirm' => true, 'plan_state' => str_repeat('a', 64)]] as $confirm) {
				$res = $registry->call('files_add_comment', ['path' => $p, 'text' => 'Leak?', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 6. files_version_read
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			$res = $registry->call('files_version_read', ['path' => $p, 'version' => '1'], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 7. files_version_restore
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_version_restore', ['path' => $p, 'version' => '1', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 8. files_image_view
		foreach (['/secret_direct.jpg', '/SecretFolder/secret_ancestral.jpg'] as $p) {
			$res = $registry->call('files_image_view', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 9. files_images_view
		$res = $registry->call('files_images_view', ['paths' => ['/secret_direct.jpg', '/SecretFolder/secret_ancestral.jpg']], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$last = end($res['content']);
		$summary = json_decode($last['text'], true);
		$this->assertSame(0, $summary['returned']);
		foreach ($summary['skipped'] as $s) {
			$this->assertSame(CommonMessages::notFound(), $s['reason']);
		}

		// 9b. files_images_view {folder}: the visible image comes back, the hidden ones never, not even as skipped
		$visibleImgId = $this->tree->addFile('/alice/files/visible.jpg', 'img visible', 'image/jpeg');
		$res = $registry->call('files_images_view', ['folder' => '/'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$viewed = [];
		foreach ($res['content'] as $item) {
			if ($item['type'] === 'text' && isset(json_decode($item['text'], true)['path'])) {
				$viewed[] = json_decode($item['text'], true)['path'];
			}
		}
		$this->assertSame(['/visible.jpg'], $viewed);
		$assertNoLeak(json_encode($res));

		// 10. files_image_search, by query and by a tag that marks a hidden image and a visible one
		$res = $registry->call('files_image_search', ['query' => 'secret'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$assertNoLeak($res['content'][0]['text']);
		$holidays = $this->createMock(ISystemTag::class);
		$holidays->method('getId')->willReturn('30');
		$holidays->method('getName')->willReturn('ferias');
		$holidays->method('isUserVisible')->willReturn(true);
		// The exclusion tag is user-visible in the native catalog: only the MCP selection keeps it out.
		$exclusion = $this->createMock(ISystemTag::class);
		$exclusion->method('getId')->willReturn(self::HIDDEN_TAG);
		$exclusion->method('getName')->willReturn('SecretFolder marker');
		$exclusion->method('isUserVisible')->willReturn(true);
		$this->tagManager->method('getAllTags')->willReturn([$holidays, $exclusion]);
		$this->tagMapper->method('getObjectIdsForTags')->willReturn([(string)$directImgId, (string)$ancestralImgId, (string)$visibleImgId]);
		$res = $registry->call('files_image_search', ['tag' => 'ferias'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame(['/visible.jpg'], array_column(json_decode($res['content'][0]['text'], true), 'path'));
		$assertNoLeak($res['content'][0]['text']);
		// A hidden folder answers like a missing one: an empty list would say it is there.
		$res = $registry->call('files_image_search', ['folder' => '/SecretFolder'], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);

		// 10b. files_list_visible_tags: the catalog never names the exclusion tag, by ID, name or count
		$res = $registry->call('files_list_visible_tags', [], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame(['30'], array_column(json_decode($res['content'][0]['text'], true)['tags'], 'id'));
		$this->assertStringNotContainsString('"' . self::HIDDEN_TAG . '"', $res['content'][0]['text']);
		$assertNoLeak($res['content'][0]['text']);

		// 10c. files_search_by_tag: the native rows carry the tag, but only the image the gate admits comes out
		$this->tree->taggedByName['ferias'] = ['/alice/files/secret_direct.jpg', '/alice/files/SecretFolder/secret_ancestral.jpg', '/alice/files/visible.jpg'];
		$this->tagMapper->method('haveTag')->willReturnCallback(fn (array $ids, string $type, string $tagId): bool => $tagId === '30'
			&& in_array((int)$ids[0], [$directImgId, $ancestralImgId, $visibleImgId], true));
		$res = $registry->call('files_search_by_tag', ['tag' => 'ferias'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame(['/visible.jpg'], array_column(json_decode($res['content'][0]['text'], true)['files'], 'path'));
		$assertNoLeak($res['content'][0]['text']);
		$res = $registry->call('files_search_by_tag', ['tag' => 'ferias', 'folder' => '/SecretFolder'], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);

		// 10d. files_list_favorites: hidden favorites (direct, ancestral, by the folder) never come out nor count
		$this->favorites->favorites['alice'] = [$directFileId, $ancestralFileId, $ancestorFolderId, $visibleImgId];
		$res = $registry->call('files_list_favorites', [], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$listed = json_decode($res['content'][0]['text'], true);
		$this->assertSame(['/visible.jpg'], array_column($listed['files'], 'path'));
		$this->assertSame([0, null], [$listed['offset'], $listed['next_offset']]);
		$this->assertSame(['offset', 'limit', 'next_offset', 'files'], array_keys($listed), 'no count of hidden favorites');
		$assertNoLeak($res['content'][0]['text']);
		// files_list tells the favorite state of what it shows
		$entries = json_decode($registry->call('files_list', ['path' => '/'], 'alice')['content'][0]['text'], true);
		$this->assertSame([true], array_values(array_unique(array_column(array_filter($entries, static fn (array $e): bool => $e['path'] === '/visible.jpg'), 'favorite'))));

		// 11. files_list
		$res = $registry->call('files_list', ['path' => '/'], 'alice');
		$assertNoLeak($res['content'][0]['text']);
		$res = $registry->call('files_list', ['path' => '/SecretFolder'], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
		$assertNoLeak($res['content'][0]['text']);

		// 12. files_search
		$res = $registry->call('files_search', ['query' => 'secret'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame([], json_decode($res['content'][0]['text'], true)['files']);
		$assertNoLeak($res['content'][0]['text']);

		// 13. files_tree
		$res = $registry->call('files_tree', ['path' => '/'], 'alice');
		$assertNoLeak($res['content'][0]['text']);
		$res = $registry->call('files_tree', ['path' => '/SecretFolder'], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
		$assertNoLeak($res['content'][0]['text']);

		// 14. files_mkdir (collision and inside hidden folder)
		foreach ([[], ['confirm' => true]] as $confirm) {
			$res = $registry->call('files_mkdir', ['path' => '/secret_direct.txt', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
			$res = $registry->call('files_mkdir', ['path' => '/SecretFolder/newdir', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 14b. files_upload and files_create (collision with a hidden file, inside a hidden folder), confirmed and planned:
		// a hidden folder answers like a missing one and nothing names it; no link is minted and nothing is written.
		foreach (['files_upload' => [], 'files_create' => ['content' => 'x'], 'files_upload_base64' => ['content_base64' => 'eA==']] as $tool => $extra) {
			$res = $registry->call($tool, ['path' => '/secret_direct.txt', 'confirm' => true, 'confirm_shared' => true] + $extra, 'alice');
			$this->assertTrue($res['isError'] ?? false, $tool);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text'], $tool);
			foreach ([true, false] as $confirm) {
				$res = $registry->call($tool, ['path' => '/SecretFolder/novo.txt', 'confirm' => $confirm, 'confirm_shared' => true] + $extra, 'alice');
				$this->assertTrue($res['isError'] ?? false, $tool);
				$this->assertStringStartsWith(CommonMessages::notFound(), $res['content'][0]['text'], $tool);
				$this->assertSame(CreationMessages::createFolderMissing(), $res['content'][0]['text'], $tool);
				$assertNoLeak($res['content'][0]['text']);
			}
		}
		$this->assertArrayNotHasKey('/alice/files/SecretFolder/novo.txt', $this->tree->nodes);

		// 15. files_copy (source hidden, destination hidden, destination collision)
		$this->tree->addFile('/alice/files/visible.txt', 'visible');
		foreach ([[], ['confirm' => true]] as $confirm) {
			foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
				$res = $registry->call('files_copy', ['from' => $p, 'to' => '/dest.txt', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
			$res = $registry->call('files_copy', ['from' => '/visible.txt', 'to' => '/SecretFolder/dest.txt', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
			$res = $registry->call('files_copy', ['from' => '/visible.txt', 'to' => '/secret_direct.txt', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
		}

		// 16. files_move (source hidden, destination hidden, destination collision)
		foreach ([[], ['confirm' => true]] as $confirm) {
			foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
				$res = $registry->call('files_move', ['from' => $p, 'to' => '/dest_move.txt', 'confirm_shared' => true] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
			$res = $registry->call('files_move', ['from' => '/visible.txt', 'to' => '/SecretFolder/dest_move.txt', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
			$res = $registry->call('files_move', ['from' => '/visible.txt', 'to' => '/secret_direct.txt', 'confirm_shared' => true] + $confirm, 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
		}

		// 17. files_move_batch
		$res = $registry->call('files_move_batch', [
			'moves' => [
				['from' => '/secret_direct.txt', 'to' => '/other.txt'],
				['from' => '/SecretFolder/secret_ancestral.txt', 'to' => '/other2.txt'],
				['from' => '/visible.txt', 'to' => '/secret_direct.txt'],
			],
			'mkdirs' => ['/SecretFolder'],
			'confirm' => true,
			'confirm_shared' => true,
		], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		// Batch denied/conflict reasons must be generic notFound / forbidden
		$assertNoLeak($res['content'][0]['text']);
		// A folder created under a hidden one, next to a move that is fine on its own: refused in the plan and in the run.
		$harmless = ['moves' => [['from' => '/visible.txt', 'to' => '/moved.txt']], 'mkdirs' => ['/SecretFolder/newdir'], 'confirm_shared' => true];
		$plan = $filesModule->preview('files_move_batch', $harmless, 'alice');
		$this->assertFalse($plan['ok']);
		$this->assertSame(CommonMessages::notFound(), $plan['mkdirs'][0]['reason']);
		$res = $registry->call('files_move_batch', $harmless + ['confirm' => true], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$assertNoLeak($res['content'][0]['text']);
		$this->assertArrayNotHasKey('/alice/files/SecretFolder/newdir', $this->tree->nodes);
		$this->assertArrayHasKey('/alice/files/visible.txt', $this->tree->nodes, 'nem o movimento inofensivo roda');

		// 18. files_undo_batch: unknown or hidden batch id throws batchNotFound
		$res = $registry->call('files_undo_batch', ['batch_id' => 9999], 'alice');
		$this->assertTrue($res['isError'] ?? false);
		$assertNoLeak($res['content'][0]['text']);

		// 18b. files_list_shares: a hidden node is not found by path and absent from the listing of every share
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			$res = $registry->call('files_list_shares', ['path' => $p], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}
		foreach ([$directFileId, $ancestralFileId, $this->tree->addFile('/alice/files/shared_visible.txt', 'v')] as $nodeId) {
			$share = $this->createMock(\OCP\Share\IShare::class);
			$share->method('getShareType')->willReturn(\OCP\Share\IShare::TYPE_USER);
			$share->method('getSharedWith')->willReturn('bruno');
			$share->method('getSharedBy')->willReturn('alice');
			$share->method('getShareOwner')->willReturn('alice');
			$share->method('getNodeId')->willReturn($nodeId);
			$share->method('getFullId')->willReturn('ocinternal:' . $nodeId);
			$this->listedShares[] = $share;
		}
		$res = $registry->call('files_list_shares', [], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame(['/shared_visible.txt'], array_column(json_decode($res['content'][0]['text'], true)['shares'], 'path'));
		$assertNoLeak($res['content'][0]['text']);

		// 18c. files_share: a hidden node cannot be shared, neither in the plan nor in the confirmed call
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_share', ['path' => $p, 'with' => 'user:alice-colleague'] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 18d. files_unshare: the share of a hidden node is not found by id, in the plan or in the confirmed call, and
		//      the share of a node that is visible still is (so the refusal is the guard's, not a broken fixture)
		$nodes = ['/secret_direct.txt' => $directFileId, '/SecretFolder/secret_ancestral.txt' => $ancestralFileId];
		foreach ($nodes as $p => $nodeId) {
			$this->sharesById['ocinternal:s' . $nodeId] = $this->ownShareOf($p, $nodeId, 's' . $nodeId);
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('files_unshare', ['shareId' => 'ocinternal:s' . $nodeId] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertSame(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}
		$visibleId = $this->tree->nodes['/alice/files/shared_visible.txt']['id'];
		$this->sharesById['ocinternal:visible'] = $this->ownShareOf('/shared_visible.txt', $visibleId, 'visible');
		$res = $registry->call('files_unshare', ['shareId' => 'ocinternal:visible'], 'alice');
		$this->assertArrayNotHasKey('isError', $res);
		$this->assertSame('/shared_visible.txt', $res['structuredContent']['path']);

		// 19. notes_list
		$res = $registry->call('notes_list', [], 'alice');
		$assertNoLeak($res['content'][0]['text']);

		// 19b. notes_search: a query broad enough to match every note never returns a hidden one
		foreach (['e', 'a', 'secret'] as $query) {
			$res = $registry->call('notes_search', ['query' => $query], 'alice');
			$this->assertArrayNotHasKey('isError', $res);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 20. notes_read
		foreach ([$directNoteId, $ancestralNoteId] as $id) {
			$res = $registry->call('notes_read', ['id' => $id], 'alice');
			$this->assertTrue($res['isError'] ?? false);
			$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
			$assertNoLeak($res['content'][0]['text']);
		}

		// 21. notes_create with hidden category: plan or run refuses with notFound, no leakage
		$resPlan = $registry->call('notes_create', ['title' => 'NewNote', 'category' => 'SecretFolder', 'content' => 'hello'], 'alice');
		$this->assertTrue($resPlan['isError'] ?? false);
		$this->assertSame(CommonMessages::notFound(), $resPlan['content'][0]['text']);
		$assertNoLeak($resPlan['content'][0]['text']);

		$resRun = $registry->call('notes_create', ['title' => 'NewNote', 'category' => 'SecretFolder', 'content' => 'hello', 'confirm' => true], 'alice');
		$this->assertTrue($resRun['isError'] ?? false);
		$this->assertSame(CommonMessages::notFound(), $resRun['content'][0]['text']);
		$assertNoLeak($resRun['content'][0]['text']);

		// 22. notes_edit
		foreach ([$directNoteId, $ancestralNoteId] as $id) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('notes_edit', ['id' => $id, 'content' => 'updated'] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 23. notes_move
		foreach ([$directNoteId, $ancestralNoteId] as $id) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('notes_move', ['id' => $id, 'category' => 'General'] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// 24. notes_delete
		foreach ([$directNoteId, $ancestralNoteId] as $id) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$res = $registry->call('notes_delete', ['id' => $id] + $confirm, 'alice');
				$this->assertTrue($res['isError'] ?? false);
				$this->assertStringContainsString(CommonMessages::notFound(), $res['content'][0]['text']);
				$assertNoLeak($res['content'][0]['text']);
			}
		}

		// Every write above was refused in the plan and in the confirmed call: nothing was written, moved, copied or made.
		$this->assertSame([], $this->tree->ops);

		// 25. talk_attach_file
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturnCallback(fn () => $this->tree->rootFolder());
		$resolver = new UserFileResolver($rootFolder, $this->guard, \OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters::inactive($this));
		foreach (['/secret_direct.txt', '/SecretFolder/secret_ancestral.txt'] as $p) {
			try {
				$resolver->resolveShareableFile('alice', $p);
				$this->fail("talk_attach_file did not hide $p");
			} catch (FileAccessException $e) {
				$this->assertSame(TalkMessages::fileNotFound(), $e->getMessage());
				$assertNoLeak($e->getMessage());
			}
		}

		// 26. talk_quote_file
		$directNode = $this->tree->node('/alice/files/secret_direct.txt');
		$ancestralNode = $this->tree->node('/alice/files/SecretFolder/secret_ancestral.txt');

		foreach ([$directNode, $ancestralNode] as $node) {
			$share = $this->createMock(\OCP\Share\IShare::class);
			$share->method('getShareType')->willReturn(\OCP\Share\IShare::TYPE_ROOM);
			$share->method('getSharedWith')->willReturn('token123');
			$share->method('getNode')->willReturn($node);

			$shareManager = $this->createMock(\OCP\Share\IManager::class);
			$shareManager->method('getShareById')->willReturn($share);

			$conv = new Conversation(new ContractTalkRoomStub('token123'), new ContractTalkParticipantStub());

			$attachmentAccess = new AttachmentAccess($shareManager, $this->guard, \OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters::inactive($this));

			try {
				$attachmentAccess->requireRoomShareOf($conv, 'alice', 1);
				$this->fail("talk_quote_file did not hide attachment");
			} catch (ConversationAccessException $e) {
				$this->assertSame(TalkMessages::attachmentNotFound(), $e->getMessage());
				$assertNoLeak($e->getMessage());
			}
		}
	}

	/**
	 * Requirement 3: Write plans (WriteGate preview) of files and notes NEVER cite hidden nodes.
	 * The response must be generic notFound with no secret name.
	 */
	public function testWritePlansNeverCiteHiddenNodes(): void {
		$hiddenFileId = $this->tree->addFile('/alice/files/secret_file.txt', 'secret');
		$this->tagAssignments[(string)$hiddenFileId] = [self::HIDDEN_TAG];

		$hiddenFolderId = $this->tree->addFolder('/alice/files/SecretFolder');
		$this->tagAssignments[(string)$hiddenFolderId] = [self::HIDDEN_TAG];

		$this->tree->addFile('/alice/files/visible.txt', 'visible');

		/** @var FilesModule $filesModule */
		$filesModule = $this->build(FilesModule::class);

		// Preview files_mkdir: collision on hidden folder -> notFound
		try {
			$filesModule->preview('files_mkdir', ['path' => '/SecretFolder'], 'alice');
			$this->fail('plan files_mkdir collision did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview files_mkdir: inside hidden folder -> notFound
		try {
			$filesModule->preview('files_mkdir', ['path' => '/SecretFolder/newdir'], 'alice');
			$this->fail('plan files_mkdir inside hidden folder did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview files_move: destination inside hidden folder -> notFound
		try {
			$filesModule->preview('files_move', ['from' => '/visible.txt', 'to' => '/SecretFolder/dest.txt'], 'alice');
			$this->fail('plan files_move into hidden folder did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview files_move: destination collides with hidden file -> notFound
		try {
			$filesModule->preview('files_move', ['from' => '/visible.txt', 'to' => '/secret_file.txt'], 'alice');
			$this->fail('plan files_move collision with hidden file did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview files_move_batch: hidden item listed in denied with generic reason
		$batchPlan = $filesModule->preview('files_move_batch', [
			'moves' => [
				['from' => '/secret_file.txt', 'to' => '/other.txt'],
				['from' => '/visible.txt', 'to' => '/SecretFolder/dest.txt'],
			],
			'mkdirs' => ['/SecretFolder'],
		], 'alice');

		$this->assertCount(2, $batchPlan['denied']);
		foreach ($batchPlan['denied'] as $d) {
			$this->assertSame(CommonMessages::notFound(), $d['reason']);
		}
		// Excluded mkdir destinations use the generic refusal and never promise creation.
		$this->assertSame(['path' => '/SecretFolder', 'exists' => false, 'willCreate' => false,
			'reason' => CommonMessages::notFound()], $batchPlan['mkdirs'][0]);
		$this->assertFalse($batchPlan['ok']);

		// Notes preview
		$this->tree->addFolder('/alice/files/Notes');
		$hiddenNoteId = $this->tree->addFile('/alice/files/Notes/secret_note.md', 'note');
		$this->tagAssignments[(string)$hiddenNoteId] = [self::HIDDEN_TAG];

		/** @var NotesModule $notesModule */
		$notesModule = $this->build(NotesModule::class);

		// Preview notes_edit on hidden note -> notFound
		try {
			$notesModule->preview('notes_edit', ['id' => $hiddenNoteId, 'content' => 'new'], 'alice');
			$this->fail('plan notes_edit on hidden note did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview notes_move on hidden note -> notFound
		try {
			$notesModule->preview('notes_move', ['id' => $hiddenNoteId, 'category' => 'General'], 'alice');
			$this->fail('plan notes_move on hidden note did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// Preview notes_delete on hidden note -> notFound
		try {
			$notesModule->preview('notes_delete', ['id' => $hiddenNoteId], 'alice');
			$this->fail('plan notes_delete on hidden note did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}
	}

	/**
	 * V7/V12: a collision with an excluded node uses the generic resource refusal.
	 */
	public function testCollisionWithHiddenNodeReturnsGenericNotFound(): void {
		$hiddenFileId = $this->tree->addFile('/alice/files/existing_secret.txt', 'secret');
		$this->tagAssignments[(string)$hiddenFileId] = [self::HIDDEN_TAG];

		$reorg = $this->build(Reorganization::class);
		$root = $this->tree->rootFolder();

		// 1. mkdir collision with hidden node
		try {
			$reorg->mkdir($root, 'alice', '/existing_secret.txt', true);
			$this->fail('mkdir on hidden node did not fail');
		} catch (ToolFailure $e) {
			// Must match CommonMessages::notFound() exactly, no extra hint
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// 2. copy collision with hidden node
		$this->tree->addFile('/alice/files/normal.txt', 'normal');
		try {
			$reorg->copy($root, 'alice', '/normal.txt', '/existing_secret.txt', null, true);
			$this->fail('copy on hidden node did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}

		// 3. move collision with hidden node
		try {
			$reorg->move($root, 'alice', '/normal.txt', '/existing_secret.txt', null, true);
			$this->fail('move on hidden node did not fail');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}
	}
	/**
	 * FH-63: an exclusion tag put on the file, or on an ancestor folder, while files_hash reads the content is seen by
	 * the second admission through the real guard (its caches dropped), so no hash of a now excluded item is answered.
	 */
	public function testFilesHashSeesAnExclusionTaggedDuringTheRead(): void {
		$direct = $this->tree->addFile('/alice/files/live.txt', 'abc');
		$folder = $this->tree->addFolder('/alice/files/Live');
		$this->tree->addFile('/alice/files/Live/inner.txt', 'abc');
		$registry = $this->registry([$this->build(FilesModule::class)]);
		foreach (['/live.txt' => $direct, '/Live/inner.txt' => $folder] as $path => $tagged) {
			$this->tagAssignments = [];
			$this->guard->clearCache();
			$clean = $registry->call('files_hash', ['path' => $path], 'alice');
			$this->assertSame(md5('abc'), $clean['structuredContent']['hashes']['md5']['value'] ?? null, 'control: ' . json_encode($clean));
			$resolutions = 0;
			$this->tree->beforeGet = function (string $resolved) use ($path, $tagged, &$resolutions): void {
				if ($resolved === '/alice/files' . $path && ++$resolutions === 2) {
					$this->tagAssignments[(string)$tagged] = [self::HIDDEN_TAG];
				}
			};
			$out = $registry->call('files_hash', ['path' => $path], 'alice');
			$this->tree->beforeGet = null;
			$this->assertSame(2, $resolutions, $path);
			$this->assertSame(\OCA\Mcp\Mcp\Tools\Results\ToolResult::error(CommonMessages::notFound()), $out, $path);
		}
		$this->assertSame([], $this->tree->ops);
	}

	/** FH-63: a file without read permission answers files_hash with the whole envelope of a path that does not exist. */
	public function testFilesHashAnswersAnUnreadableFileLikeAMissingOne(): void {
		$this->tree->addFile('/alice/files/unreadable.txt', 'abc', 'text/plain', ['readable' => false]);
		$this->tree->addFolder('/alice/files/UnreadableFolder', ['readable' => false]);
		$registry = $this->registry([$this->build(FilesModule::class)]);
		$missing = $registry->call('files_hash', ['path' => '/missing.txt'], 'alice');
		$this->assertSame(\OCA\Mcp\Mcp\Tools\Results\ToolResult::error(CommonMessages::notFound()), $missing);
		foreach (['/unreadable.txt', '/UnreadableFolder'] as $path) {
			$this->assertSame(json_encode($missing), json_encode($registry->call('files_hash', ['path' => $path], 'alice')), $path);
		}
	}

	/** V7/V12: hidden collisions and failed collision resolution refuse before effects. */
	public function testV7HiddenDestinationAndResolutionFailureUseGenericRefusal(): void {
		$this->tree->addFile('/alice/files/source.txt', 'source');
		$id = $this->tree->addFile('/alice/files/private.txt', 'private');
		$this->tagAssignments[(string)$id] = [self::HIDDEN_TAG];
		$registry = $this->registry([$this->build(FilesModule::class)]);
		foreach ([false, true] as $resolutionFails) {
			$this->tree->beforeGet = $resolutionFails ? static function (string $path): void {
				if ($path === '/alice/files/private.txt') {
					throw new \RuntimeException('/private.txt metadata unavailable');
				}
			} : null;
			foreach ([
				['files_mkdir', ['path' => '/private.txt']],
				['files_copy', ['from' => '/source.txt', 'to' => '/private.txt']],
				['files_move', ['from' => '/source.txt', 'to' => '/private.txt']],
				['files_create', ['path' => '/private.txt', 'content' => 'new']],
				['files_upload', ['path' => '/private.txt']],
				['files_upload_base64', ['path' => '/private.txt', 'content_base64' => 'eA==']],
			] as [$tool, $args]) {
				foreach ([false, true] as $confirm) {
					$out = $registry->call($tool, $args + ['confirm' => $confirm], 'alice');
					$this->assertSame(\OCA\Mcp\Mcp\Tools\Results\ToolResult::error(CommonMessages::notFound()), $out, $tool);
				}
			}
		}
		$this->tree->beforeGet = null;
		foreach (['files_create' => ['content' => 'new'], 'files_upload' => []] as $tool => $extra) {
			foreach ([false, true] as $confirm) {
				$out = $registry->call($tool, ['path' => '/private.txt', 'confirm' => $confirm] + $extra, 'alice');
				$this->assertSame(\OCA\Mcp\Mcp\Tools\Results\ToolResult::error(CommonMessages::notFound()), $out, $tool);
			}
		}
		$this->assertSame([], $this->tree->ops);
	}

	/** V1/V12: identical input, first excluded, then absent; compare the complete wire result. */
	public function testV1ExcludedAndMissingToolsAreByteIdentical(): void {
		$id = $this->tree->addFile('/alice/files/private.jpg', 'private', 'image/jpeg');
		$this->tagAssignments[(string)$id] = [self::HIDDEN_TAG];
		$folderId = $this->tree->addFolder('/alice/files/private');
		$this->tagAssignments[(string)$folderId] = [self::HIDDEN_TAG];
		$noteId = $this->tree->addFile('/alice/files/Notes/private.md', 'private note');
		$this->tagAssignments[(string)$noteId] = [self::HIDDEN_TAG];
		$this->sharesById['ocinternal:private'] = $this->ownShareOf('/private.jpg', $id, 'private');
		$registry = $this->registry([$this->build(FilesModule::class), $this->build(NotesModule::class)]);
		$cases = [
			['files_read', ['path' => '/private.jpg']],
			['files_image_view', ['path' => '/private.jpg']],
			['files_images_view', ['paths' => ['/private.jpg']]],
			['files_versions_list', ['path' => '/private.jpg']],
			['files_hash', ['path' => '/private.jpg']],
			['files_hash', ['path' => '/private']],
			['files_download', ['path' => '/private.jpg']],
			['files_download', ['path' => '/private']],
			['files_replace_base64', ['path' => '/private.jpg', 'content_base64' => 'eA==', 'etag' => 'e']],
			['files_list_tags', ['path' => '/private.jpg']],
			['files_list_tags', ['path' => '/private']],
			['files_read_comments', ['path' => '/private.jpg']],
			['files_read_comments', ['path' => '/private']],
			['files_set_tag', ['path' => '/private.jpg', 'tag' => 'Contract', 'assigned' => true]],
			['files_set_tag', ['path' => '/private', 'tag_id' => '7', 'assigned' => false]],
			['files_set_favorite', ['path' => '/private.jpg', 'favorite' => true]],
			['files_set_favorite', ['path' => '/private', 'favorite' => false]],
			['files_add_comment', ['path' => '/private.jpg', 'text' => 'Hi']],
			['files_add_comment', ['path' => '/private', 'text' => 'Hi']],
			['files_version_read', ['path' => '/private.jpg', 'version' => '1']],
			['files_version_restore', ['path' => '/private.jpg', 'version' => '1']],
			['files_edit', ['path' => '/private.jpg', 'content' => 'x']],
			['files_replace', ['path' => '/private.jpg', 'old' => 'a', 'new' => 'b']],
			['files_office_pptx_replace', ['path' => '/private.jpg', 'find' => 'a', 'replace' => 'b']],
			['files_checkout', ['path' => '/private.jpg']],
			['files_copy', ['from' => '/private.jpg', 'to' => '/new/deep/copy.jpg']],
			['files_move', ['from' => '/private.jpg', 'to' => '/new/deep/move.jpg']],
			['files_list_shares', ['path' => '/private.jpg']],
			['files_share', ['path' => '/private.jpg', 'with' => 'user:bruno']],
			['files_list', ['path' => '/private']],
			['files_tree', ['path' => '/private']],
			['files_search', ['query' => 'private', 'mode' => 'name']],
			['files_image_search', ['folder' => '/private']],
			['files_images_view', ['folder' => '/private']],
			['files_unshare', ['shareId' => 'ocinternal:private']],
			['notes_read', ['id' => $noteId]],
			['notes_edit', ['id' => $noteId, 'content' => 'updated']],
			['notes_move', ['id' => $noteId, 'category' => 'Other']],
			['notes_delete', ['id' => $noteId]],
		];
		foreach ($cases as [$tool, $args]) {
			foreach ([false, true] as $confirm) {
				$write = in_array($tool, ['files_set_favorite', 'files_set_tag', 'files_version_restore', 'files_edit', 'files_replace', 'files_office_pptx_replace', 'files_checkout', 'files_copy', 'files_move', 'files_share', 'files_unshare', 'notes_edit', 'notes_move', 'notes_delete'], true);
				$input = $write ? $args + ['confirm' => $confirm] : $args;
				$excluded = $registry->call($tool, $input, 'alice');
				$nodes = $this->tree->nodes;
				unset($this->tree->nodes['/alice/files/private.jpg'], $this->tree->nodes['/alice/files/private'], $this->tree->nodes['/alice/files/Notes/private.md']);
				$this->guard->clearCache();
				$missing = $registry->call($tool, $input, 'alice');
				$this->tree->nodes = $nodes;
				$this->guard->clearCache();
				$this->assertSame(json_encode($missing), json_encode($excluded), $tool);
			}
		}
		$this->assertSame([], $this->tree->ops);
	}

	/** V2/V3/V14 contract only: each operation uses the current tree and tag state. */
	public function testV14RepeatedOperationsReflectTagAndMoveChanges(): void {
		$folder = $this->tree->addFolder('/alice/files/private');
		$this->tagAssignments[(string)$folder] = [self::HIDDEN_TAG];
		$id = $this->tree->addFile('/alice/files/item.txt', 'public text');
		$registry = $this->registry([$this->build(FilesModule::class)]);
		$read = fn (string $path): array => $registry->call('files_read', ['path' => $path], 'alice');
		$this->assertArrayNotHasKey('isError', $read('/item.txt'));
		$this->tagAssignments[(string)$id] = [self::HIDDEN_TAG];
		$this->guard->clearCache(); // request boundary; real auth sessions/events are certified in A4
		$this->assertTrue($read('/item.txt')['isError']);
		unset($this->tagAssignments[(string)$id]);
		$this->guard->clearCache();
		$this->assertArrayNotHasKey('isError', $read('/item.txt'));
		$this->tree->node('/alice/files/item.txt')->move('/alice/files/private/item.txt');
		$this->guard->clearCache();
		$this->assertTrue($read('/private/item.txt')['isError']);
		$this->tree->node('/alice/files/private/item.txt')->move('/alice/files/item.txt');
		$this->guard->clearCache();
		$this->assertArrayNotHasKey('isError', $read('/item.txt'));
		$this->tree->addFile('/alice/files/private/new/deep/item.txt', 'created outside MCP');
		$this->guard->clearCache();
		$this->assertTrue($read('/private/new/deep/item.txt')['isError']);
	}

}

final class ContractTalkRoomStub {
	public function __construct(private string $token) {}
	public function getToken(): string { return $this->token; }
}

final class ContractTalkParticipantStub {
	public function getPermissions(): int { return 128; }
}
