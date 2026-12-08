<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRoomSessions;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Joining\FileRoomJoiner;
use OCA\Mcp\Modules\Talk\Joining\FileRoomJoinPrecondition;
use OCA\Mcp\Modules\Talk\Joining\FileRoomJoinScope;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationHandler;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationPreview;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

require_once __DIR__ . '/../../../stubs/OCA/Talk/Exceptions/RoomNotFoundException.php';
require_once __DIR__ . '/../../../stubs/OCA/Talk/Exceptions/ParticipantNotFoundException.php';
require_once __DIR__ . '/../../../stubs/OCA/Talk/Exceptions/UnauthorizedException.php';

/**
 * Talk's side of joining the conversation of a file, over alice's tree of FileConversationWorld: Talk's own check of
 * direct access (Files\Util), the room lookup, alice's participation, joinRoom() and leaveRoomAsSession(). Every Talk
 * call joins the world's ordered $calls, after the Files gate calls.
 */
final class FileRoomJoinWorld {
	/** @var list<string>|null|Throwable Current Talk selection; null preserves the unrestricted native flow. */
	public array|null|Throwable $talkScope = null;

	/** Whether Talk's Util finds a regular file of alice's own tree for the id. */
	public bool $direct = true;

	/** Token of the room of file 42, or null when it has none. */
	public ?string $room = 'abcd1234';

	/** Whether alice already takes part in the room. */
	public bool $participant = false;

	/** Failure joinRoom() raises, if any. */
	public ?Throwable $joinFailure = null;

	/** Whether that failure comes after alice was added, as a failing UserJoinedRoomEvent listener does. */
	public bool $failAfterAdd = false;

	/** Failure leaveRoomAsSession() raises, if any. */
	public ?Throwable $leaveFailure = null;

	/** Whether the read back of alice's current participation fails. */
	public bool $readbackFails = false;

	/**
	 * Whether alice was removed from the room after the join, while getParticipant() still answers the participant its
	 * actor cache kept (Talk 24.0.6/25.0.6 ParticipantService::getParticipant() with a false session id).
	 */
	public bool $removedAfterJoin = false;

	/** @var list<string> warnings the module logged */
	public array $warnings = [];

	/** alice's tree, Files gate and ordered calls. */
	public FileConversationWorld $files;

	/**
	 * @param TestCase $test test creating the doubles
	 */
	public function __construct(private TestCase $test) {
		$this->files = new FileConversationWorld($test);
	}

	/** @return JoinFileConversationPreview the plan over this world */
	public function preview(): JoinFileConversationPreview {
		return new JoinFileConversationPreview(new TalkArguments(), $this->precondition(), $this->errors());
	}

