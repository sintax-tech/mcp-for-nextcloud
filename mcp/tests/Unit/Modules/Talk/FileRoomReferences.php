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
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Locating\FileRoomReference;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/** Builds the file reference of Talk room projections for tests of the listings. */
final class FileRoomReferences {
	/** Static builders only. */
	private function __construct() {
	}

	/**
	 * The reference of an instance where no listed room is a file room: projections carry no file, as before.
	 *
	 * @param TestCase $test test creating the doubles
	 * @return FileRoomReference a reference that adds nothing to rooms of other object types
	 */
	public static function inactive(TestCase $test): FileRoomReference {
		$talk = self::mock($test, TalkServices::class);
		$talk->method('fileObjectType')->willReturn('file');
		$guard = self::mock($test, FilesAccessGuard::class);
		return new FileRoomReference(
			$talk,
			new FileAdmission(self::mock($test, GrantPolicy::class), self::mock($test, GuestRestrictions::class), $guard),
			new FileAliases(new ActorRoot(self::mock($test, IRootFolder::class), self::mock($test, IUserSession::class)), $guard),
			self::mock($test, IURLGenerator::class),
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
