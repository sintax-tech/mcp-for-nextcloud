<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Locating\FileConversationFinder;
use OCA\Mcp\Modules\Talk\Locating\FileRoomGate;
use OCA\Mcp\Modules\Talk\Locating\FileRoomReference;
use OCA\Mcp\Modules\Talk\Presentation\FileConversationView;
use OCA\Mcp\Modules\Talk\Reading\ResolveFileConversationHandler;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Alice's Files tree and Talk rooms for the file conversation tests, with every native call recorded in $calls, so a
 * test can prove that a lookup only read: no room is created, joined, opened or marked as read.
 */
final class FileConversationWorld {
	/** The actor's root. */
	public const ROOT = '/alice/files';

	/** Whether alice holds files.read. */
	public bool $filesGranted = true;

	/** Whether Guests lets alice reach Files. */
	public bool $guestsAllow = true;

	/** @var array<string, int> folder path => folder id */
	public array $folders = ['/Projects' => 7];

	/** @var array<int, list<array{path:string, visible:bool, readable:bool}>> file id => its aliases in alice's tree */
	public array $files = [];

	/** @var array<string, object> "objectType:objectId" => room getRoomByObject() answers */
	public array $rooms = [];

	/** Whether alice takes part in the room and the lobby lets her read. */
	public bool $participant = true;

	/** Whether talk_reply's native write checks accept the room. */
	public bool $writable = true;

	/** alice's talk.reply grant: allowed, denied, or null when the policy cannot be read. */
	public ?bool $replyGranted = true;

	/** @var array<string, object> token => room the token resolves to when read again, when it differs from the lookup */
	public array $reread = [];

	/** Failure the Files scope raises when it is read, if any. */
	public ?Throwable $scopeFailure = null;

	/** @var list<string> native and guarded calls, in order */
	public array $calls = [];

	/**
	 * @param TestCase $test test creating the doubles
	 */
	public function __construct(private TestCase $test) {
	}

	/**
	 * A room double, as Manager::getRoomByObject() returns it.
	 *
	 * @param string $token room token
	 * @param string $objectType object type the room is bound to
	 * @param string $objectId object id the room is bound to
	 * @return object the room
	 */
	public static function room(string $token, string $objectType = 'file', string $objectId = '42'): object {
		return new class ($token, $objectType, $objectId) {
			public function __construct(private string $token, private string $objectType, private string $objectId) {
			}

			public function getToken(): string {
				return $this->token;
			}

			public function getObjectType(): string {
				return $this->objectType;
			}

			public function getObjectId(): string {
				return $this->objectId;
			}
		};
	}

	/** @return ResolveFileConversationHandler the handler over this world */
	public function handler(): ResolveFileConversationHandler {
		$talk = $this->talk();
		return new ResolveFileConversationHandler(new TalkArguments(), $this->admission(), $this->aliases(),
			new FileConversationFinder($talk, $this->resolver(), $this->toolAccess()), new FileConversationView($this->urls()),
			new TalkErrors($this->mock(LoggerInterface::class)));
	}

	/** @return FileRoomReference the room projection reference over this world */
	public function reference(): FileRoomReference {
		return new FileRoomReference($this->talk(), $this->admission(), $this->aliases(), $this->urls());
	}

	/** @return FileAdmission files.read, Guests and the scope of this world */
	public function admission(): FileAdmission {
		$policy = $this->mock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(function (string $uid, string $module, string $operation): bool {
			$this->calls[] = "granted:$module.$operation";
			return $this->filesGranted;
		});
		$guests = $this->mock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturnCallback(fn (): bool => $this->guestsAllow);
		return new FileAdmission($policy, $guests, $this->guard());
	}

	/** @return FileRoomGate the Files gate of rooms bound to a file, over this world */
	public function gate(): FileRoomGate {
		return new FileRoomGate($this->talk(), $this->admission(), $this->aliases());
	}

	/** @return FileAliases alice's tree */
	public function aliases(): FileAliases {
		$user = $this->mock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->mock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$roots = $this->mock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturnCallback(fn (): Folder => $this->root());
		return new FileAliases(new ActorRoot($roots, $session), $this->guard());
	}

