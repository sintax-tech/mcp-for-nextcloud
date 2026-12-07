<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope as Scope;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** #67: simulate the groupfolders 22.0.7 inShare ACL, without starting a native server. */
final class FilesScopeResourcesTest extends TestCase {
	private ?IUser $active;
	private IUser $admin;
	private IUser $target;
	private int $permissions = Constants::PERMISSION_READ;
	private bool $failListing = false;
	private bool $failRoot = false;
	private bool $enabled = true;
	private bool $exists = true;
	/** @var list<string> Accounts that resolve a native root or list its children. */
	private array $readers = [];
	/** @var list<?string> Exact volatile-user transitions, including restoration to no active account. */
	private array $switches = [];

	/** @return void Each simulated HTTP request starts as the administrator. */
	protected function setUp(): void {
		$this->admin = $this->user('admin');
		$this->target = $this->user('alice');
		$this->active = $this->admin;
	}

	/** @return iterable<string,array{string}> All three source operations, including personal descriptions. */
	public static function reads(): iterable {
		foreach (['candidates', 'named', 'inaccessible'] as $operation) yield $operation => [$operation];
	}

	/** @param string $operation Source operation. @return void READ suffices, even without UPDATE/CREATE/SHARE. */
	#[DataProvider('reads')]
	public function testReadOnlyTeamFolderUsesTheTargetContext(string $operation): void {
		$native = $this->native();
		$result = $this->read($native, $operation);
		if ($operation === 'candidates') {
			$this->assertSame(['3'], array_column($result['items'], 'id'));
			$this->assertSame('2', $result['parent']['id']);
		} elseif ($operation === 'named') {
			$this->assertSame([true], array_column($result, 'found'));
			$this->assertSame('/Team', $result[0]['path']);
		} else {
			$this->assertSame([], $result);
		}
		$this->assertSame(['alice'], array_values(array_unique($this->readers)));
		$this->assertSame($this->admin, $this->active);
	}

	/** @param string $operation Source operation. @return void CLI/internal callers need no previous login; metadata is read as the target and null is restored. */
	#[DataProvider('reads')]
	public function testSessionlessCallReadsAsTheTargetAndRestoresNull(string $operation): void {
		$this->active = null;
		$result = $this->read($this->native(), $operation);
		$observed = match ($operation) {
			'candidates' => array_column($result['items'], 'id'),
			'named' => array_column($result, 'found'),
			'inaccessible' => $result,
		};
		$this->assertSame(match ($operation) { 'candidates' => ['3'], 'named' => [true], 'inaccessible' => [] }, $observed);
		$this->assertSame(['alice'], array_values(array_unique($this->readers)));
		$this->assertSame(['alice', null], $this->switches);
		$this->assertNull($this->active);
	}

	/** @return void An unreadable folder and an absent ID return the same generic refusal, without metadata. */
	public function testUnreadableParentIsIndistinguishableFromMissingParent(): void {
		$this->permissions = 0;
		$native = $this->native();
		foreach (['2', '999'] as $id) {
			try {
				$native->candidates('alice', 'files', '', 1, $id);
				$this->fail('An unreadable or missing parent was admitted');
			} catch (InvalidArgumentException $error) {
				$this->assertSame('Invalid request', $error->getMessage());
			}
			$this->assertSame([$id], $native->inaccessible('alice', 'files', [$id]));
			$this->assertSame([['id' => $id, 'found' => false, 'name' => null, 'path' => null, 'excluded' => false]], $native->describe('alice', 'files', [$id]));
			$this->assertSame($this->admin, $this->active);
		}
	}

	/** @return void Native root/listing failures restore the exact previous context, including null, before propagating unavailability. */
	public function testNativeFailureRestoresThePreviousActiveUser(): void {
		foreach ([$this->admin, null] as $previous) {
			$this->active = $previous;
			foreach ([false, true] as $rootFails) {
				$this->failRoot = $rootFails;
				$this->failListing = !$rootFails;
				try {
					$this->native()->candidates('alice', 'files', '', 1, '2');
					$this->fail('Native failure was hidden');
				} catch (PolicyUnavailable $error) {
					$this->assertInstanceOf(RuntimeException::class, $error->getPrevious());
					$this->assertSame(['alice'], array_values(array_unique($this->readers)));
					$this->assertSame(['alice', $previous?->getUID()], array_slice($this->switches, -2));
					$this->assertSame($previous, $this->active);
				}
			}
		}
	}

