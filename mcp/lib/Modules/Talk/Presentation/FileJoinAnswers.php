<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Modules\Talk\Locating\FileTarget;

/**
 * The plan and the outcome of talk_join_file_conversation. The token is answered only once the actor is read back as
 * a participant: the plan, an uncertain join and an unverified one carry none.
 */
final class FileJoinAnswers {
	/** Name of the tool the plan belongs to. */
	public const TOOL = 'talk_join_file_conversation';

	/** The read back found the actor in the room. */
	public const JOINED = 'joined';

	/** The read back failed, so the join is not confirmed. */
	public const UNVERIFIED = 'unverified';

	/** Talk failed once the join had started, so the actor may take part already. */
	public const UNCERTAIN = 'uncertain';

	/** Static presentation only. */
	private function __construct() {
	}

	/**
	 * @param FileTarget $file the file whose conversation the actor joins
	 * @return array{requiresConfirmation:bool, action:string, draft:array{file:array{fileId:int, name:string, path:string}}, message:string} the plan
	 */
	public static function plan(FileTarget $file): array {
		return [
			'requiresConfirmation' => true,
			'action' => self::TOOL,
			'draft' => ['file' => $file->toArray()],
			'message' => FileJoinMessages::confirmationInstruction($file->path),
		];
	}

	/**
	 * @param FileTarget $file the file
	 * @param string $token the room, read back with the actor in it
	 * @param bool $closed whether the session the join opened was closed
	 * @return array<string, mixed> the joined outcome, with the token; partial while the session stays open
	 */
	public static function joined(FileTarget $file, string $token, bool $closed): array {
		$result = [
			'status' => self::JOINED,
			'file' => $file->toArray(),
			'conversation' => ['token' => $token, 'participant' => true],
			'session' => $closed ? 'closed' : 'open',
		];
		return $closed ? $result : $result + ['partial' => true, 'message' => FileJoinMessages::sessionOpen()];
	}

	/**
	 * @param string $status self::UNVERIFIED or self::UNCERTAIN
	 * @param FileTarget $file the file
	 * @return array<string, mixed> the outcome without a token, participation unknown
	 */
	public static function unconfirmed(string $status, FileTarget $file): array {
		return [
			'status' => $status,
			'file' => $file->toArray(),
			'conversation' => ['participant' => null],
			'message' => $status === self::UNCERTAIN ? FileJoinMessages::uncertain() : FileJoinMessages::unverified(),
		];
	}

	/**
	 * @param array<string, mixed> $plan the plan of self::plan()
	 * @return string|null the plan as Markdown, or null when it lacks the file
	 */
	public static function render(array $plan): ?string {
		$path = TalkPlanValues::stringAt($plan, 'draft', 'file', 'path');
		if ($path === null) {
			return null;
		}
		return implode("\n", [
			FileJoinMessages::planJoining($path),
			'',
			'- ' . FileJoinMessages::planHistoryRead(),
			'- ' . FileJoinMessages::planSystemMessage(),
			'- ' . FileJoinMessages::planCall(),
		]);
	}
}
