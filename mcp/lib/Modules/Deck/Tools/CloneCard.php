<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Deck\Cloning\CloneCardHandler;
use OCA\Mcp\Modules\Deck\Cloning\CloneCardPreview;
use OCA\Mcp\Modules\Deck\DeckExecutionContext;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;

/** Publishes deck_clone_card (#64): Deck's own clone of a card, then the color of the original, after a confirmed plan. */
final class CloneCard implements WriteTool {
	/**
	 * @param DeckExecutionContext $execution per-user effect composition
	 * @param CloneCardPreview $plans separate read-only plan
	 */
	public function __construct(private DeckExecutionContext $execution, private CloneCardPreview $plans) {
	}

	/** @return ToolDefinition cardId and the optional destination list, under the existing deck.create grant */
	public static function definition(): ToolDefinition {
		return new ToolDefinition(CloneCardHandler::TOOL, 'deck', 'create', DeckCloneMessages::TOOL . DeckRefusalMessages::CONFIRM_SHARED_DESCRIPTION,
			DeckSchema::schema([
				'cardId' => DeckSchema::integer(DeckRefusalMessages::PARAM_CARD_ID),
				'stackId' => DeckSchema::integer(DeckCloneMessages::PARAM_TARGET_STACK),
				'confirm_shared' => DeckSchema::confirmShared(),
			], ['cardId']), 'deck');
	}

	/**
	 * @param array<string,mixed> $arguments validated arguments
	 * @param ToolContext $context caller of this invocation
	 * @return array<string,mixed> receipt read back from Deck
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->execution->execute(CloneCardHandler::TOOL, $arguments, $context->userId);
	}

	/**
	 * @param array<string,mixed> $arguments validated arguments
	 * @param ToolContext $context caller of this invocation
	 * @return array<string,mixed> read-only plan
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
