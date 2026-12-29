<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/../../Tools/Forms/NativeFormsFixture.php';

use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Deletion\{DeleteFormFlow, DeleteFormHandler, DeleteFormPreview};
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{DeleteFormFiles, DeleteFormNative};
use OCA\Mcp\Modules\Forms\Presentation\DeleteFormMessages;
use OCA\Mcp\Modules\Forms\Tools\DeleteForm;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\{Folder, IRootFolder};
use OCP\Files\Storage\{ILockingStorage, IStorage};
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Synthetic Forms graph exercising the real read, storage lock, recheck and verification. */
final class DeleteFormHarness {
	public bool $exists = true;
	public bool $partial = false;
	public bool $lockHeld = false;
	public int $counts = 0;
	public ?int $respondAt = null;
	public array $calls = [];
	public array $matches = [];
	public array $nodes = [];
	public int $uploadId = 0;
	public bool $allowed = true;
	public array $header = ['id' => 5, 'ownerId' => 'alice', 'state' => 1, 'title' => 'Trial', 'access' => [], 'fileId' => null];
	public array $shares = [['id' => 7, 'shareType' => IShare::TYPE_LINK, 'shareWith' => 'secret-link', 'permissions' => ['submit']]];

	/** @return object Synthetic owner-only native form. */
	public function getFormIfAllowed(int $id): object {
		if ($this->header['ownerId'] !== 'alice' || !in_array($id, [5, 6], true) || !$this->allowed) {
			throw new ToolFailure(DeleteFormMessages::refused());
		}
		return $this->findById($id);
	}

	/** @return object Unfiltered native readback. */
	public function findById(int $id): object {
		if ($id === 5 && !$this->exists) {
			throw new DoesNotExistException('gone');
		}
		return new class(['id' => $id] + $this->header) {
			public function __construct(private array $header) {}
			public function getId(): int { return $this->header['id']; }
			public function getOwnerId(): string { return $this->header['ownerId']; }
			public function getState(): int { return $this->header['state']; }
			public function read(): array { return $this->header; }
		};
	}

	/** @return list<object> Questions including removed ones. */
	public function findByForm(int $id, bool $deleted): array {
		return $id === 5 && !$this->exists ? [] : [new class {
			public function getId(): int { return 51; }
			public function read(): array { return ['id' => 51, 'order' => 0, 'text' => "Question\u{202e}"]; }
		}];
	}

	/** @return list<object> Options. */
	public function findByQuestions(array $ids): array { return []; }
	/** @return list<array> Native share rows. */
	public function getShares(int $id): array { return $this->exists || $id === 6 ? $this->shares : []; }
	/** @return int Fresh count that can change at the final check. */
	public function countSubmissions(int $id): int { return (int)(++$this->counts === $this->respondAt); }

	/** @return list<object> Files IDs that native deletion will look up. */
	public function findByFormId(int $id): array {
		return $this->uploadId === 0 ? [] : [new class($this->uploadId) {
			public function __construct(private int $id) {}
			public function getFileId(): int { return $this->id; }
		}];
	}

	/** @param object $form Last owner-approved form. */
	public function deleteForm(object $form): void {
		$this->calls[] = [$form->getId(), $this->lockHeld];
		$this->exists = $this->partial;
	}

	/** @return DeleteFormFlow Production flow backed by explicit native doubles. */
	public function flow(TestCase $test, PlanState $tokens): DeleteFormFlow {
		$locking = $test->getMockBuilder(ILockingProvider::class)->getMock();
		$storage = $test->getMockBuilder(DeleteFormLockingStorage::class)->getMock();
		$storage->method('instanceOfStorage')->willReturn(true);
		$storage->method('acquireLock')->with('files/Forms', ILockingProvider::LOCK_EXCLUSIVE, $locking)
			->willReturnCallback(function (): void { $this->lockHeld = true; });
		$storage->method('releaseLock')->with('files/Forms', ILockingProvider::LOCK_EXCLUSIVE, $locking)
			->willReturnCallback(function (): void { $this->lockHeld = false; });
		$root = $test->getMockBuilder(Folder::class)->getMock();
		$root->method('getStorage')->willReturn($storage);
		$root->method('getInternalPath')->willReturn('files');
		$root->method('getById')->willReturnCallback(fn (int $id): array => $this->matches[$id] ?? []);
		$roots = $test->getMockBuilder(IRootFolder::class)->getMock();
		$roots->method('getUserFolder')->with('alice')->willReturn($root);
		$parent = $test->getMockBuilder(Folder::class)->getMock();
		$parent->method('getDirectoryListing')->willReturnCallback(fn (): array => $this->nodes);
		$paths = new class($parent) {
			public function __construct(private Folder $parent) {}
			public function getFormsFolder(string $actor): Folder { return $this->parent; }
		};
		$config = $test->getMockBuilder(IConfig::class)->getMock();
		$config->method('getSystemValueBool')->with('filelocking.enabled', true)->willReturn(true);
		$protection = (new \ReflectionClass(EffectiveProtection::class))->newInstanceWithoutConstructor();
		$files = new DeleteFormFiles($roots, $protection, $config, $locking);
		$native = $test->getMockBuilder(DeleteFormNative::class)->onlyMethods(['open'])->disableOriginalConstructor()->getMock();
		(new \ReflectionProperty(DeleteFormNative::class, 'files'))->setValue($native, $files);
		$native->method('open')->willReturnCallback(fn (string $actor): array => ['actor' => $actor, 'version' => '5.5.2',
			'canReadFiles' => false, 'paths' => $paths, 'service' => $this, 'mapper' => $this, 'questions' => $this,
			'options' => $this, 'uploads' => $this, 'submissions' => $this]);
		return new DeleteFormFlow($native, $tokens);
	}

	/** @return FormsModule Module bound to the production deletion tool. */
	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tool = new DeleteForm(new DeleteFormHandler($flow), new DeleteFormPreview($flow));
		return new FormsModule(new class($tool) implements ContainerInterface {
			public function __construct(private DeleteForm $tool) {}
			public function get(string $id): mixed { return $this->has($id) ? $this->tool : throw new \LogicException($id); }
			public function has(string $id): bool { return $id === DeleteForm::class; }
		});
	}
}

/** Core storage shape required by the transactional guard. */
interface DeleteFormLockingStorage extends IStorage, ILockingStorage {}
