<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Notes\Checking\NoteScope;
use OCA\Mcp\Modules\Notes\Locating\NotesFolderResolver;
use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCA\Mcp\Modules\Notes\Locating\ScopedNotesRepository;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/** Stateful folder identities and policy; no Files scope is ever consulted by Notes. */
final class NoteScopeFixture {
	public FakeTree $tree;
	public NoteScope $scope;
	public VisibilityGuard $visibility;
	public ScopedNotesRepository $notes;
	public \OCA\Mcp\Modules\Notes\Integration\NotesScopeResources $source;
	/** @var list<string>|null Effective Notes restriction of the current operation. */
	public ?array $items = null;
	/** @var list<\OCA\Mcp\Access\ResourceScope\Groups\GroupScope> Independent group predicates. */
	public array $groups = [];
	public bool $unavailable = false;
	public string $notesPath = 'Notes';
	/** @var list<string> Paths hidden by global exclusion. */
	public array $hidden = [];

	/** @param TestCase $test PHPUnit owner for native doubles. */
	public function __construct(TestCase $test) {
		$mock = static fn (string $class): object => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$this->tree = new FakeTree($test);
		$this->tree->addFile('/alice/files/Notes/selected/a.md', 'selected text', 'text/markdown');
		$this->tree->addFile('/alice/files/Notes/other/b.md', 'secret text', 'text/markdown');
		$this->tree->addFile('/alice/files/Notes/root.md', 'root text', 'text/markdown');
		$root = $mock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn () => $this->tree->rootFolder());
		$config = $mock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn () => json_encode(['notesPath' => $this->notesPath]));
		$policy = $mock(GrantPolicy::class);
		$policy->method('operationUser')->willReturn('alice');
		$policy->method('scopeItems')->willReturnCallback(function (string $uid, string $module): ?array {
			TestCase::assertSame('alice', $uid);
			TestCase::assertSame('notes', $module, 'D4 forbids consulting Files scope for Notes');
			if ($this->unavailable) { throw new PolicyUnavailable('unavailable'); }
			$items = $this->items;
			foreach ($this->groups as $group) {
				if ($group->module === 'notes') {
					$items = $items === null ? $group->items : array_values(array_intersect($items, $group->items));
				}
			}
			return $items;
		});
		$policy->method('scopeSnapshot')->willReturnCallback(function (): \OCA\Mcp\Access\ResourceScope\ScopeGuard {
			if ($this->unavailable) { throw new PolicyUnavailable('unavailable'); }
			$type = new \ReflectionClass(\OCA\Mcp\Access\ResourceScope\ScopeGuard::class);
			$snapshot = $type->newInstanceWithoutConstructor();
			$type->getConstructor()->invoke($snapshot,
				$this->items === null ? [] : ['notes' => ['policyRev' => '1', 'items' => $this->items]], $this->groups);
			return $snapshot;
		});
		$guard = $mock(VisibilityGuard::class);
		$this->visibility = $guard;
		$guard->method('isVisible')->willReturnCallback(fn ($node): bool => !in_array($node->getPath(), $this->hidden, true));
		$folders = new NotesFolderResolver($root, $config);
		$this->scope = new NoteScope($policy, $root, $folders, $guard);
		$this->source = new \OCA\Mcp\Modules\Notes\Integration\NotesScopeResources($root, $folders, $guard);
		$this->notes = new ScopedNotesRepository(new NotesRepository($root, $config, null, $folders), $this->scope);
	}

	/** @param TestCase $test PHPUnit native-double owner. @return \OCA\Mcp\Modules\Notes\NotesModule Tools with the scoped repository. */
	public function module(TestCase $test): \OCA\Mcp\Modules\Notes\NotesModule {
		$mock = static fn (string $class): object => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$apps = $mock(\OCP\App\IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = \OCA\Mcp\Tests\Unit\Tools\FakeUsers::manager($test, \OCA\Mcp\Tests\Unit\Tools\FakeUsers::DEFAULTS);
		$access = new \OCA\Mcp\Platform\FileAccess\NodeAccessInfo($users, $this->tree->shareManager());
		return \OCA\Mcp\Tests\Unit\Tools\Notes\NotesTestModule::build($this->notes, $apps, $users,
			new \OCA\Mcp\Platform\FileAccess\SharedWriteGuard($access), $access, $this->visibility, writes: $this->tree->contentOverwrite());
	}

	/** @param string $relative Folder relative to Notes. @return string Persisted native fileId. */
	public function id(string $relative): string {
		return (string)$this->tree->node('/alice/files/Notes/' . $relative)->getId();
	}
}