	/** @return Folder alice's root, answering paths and ids from $folders and $files */
	private function root(): Folder {
		$root = $this->mock(Folder::class);
		$root->method('getPath')->willReturn(self::ROOT);
		$root->method('getId')->willReturn(1);
		$root->method('get')->willReturnCallback(function (string $path): Node {
			$path = '/' . $path;
			if (isset($this->folders[$path])) {
				$folder = $this->mock(Folder::class);
				$folder->method('getId')->willReturn($this->folders[$path]);
				return $folder;
			}
			foreach ($this->files as $id => $aliases) {
				foreach ($aliases as $alias) {
					if ($alias['path'] === $path) {
						return $this->file($id, $alias);
					}
				}
			}
			throw new NotFoundException($path);
		});
		$root->method('getById')->willReturnCallback(fn (int $id): array => array_map(fn (array $alias): File => $this->file($id, $alias), $this->files[$id] ?? []));
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): ?string => str_starts_with($path, self::ROOT . '/') ? substr($path, strlen(self::ROOT)) : null);
		return $root;
	}

	/**
	 * @param int $id file id
	 * @param array{path:string, visible:bool, readable:bool} $alias one alias
	 * @return File the file double at that alias
	 */
	private function file(int $id, array $alias): File {
		$file = $this->mock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn(basename($alias['path']));
		$file->method('getPath')->willReturn(self::ROOT . $alias['path']);
		$file->method('isReadable')->willReturn($alias['readable']);
		return $file;
	}

	/** @return FilesAccessGuard the Files gate, answering visibility from the aliases */
	private function guard(): FilesAccessGuard {
		$guard = $this->mock(FilesAccessGuard::class);
		$guard->method('assertScopeReadable')->willReturnCallback(function (): void {
			$this->calls[] = 'scope';
			if ($this->scopeFailure !== null) {
				throw $this->scopeFailure;
			}
		});
		$guard->method('isVisible')->willReturnCallback(function (Node $node): bool {
			foreach ($this->files[(int)$node->getId()] ?? [] as $alias) {
				if (self::ROOT . $alias['path'] === $node->getPath()) {
					return $alias['visible'];
				}
			}
			return false;
		});
		return $guard;
	}

	/** @return TalkServices Talk with getRoomByObject() only; any other native service is recorded */
	private function talk(): TalkServices {
		$talk = $this->mock(TalkServices::class);
		$talk->method('fileObjectType')->willReturn('file');
		$talk->method('manager')->willReturn(new class ($this) {
			public function __construct(private FileConversationWorld $world) {
			}

			public function getRoomByObject(string $objectType, string $objectId): object {
				$this->world->calls[] = "getRoomByObject:$objectType:$objectId";
				return $this->world->rooms["$objectType:$objectId"] ?? throw new RuntimeException('RoomNotFoundException');
			}
		});
		foreach (['roomService', 'chatManager', 'participantService'] as $service) {
			$talk->method($service)->willReturnCallback(function () use ($service): object {
				$this->calls[] = $service;
				return new \stdClass();
			});
		}
		return $talk;
	}

	/** @return ConversationResolver the read and write checks of the existing tools, over this world */
	private function resolver(): ConversationResolver {
		$resolver = $this->mock(ConversationResolver::class);
		$room = fn (string $token): object => $this->reread[$token]
			?? array_values(array_filter($this->rooms, static fn (object $room): bool => $room->getToken() === $token))[0]
			?? throw new ConversationAccessException('conversation not found or not accessible');
		$resolver->method('resolveForReading')->willReturnCallback(function (string $uid, string $token) use ($room): Conversation {
			$this->calls[] = "read:$token";
			return $this->participant ? new Conversation($room($token), new \stdClass(), 'Proposal.docx')
				: throw new ConversationAccessException('conversation not found or not accessible');
		});
		$resolver->method('resolveForWriting')->willReturnCallback(function (string $uid, string $token) use ($room): Conversation {
			$this->calls[] = "write-check:$token";
			return $this->writable ? new Conversation($room($token), new \stdClass(), 'Proposal.docx')
				: throw new ConversationAccessException('no permission to write in this conversation');
		});
		$resolver->method('openElapsedLobby')->willReturnCallback(function (): void {
			$this->calls[] = 'openElapsedLobby';
		});
		return $resolver;
	}

	/** @return ToolAccess the registry's decision for talk_reply, over alice's talk.reply grant */
	private function toolAccess(): ToolAccess {
		$policy = $this->mock(GrantPolicy::class);
		$policy->method('grantedAny')->willReturnCallback(function (string $uid, string $module, array $operations): bool {
			$this->calls[] = "granted:$module." . implode('|', $operations);
			return $this->replyGranted ?? throw new PolicyUnavailable('grant');
		});
		$user = $this->mock(IUser::class);
		$users = $this->mock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$apps = $this->mock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturn('25.0.6');
		$guests = $this->mock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturn(true);
		return new ToolAccess($policy, $apps, $users, $guests, new CapabilityRegistry([], $this->mock(LoggerInterface::class)));
	}

	/** @return IURLGenerator absolute links naming the route and its parameters */
	private function urls(): IURLGenerator {
		$urls = $this->mock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud.example/' . $route . '/' . implode('/', $parameters));
		return $urls;
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class class or interface to double
	 * @return T&\PHPUnit\Framework\MockObject\MockObject the double
	 */
	private function mock(string $class): object {
		return (new \ReflectionMethod($this->test, 'createMock'))->invoke($this->test, $class);
	}
}