	/** @return JoinFileConversationHandler the effect over this world */
	public function handler(): JoinFileConversationHandler {
		$logger = $this->mock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$this->warnings[] = (string)$message . ' ' . json_encode($context);
		});
		return new JoinFileConversationHandler(new TalkArguments(), new FileRoomJoiner($this->precondition(), $this->sessions(), $logger), $this->errors());
	}

	/** @return list<string> the Talk calls made, in order, without the Files gate calls */
	public function talkCalls(): array {
		return array_values(array_filter($this->files->calls, static fn (string $call): bool => !str_starts_with($call, 'granted:') && $call !== 'scope'));
	}

	/** @return FileRoomJoinPrecondition the checks shared by the plan and the effect */
	private function precondition(): FileRoomJoinPrecondition {
		$config = $this->mock(IAppConfig::class);
		return new FileRoomJoinPrecondition($this->files->admission(), $this->files->aliases(), new TalkFileRooms($this->talk(), $config), $this->sessions(),
			new FileRoomJoinScope(ConversationScopeScene::scope($this->test, $this->talkScope)));
	}

	/** @return TalkFileRoomSessions the native join boundary over the Talk double */
	private function sessions(): TalkFileRoomSessions {
		$alice = $this->mock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$users = $this->mock(IUserManager::class);
		$users->method('get')->willReturnCallback(static fn (string $uid): ?IUser => $uid === 'alice' ? $alice : null);
		return new TalkFileRoomSessions($this->talk(), $users);
	}

	/** @return TalkServices Talk's manager, participant service, room service and Files util, each call recorded */
	private function talk(): TalkServices {
		$talk = $this->mock(TalkServices::class);
		$talk->method('fileObjectType')->willReturn('file');
		$talk->method('manager')->willReturn(new class ($this) {
			public function __construct(private FileRoomJoinWorld $world) {
			}

			public function getRoomByObject(string $objectType, string $objectId): object {
				$this->world->files->calls[] = "getRoomByObject:$objectType:$objectId";
				return $this->world->room === null ? throw new \OCA\Talk\Exceptions\RoomNotFoundException()
					: FileConversationWorld::room($this->world->room, $objectType, $objectId);
			}
		});
		$talk->method('participantService')->willReturn(new class ($this) {
			public function __construct(private FileRoomJoinWorld $world) {
			}

			public function getParticipant(object $room, string $userId, bool $sessionId): object {
				return $this->world->participation($room->getToken(), $userId);
			}

			public function getParticipantWithActiveSession(object $room, string $userId): object {
				return $this->world->current($room->getToken(), $userId);
			}

			public function joinRoom(object $roomService, object $room, IUser $user, string $password, bool $passedPasswordProtection = false): object {
				return $this->world->join($room->getToken(), $user->getUID(), $password, $passedPasswordProtection);
			}

			public function leaveRoomAsSession(object $room, object $participant, bool $duplicatedParticipant = false): void {
				$this->world->leave($room->getToken(), $participant);
			}
		});
		$talk->method('roomService')->willReturn(new class {
			public function prepareConversationName(string $name): string {
				return rtrim(mb_substr(ltrim($name), 0, 64));
			}
		});
		$talk->method('filesUtil')->willReturn(new class ($this) {
			public function __construct(private FileRoomJoinWorld $world) {
			}

			public function getAnyNodeOfFileAccessibleByUser(string $fileId, string $userId): ?object {
				$this->world->files->calls[] = "accessibleNode:$fileId:$userId";
				return $this->world->direct ? new class {
					public function getName(): string {
						return 'Proposal.docx';
					}
				} : null;
			}
		});
		return $talk;
	}

	/**
	 * @param string $token room
	 * @param string $userId account
	 * @return object alice's participant
	 * @throws Throwable ParticipantNotFoundException when she takes part in nothing, or a failing read back
	 */
	public function participation(string $token, string $userId): object {
		$this->files->calls[] = "getParticipant:$token:$userId";
		return $this->participant ? new \stdClass() : throw new \OCA\Talk\Exceptions\ParticipantNotFoundException();
	}

	/**
	 * @param string $token room
	 * @param string $userId account
	 * @return object alice's participant as the database holds it now, never from a cache
	 * @throws Throwable ParticipantNotFoundException when she is not in the room now, or a failing read
	 */
	public function current(string $token, string $userId): object {
		$this->files->calls[] = "currentParticipant:$token:$userId";
		if ($this->readbackFails) {
			throw new \RuntimeException('read back failed');
		}
		return $this->participant && !$this->removedAfterJoin ? new \stdClass() : throw new \OCA\Talk\Exceptions\ParticipantNotFoundException();
	}

	/**
	 * @param string $token room
	 * @param string $userId account
	 * @param string $password password sent
	 * @param bool $passed whether the password protection counts as passed
	 * @return object the participant of the session joinRoom() opens
	 * @throws Throwable the configured join failure
	 */
	public function join(string $token, string $userId, string $password, bool $passed): object {
		$this->files->calls[] = "joinRoom:$token:$userId:" . ($password === '' ? 'no-password' : 'password') . ':' . ($passed ? 'passed' : 'not-passed');
		if ($this->joinFailure !== null) {
			$this->participant = $this->failAfterAdd;
			throw $this->joinFailure;
		}
		$this->participant = true;
		return new \stdClass();
	}

	/**
	 * @param string $token room
	 * @param object $participant the participant joinRoom() returned
	 * @return void
	 * @throws Throwable the configured leave failure
	 */
	public function leave(string $token, object $participant): void {
		$this->files->calls[] = "leaveRoomAsSession:$token";
		if ($this->leaveFailure !== null) {
			throw $this->leaveFailure;
		}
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
