<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Locating\FileBinding;
use OCA\Mcp\Modules\Talk\Locating\FileRoomGate;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\Files\IRootFolder;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/** Builds the Files gate of Talk conversations for tests whose rooms are bound to no file. */
final class FileRoomGates {
	/** Static builders only. */
	private function __construct() {
	}

	/**
	 * The gate of an instance where no resolved room is a file room: every conversation resolves as before.
	 *
	 * @param TestCase $test test creating the doubles
	 * @param \Closure(): ?\Throwable|null $scopeFailure asked on every scope read: the failure to raise, or null
	 * @return FileRoomGate a gate that lets rooms of other object types through and refuses file rooms
	 */
	public static function inactive(TestCase $test, ?\Closure $scopeFailure = null): FileRoomGate {
		$talk = self::mock($test, TalkServices::class);
		$talk->method('fileObjectType')->willReturn('file');
		$guard = self::mock($test, FilesAccessGuard::class);
		if ($scopeFailure !== null) {
			$guard->method('assertScopeReadable')->willReturnCallback(static function () use ($scopeFailure): void {
				$failure = $scopeFailure();
				if ($failure !== null) {
					throw $failure;
				}
			});
		}
		return new FileRoomGate(
			$talk,
			new FileAdmission(self::mock($test, GrantPolicy::class), self::mock($test, GuestRestrictions::class), $guard),
			new FileAliases(new ActorRoot(self::mock($test, IRootFolder::class), self::mock($test, IUserSession::class)), $guard),
		);
	}

	/**
	 * The path binding of an instance where no call names a file: reads and replies without path pass untouched.
	 *
	 * @param TestCase $test test creating the doubles
	 * @param ConversationResolver $resolver the resolver of the test
	 * @return FileBinding a binding that refuses any path, since nothing is admitted through Files
	 */
	public static function binding(TestCase $test, ConversationResolver $resolver): FileBinding {
		$guard = self::mock($test, FilesAccessGuard::class);
		return new FileBinding(
			new FileAdmission(self::mock($test, GrantPolicy::class), self::mock($test, GuestRestrictions::class), $guard),
			new FileAliases(new ActorRoot(self::mock($test, IRootFolder::class), self::mock($test, IUserSession::class)), $guard),
			$resolver,
		);
	}

	/**
	 * @template T of object
	 * @param TestCase $test test creating the double
	 * @param class-string<T> $class class or interface to double
	 * @return T&\PHPUnit\Framework\MockObject\MockObject the double
	 */
	private static function mock(TestCase $test, string $class): object {
		return (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
	}
}
