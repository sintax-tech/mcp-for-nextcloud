<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Modules\Talk\Initializing\FileRoomDraft;

/**
 * The plan and the outcome of talk_initialize_file_conversation. Neither carries the token of a room: the actor does
 * not take part in the new room until joining it, and a concurrent room may belong to someone else's start.
 */
final class FileRoomAnswers {
	/** Name of the tool the plan belongs to. */
	public const TOOL = 'talk_initialize_file_conversation';

	/** The read back found the room this call created. */
	public const CREATED = 'created';

	/** The read back found another, older room of the file, created at the same time. */
	public const CONCURRENT = 'concurrent';

	/** The read back failed, so the creation is not confirmed. */
	public const UNVERIFIED = 'unverified';

	/** Talk failed once the creation had started, so the room may exist without being handed back. */
	public const UNCERTAIN = 'uncertain';

	/** Static presentation only. */
	private function __construct() {
	}

	/**
	 * @param FileRoomDraft $draft the file and the name of its future room
	 * @return array{requiresConfirmation:bool, action:string, draft:array{file:array{fileId:int, name:string, path:string}, name:string}, message:string} the plan
	 */
	public static function plan(FileRoomDraft $draft): array {
		return [
			'requiresConfirmation' => true,
			'action' => self::TOOL,
			'draft' => ['file' => $draft->file->toArray(), 'name' => $draft->roomName],
			'message' => FileRoomMessages::confirmationInstruction($draft->file->path),
		];
	}

	/**
	 * @param string $status self::CREATED, self::CONCURRENT, self::UNVERIFIED or self::UNCERTAIN
	 * @param FileRoomDraft $draft the file and the name of the room
	 * @return array<string, mixed> the outcome as read back, with an explanation when it is not a plain creation
	 */
	public static function result(string $status, FileRoomDraft $draft): array {
		$result = [
			'status' => $status,
			'file' => $draft->file->toArray(),
			'conversation' => ['name' => $draft->roomName, 'participant' => false],
		];
		return match ($status) {
			self::CONCURRENT => $result + ['message' => FileRoomMessages::concurrent()],
			self::UNVERIFIED => $result + ['message' => FileRoomMessages::unverified()],
			self::UNCERTAIN => $result + ['message' => FileRoomMessages::uncertain()],
			default => $result,
		};
	}

	/**
	 * @param array<string, mixed> $plan the plan of self::plan()
	 * @return string|null the plan as Markdown, or null when it lacks the room or the file
	 */
	public static function render(array $plan): ?string {
		$room = TalkPlanValues::stringAt($plan, 'draft', 'name');
		$path = TalkPlanValues::stringAt($plan, 'draft', 'file', 'path');
		if ($room === null || $path === null) {
			return null;
		}
		return implode("\n", [
			FileRoomMessages::planCreating($room, $path),
			'',
			'- ' . FileRoomMessages::planAudience(),
			'- ' . FileRoomMessages::planSystemMessage(),
			'- ' . FileRoomMessages::planNotJoined(),
		]);
	}
}