	/** @return void Personal scope descriptions and the same-user picker keep READ-only access. */
	public function testPersonalScopeKeepsTheSameUserAndReadableNames(): void {
		$this->active = $this->target;
		$native = $this->native();
		$this->assertSame(1, $native->candidates('alice', 'files', 'child', 1, '2')['total']);
		$this->assertSame('Team', $native->describe('alice', 'files', ['2'])[0]['name']);
		$scopes = $this->createMock(\OCA\Mcp\Db\ResourceScopeMapper::class);
		$scopes->method('forUser')->with('alice')->willReturn(['files' => ['items' => ['2']]]);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn () => $this->active);
		$personal = new \OCA\Mcp\Controller\MyScopeController('mcp', $this->createMock(\OCP\IRequest::class), $scopes, $native, $session);
		$response = $personal->index();
		$this->assertSame(200, $response->getStatus());
		$this->assertSame([['id' => '2', 'found' => true, 'name' => 'Team', 'path' => '/Team']], $response->getData()['modules']['files']['items']);
		$this->assertSame(403, $personal->index('admin')->getStatus());
		$this->assertSame($this->target, $this->active);
	}

	/** @return void Missing, disabled or mismatched target fails closed with or without a previous active user, before any native root lookup. */
	public function testUnavailableIdentityFailsClosedBeforeReadingTheTree(): void {
		foreach ([$this->admin, null] as $previous) {
			foreach (['missing', 'disabled', 'mismatched'] as $case) {
				$this->exists = $case !== 'missing';
				$this->enabled = $case !== 'disabled';
				$this->target = $this->user($case === 'mismatched' ? 'bob' : 'alice');
				$this->active = $previous;
				try {
					$this->native()->candidates('alice', 'files', '', 1, '2');
					$this->fail('Unavailable identity was admitted');
				} catch (PolicyUnavailable $error) {
					$this->assertSame('Native resources unavailable', $error->getMessage());
					$this->assertSame([], $this->readers);
					$this->assertSame([], $this->switches);
					$this->assertSame($previous, $this->active);
				}
			}
		}
	}

	/** @param Scope\NativeResourceEnumerator $native Real enumerator. @param string $operation Operation. @return array Source response. */
	private function read(Scope\NativeResourceEnumerator $native, string $operation): array {
		return match ($operation) {
			'candidates' => $native->candidates('alice', 'files', '', 1, '2'),
			'named' => $native->describe('alice', 'files', ['2']),
			'inaccessible' => $native->inaccessible('alice', 'files', ['2']),
		};
	}

	/** @return Scope\NativeResourceEnumerator Real source with only the native filesystem and session simulated. */
	private function native(): Scope\NativeResourceEnumerator {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn () => $this->active);
		$session->expects($this->never())->method('setUser');
		$session->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user): void { $this->switches[] = $user?->getUID(); $this->active = $user; });
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturnCallback(fn () => $this->exists ? $this->target : null);
		$child = $this->folder(3, '/alice/files/Team/Child');
		$hidden = $this->folder(4, '/alice/files/Team/Hidden', false);
		$team = $this->folder(2, '/alice/files/Team');
		$team->method('getDirectoryListing')->willReturnCallback(function () use ($child, $hidden): array {
			$this->readers[] = $this->active?->getUID() ?? '';
			if ($this->failListing) throw new RuntimeException('Native listing failed');
			return [$child, $hidden];
		});
		$root = $this->folder(1, '/alice/files');
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/alice/files')));
		// MountProvider:233 sets inShare for a foreign actor. ACLCacheWrapper:42–65 then requires READ+SHARE.
		$root->method('getById')->willReturnCallback(function (int $id) use ($team): array {
			$minimum = Constants::PERMISSION_READ | ($this->active?->getUID() === 'alice' ? 0 : Constants::PERMISSION_SHARE);
			return $id === 2 && ($this->permissions & $minimum) === $minimum ? [$team] : [];
		});
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->with('alice')->willReturnCallback(function () use ($root): Folder {
			$this->readers[] = $this->active?->getUID() ?? '';
			if ($this->failRoot) throw new RuntimeException('Native root failed');
			return $root;
		});
		$guard = $this->createMock(VisibilityGuard::class);
		$guard->method('isVisible')->willReturn(true);
		return new Scope\NativeResourceEnumerator($roots, $this->createMock(Scope\NativeCalendars::class), $guard,
			$this->createMock(Scope\DeckScopeResources::class), new Scope\MailScopeResources($this->createMock(Scope\NativeMailAccounts::class)),
			$this->createMock(Scope\NativeTables::class), $this->createMock(Scope\NativeNotes::class),
			$this->createMock(Scope\NativeTalkConversations::class), $session, $users);
	}

	/** @param string $uid Account ID. @return IUser Target has live enabled status. */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		return $user;
	}

	/** @param int $id Native ID. @param string $path Native path. @param bool $readable READ bit. @return Folder Folder with no write authority. */
	private function folder(int $id, string $path, bool $readable = true): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn($path);
		$folder->method('getName')->willReturn(basename($path));
		$folder->method('isReadable')->willReturn($readable);
		$folder->method('isUpdateable')->willReturn(false);
		$folder->method('isCreatable')->willReturn(false);
		$folder->method('isShareable')->willReturn(false);
		foreach (['newFile', 'newFolder', 'delete', 'move', 'copy'] as $method) $folder->expects($this->never())->method($method);
		return $folder;
	}
}
