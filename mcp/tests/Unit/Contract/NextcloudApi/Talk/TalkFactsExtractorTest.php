<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The readers behind generate-talk-file-rooms.php stop on a missing part instead of recording a partial contract:
 * minimal sources written in the shape of the pinned Talk files pass, and each mutant (a renamed Util method, a
 * changed Files listener key, a reordered or missing step, a missing listener registration) throws.
 */
final class TalkFactsExtractorTest extends TestCase {
	/** Files\Util with the three methods the chain consumes. */
	private const UTIL = <<<'PHP'
		class Util {
			public function getUsersWithAccessFile(string $fileId, string $userId): array {
				return [];
			}

			public function canGuestsAccessFile(string $fileId): bool {
				return false;
			}

			public function getAnyNodeOfFileAccessibleByUser(string $fileId, string $userId): ?Node {
				$userFolder = $this->rootFolder->getUserFolder($userId);
				$nodes = $userFolder->getById((int)$fileId);
				$nodes = array_filter($nodes, static fn (Node $node) => $node->getType() === FileInfo::TYPE_FILE);
				return array_shift($nodes);
			}
		}

		PHP;

	/** Files\Listener with the join handler, the access check and the persistent participant. */
	private const LISTENER = <<<'PHP'
		class Listener {
			public function handle(Event $event): void {
				match ($event::class) {
					BeforeUserJoinedRoomEvent::class => $this->beforeUserJoinedRoomEvent($event),
					BeforeGuestJoinedRoomEvent::class => $this->beforeGuestJoinedRoomEvent($event),
				};
			}

			protected function beforeUserJoinedRoomEvent(BeforeUserJoinedRoomEvent $event): void {
				try {
					$this->preventUsersWithoutAccessToTheFileFromJoining($event->getRoom(), $event->getUser()->getUID());
					$this->addUserAsPersistentParticipant($event->getRoom(), $event->getUser()->getUID());
				} catch (UnauthorizedException) {
					$event->setCancelJoin(true);
				}
			}

			protected function preventUsersWithoutAccessToTheFileFromJoining(Room $room, string $userId): void {
				if ($room->getObjectType() !== 'file') {
					return;
				}
				$node = $this->util->getAnyNodeOfFileAccessibleByUser($room->getObjectId(), $userId);
				if ($node === null) {
					throw new UnauthorizedException('User does not have access to the file');
				}
			}

			protected function addUserAsPersistentParticipant(Room $room, string $userId): void {
				if ($room->getObjectType() !== 'file') {
					return;
				}
				if ($this->util->getAnyNodeOfFileAccessibleByUser($room->getObjectId(), $userId) === null) {
					return;
				}
				try {
					$this->participantService->getParticipant($room, $userId, false);
				} catch (ParticipantNotFoundException) {
					$this->participantService->addUsers($room, [[
						'actorType' => Attendee::ACTOR_USERS,
						'actorId' => $userId,
						'displayName' => $userId,
					]]);
				}
			}
		}

		PHP;

	/**
	 * Application registrations of every required listener.
	 *
	 * @return string source with one registerEventListener() line per required registration
	 */
	private static function application(): string {
		$lines = [];
		foreach (TalkJoinFacts::REQUIRED_LISTENERS as $event => $listeners) {
			foreach ($listeners as $listener) {
				$lines[] = "\t\t\$context->registerEventListener($event::class, $listener::class);";
			}
		}
		return implode("\n", $lines) . "\n";
	}

	/**
	 * Asserts that a reader throws on a mutated source.
	 *
	 * @param callable(): mixed $read the reader call
	 * @param string $shape the part the message must name
	 * @return void
	 */
	private function assertStops(callable $read, string $shape): void {
		try {
			$read();
		} catch (RuntimeException $stopped) {
			$this->assertStringContainsString($shape, $stopped->getMessage());
			return;
		}
		$this->fail("The reader accepted a source without $shape");
	}

