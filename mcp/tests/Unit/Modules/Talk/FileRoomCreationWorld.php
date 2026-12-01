<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomInitializer;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomPrecondition;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationHandler;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationPreview;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

require_once __DIR__ . '/../../../stubs/OCA/Talk/Exceptions/RoomNotFoundException.php';

/**
 * Talk's side of starting the conversation of a file, over alice's tree of FileConversationWorld: the switch of file
 * conversations, Talk's own sharing precondition (Files\Util), the password rule and the room lookup and creation of
 * the native route. Every Talk call joins the world's ordered $calls, after the Files gate calls.
 */
final class FileRoomCreationWorld {
	/** Whether conversations on files are on (spreed conversations_files). */
	public bool $enabled = true;

	/** Whether Talk's Util finds a regular file of alice's own tree for the id. */
	public bool $direct = true;

	/** Accounts Talk's Util lists with access to the file, alice included. */
	public int $usersWithAccess = 2;

	/** Whether a public link reaches the file. */
	public bool $guests = false;

	/** Whether Talk forces a password on public rooms. */
	public bool $passwordsEnforced = false;

	/** Token of the room Talk already has for the file, or null when the lookup misses. */
	public ?string $existing = null;

	/** @var list<string|null> answers of the lookups before the creation, taken in turn before $existing */
	public array $lookups = [];

	/** Token the lookup reads back after the creation; null reads the created room back. */
	public ?string $readback = null;

	/** Failure createConversation() raises, if any. */
	public ?Throwable $createFailure = null;

	/** Whether that failure comes after the room is stored, as a failing RoomCreatedEvent listener does in Talk. */
	public bool $failAfterInsert = false;

	/** @var list<string> warnings the module logged */
	public array $warnings = [];

	/** Token of the room createConversation() creates. */
	public string $created = 'newroom1';

	/** Whether createConversation() ran. */
	private bool $done = false;

	/** alice's tree, Files gate and ordered calls. */
	public FileConversationWorld $files;

	/**
	 * @param TestCase $test test creating the doubles
	 */
	public function __construct(private TestCase $test) {
		$this->files = new FileConversationWorld($test);
	}

	/** @return InitializeFileConversationPreview the plan over this world */
	public function preview(): InitializeFileConversationPreview {
		return new InitializeFileConversationPreview(new TalkArguments(), $this->precondition(), $this->errors());
	}

