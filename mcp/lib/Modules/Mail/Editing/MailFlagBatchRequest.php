<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailSchema};

/** The arguments of mail_set_flags_batch: an ordered list of message ids and one state for all of them. */
final class MailFlagBatchRequest {
	/** MCP tool name. */
	public const TOOL = 'mail_set_flags_batch';
	/** Argument with the ordered list. */
	public const IDS = 'message_ids';

	/** @param non-empty-list<int> $ids message ids, in request order @param MailFlagRequest $flags the state asked for every one */
	private function __construct(public readonly array $ids, public readonly MailFlagRequest $flags) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @return self the request
	 * @throws ArgumentValidationException for a list of the wrong length, a malformed id or a call that asks for no flag
	 * @throws ToolFailure when an id repeats an earlier one
	 */
	public static function of(array $arguments): self {
		$ids = $arguments[self::IDS] ?? null;
		if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > BatchPlan::MAX_ITEMS) {
			throw new ArgumentValidationException('Invalid argument: ' . self::IDS, self::IDS, MailFlagBatchMessages::idsRule());
		}
		$seen = [];
		foreach ($ids as $index => $id) {
			if (!is_int($id) || $id < 1) {
				$path = BatchMessages::path(self::IDS, $index);
				throw new ArgumentValidationException('Invalid argument: ' . $path, $path, MailFlagBatchMessages::idsRule());
			}
			if (isset($seen[$id])) {
				throw self::refused($index, BatchMessages::repeated($seen[$id]));
			}
			$seen[$id] = $index;
		}
		return new self($ids, MailFlagRequest::from($arguments));
	}

	/** @return array<string, mixed> the argument properties; {@see self::of()} checks the length, so its refusal can say how to go on */
	public static function properties(): array {
		return [
			self::IDS => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => MailFlagBatchMessages::IDS],
			'seen' => MailSchema::boolean('true to mark every message read, false to mark them unread; omit to leave it.'),
			'flagged' => MailSchema::boolean('true to flag every message, false to remove the flag; omit to leave it.'),
			PlanState::ARGUMENT => MailSchema::planState(),
		];
	}

	/** @param int $index zero-based item @param string $reason client-safe reason @return ToolFailure refusal of the whole list */
	public static function refused(int $index, string $reason): ToolFailure {
		return new ToolFailure(BatchMessages::refused(self::IDS, $index, $reason));
	}
}