	/**
	 * The Util methods are read with their parameters; a renamed one stops the reader.
	 *
	 * @return void
	 */
	public function testUtilMethodsAreRequired(): void {
		$this->assertSame(['getUsersWithAccessFile' => 'string $fileId, string $userId', 'canGuestsAccessFile' => 'string $fileId',
			'getAnyNodeOfFileAccessibleByUser' => 'string $fileId, string $userId'], TalkRoomFacts::util(self::UTIL)['methods']);
		$this->assertStops(static fn () => TalkRoomFacts::util(str_replace('function getUsersWithAccessFile(', 'function getUsersWithFileAccess(', self::UTIL)),
			'getUsersWithAccessFile');
		$this->assertStops(static fn () => TalkRoomFacts::util(str_replace('function canGuestsAccessFile(', 'function canGuestAccessFiles(', self::UTIL)),
			'canGuestsAccessFile');
		$this->assertStops(static fn () => TalkRoomFacts::util(str_replace('$nodes = array_filter(', '$nodes = array_values(', self::UTIL)), 'file filter');
	}

	/**
	 * BeforeUserJoinedRoomEvent must reach the access check, then the persistent participant, cancelling on refusal; a
	 * changed key, a swapped or missing step and a missing refusal stop the reader.
	 *
	 * @return void
	 */
	public function testTheFilesListenerLinkIsRequired(): void {
		$this->assertSame(['handler' => 'beforeUserJoinedRoomEvent',
			'steps' => ['preventUsersWithoutAccessToTheFileFromJoining', 'addUserAsPersistentParticipant', 'setCancelJoin']], TalkJoinFacts::filesListener(self::LISTENER));
		$this->assertStops(static fn () => TalkJoinFacts::filesListener(str_replace('BeforeUserJoinedRoomEvent::class =>', 'UserJoinedRoomEvent::class =>', self::LISTENER)),
			'BeforeUserJoinedRoomEvent handler');
		$swapped = str_replace(['$this->preventUsersWithoutAccessToTheFileFromJoining($event', '$this->addUserAsPersistentParticipant($event'],
			['$this->SWAP($event', '$this->preventUsersWithoutAccessToTheFileFromJoining($event'], self::LISTENER);
		$swapped = str_replace('$this->SWAP($event', '$this->addUserAsPersistentParticipant($event', $swapped);
		$this->assertStops(static fn () => TalkJoinFacts::filesListener($swapped), 'step addUserAsPersistentParticipant');
		$this->assertStops(static fn () => TalkJoinFacts::filesListener(str_replace('$event->setCancelJoin(true);', '', self::LISTENER)), 'step setCancelJoin');
		$this->assertStops(static fn () => TalkJoinFacts::filesListener(str_replace("throw new UnauthorizedException('User does not have access to the file');", 'return;', self::LISTENER)),
			'refusal without node');
		$this->assertStops(static fn () => TalkJoinFacts::filesListener(str_replace('$this->participantService->getParticipant($room, $userId, false);', '', self::LISTENER)),
			'existing attendee skipped');
	}

	/**
	 * Every required registration is read in order; removing any one, such as AttendeesAddedEvent => ResourceListener
	 * or BeforeUserJoinedRoomEvent => FilesListener, stops the reader.
	 *
	 * @return void
	 */
	public function testEveryRequiredRegistrationIsRequired(): void {
		$application = self::application();
		$this->assertSame(TalkJoinFacts::REQUIRED_LISTENERS, TalkJoinFacts::listeners($application));
		foreach (TalkJoinFacts::REQUIRED_LISTENERS as $event => $listeners) {
			foreach ($listeners as $listener) {
				$line = "\t\t\$context->registerEventListener($event::class, $listener::class);\n";
				$this->assertStops(static fn () => TalkJoinFacts::listeners(str_replace($line, '', $application)), "$event => $listener");
			}
		}
	}

	/**
	 * Grouped match arms map every event to its handler, and a missing method or constant stops the readers.
	 *
	 * @return void
	 */
	public function testTheSharedReaders(): void {
		$this->assertSame(['A' => 'one', 'B' => 'one', 'C' => 'two'],
			TalkSourceShapes::matchArms("match (\$event::class) {\n\tA::class,\n\tB::class => \$this->one(\$event),\n\tC::class => \$this->two(\$event),\n};"));
		$this->assertStops(static fn () => TalkSourceShapes::method(self::UTIL, 'getRoomByObject'), 'getRoomByObject()');
		$this->assertStops(static fn () => TalkSourceShapes::constant('public const USER = 3;', 'USER_SELF_JOINED'), 'USER_SELF_JOINED');
		$this->assertSame(['a', 'b'], TalkSourceShapes::order('first then second', ['a' => 'first', 'b' => 'second']));
		$this->assertStops(static fn () => TalkSourceShapes::order('second then first', ['a' => 'first', 'b' => 'second']), 'step b');
	}
}