	/** @return InitializeFileConversationHandler the effect over this world */
	public function handler(): InitializeFileConversationHandler {
		$logger = $this->mock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$this->warnings[] = (string)$message . ' ' . json_encode($context);
		});
		return new InitializeFileConversationHandler(new TalkArguments(), new FileRoomInitializer($this->precondition(), $this->rooms(), $logger), $this->errors());
	}

	/** @return list<string> the Talk calls made, in order, without the Files gate calls */
	public function talkCalls(): array {
		return array_values(array_filter($this->files->calls, static fn (string $call): bool => !str_starts_with($call, 'granted:') && $call !== 'scope'));
	}

	/** @return FileRoomPrecondition the checks shared by the plan and the effect */
	private function precondition(): FileRoomPrecondition {
		return new FileRoomPrecondition($this->files->admission(), $this->files->aliases(), $this->rooms());
	}

	/** @return TalkFileRooms the native file room boundary over the Talk double */
	private function rooms(): TalkFileRooms {
		$config = $this->mock(IAppConfig::class);
		$config->method('getValueBool')->willReturnCallback(function (string $app, string $key, bool $default): bool {
			$this->files->calls[] = "config:$app.$key";
			return $this->enabled;
		});
		return new TalkFileRooms($this->talk(), $config);
	}

	/** @return TalkServices Talk's manager, room service, Files util and config, each call recorded */
	private function talk(): TalkServices {
		$talk = $this->mock(TalkServices::class);
		$talk->method('fileObjectType')->willReturn('file');
		$talk->method('publicRoomType')->willReturn(3);
		$talk->method('manager')->willReturn(new class ($this) {
			public function __construct(private FileRoomCreationWorld $world) {
			}

			public function getRoomByObject(string $objectType, string $objectId): object {
				$token = $this->world->lookup("$objectType:$objectId");
				return $token === null ? throw new \OCA\Talk\Exceptions\RoomNotFoundException() : FileConversationWorld::room($token, $objectType, $objectId);
			}
		});
		$talk->method('roomService')->willReturn(new class ($this) {
			public function __construct(private FileRoomCreationWorld $world) {
			}

			public function prepareConversationName(string $name): string {
				return rtrim(mb_substr(ltrim($name), 0, 64));
			}

			public function createConversation(int $type, string $name, ?object $owner, string $objectType, string $objectId): object {
				return FileConversationWorld::room($this->world->create($type, $name, $owner, $objectType, $objectId), $objectType, $objectId);
			}
		});
		$talk->method('filesUtil')->willReturn(new class ($this) {
			public function __construct(private FileRoomCreationWorld $world) {
			}

			public function getAnyNodeOfFileAccessibleByUser(string $fileId, string $userId): ?object {
				return $this->world->direct("$fileId:$userId");
			}

			public function getUsersWithAccessFile(string $fileId, string $userId): array {
				return $this->world->usersOf("$fileId:$userId");
			}

			public function canGuestsAccessFile(string $fileId): bool {
				return $this->world->publicLink($fileId);
			}
		});
		$talk->method('talkConfig')->willReturn(new class ($this) {
			public function __construct(private FileRoomCreationWorld $world) {
			}

			public function isPasswordEnforced(): bool {
				return $this->world->passwords();
			}
		});
		return $talk;
	}

	/**
	 * @param string $object "objectType:objectId"
	 * @return string|null the token getRoomByObject() answers, or null for RoomNotFoundException
	 */
	public function lookup(string $object): ?string {
		$this->files->calls[] = "getRoomByObject:$object";
		if ($this->done) {
			return $this->readback ?? $this->created;
		}
		return $this->lookups !== [] ? array_shift($this->lookups) : $this->existing;
	}

	/**
	 * @param int $type room type
	 * @param string $name room name
	 * @param object|null $owner owner of the room
	 * @param string $objectType object type
	 * @param string $objectId object id
	 * @return string token of the new room
	 * @throws Throwable the configured creation failure
	 */
	public function create(int $type, string $name, ?object $owner, string $objectType, string $objectId): string {
		$this->files->calls[] = 'createConversation:' . $type . ':' . $name . ':' . ($owner === null ? 'no-owner' : 'owner') . ":$objectType:$objectId";
		if ($this->createFailure !== null) {
			$this->done = $this->failAfterInsert;
			throw $this->createFailure;
		}
		$this->done = true;
		return $this->created;
	}

	/**
	 * @param string $call "fileId:userId"
	 * @return object|null the file node Talk's Util finds, named as alice's file 42
	 */
	public function direct(string $call): ?object {
		$this->files->calls[] = "accessibleNode:$call";
		return $this->direct ? new class {
			public function getName(): string {
				return 'Proposal.docx';
			}
		} : null;
	}

	/**
	 * @param string $call "fileId:userId"
	 * @return list<string> the accounts with access
	 */
	public function usersOf(string $call): array {
		$this->files->calls[] = "usersWithAccess:$call";
		return array_map(static fn (int $n): string => $n === 0 ? 'alice' : "user$n", $this->usersWithAccess > 0 ? range(0, $this->usersWithAccess - 1) : []);
	}

	/**
	 * @param string $fileId file id
	 * @return bool whether a public link reaches it
	 */
	public function publicLink(string $fileId): bool {
		$this->files->calls[] = "guestsAccess:$fileId";
		return $this->guests;
	}

	/** @return bool whether Talk forces passwords on public rooms */
	public function passwords(): bool {
		$this->files->calls[] = 'passwordEnforced';
		return $this->passwordsEnforced;
	}

	/** @return TalkErrors the refusal and logging boundary of the Talk tools */
	private function errors(): TalkErrors {
		return new TalkErrors($this->mock(LoggerInterface::class));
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
