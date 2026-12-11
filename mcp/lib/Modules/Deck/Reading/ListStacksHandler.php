<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Reading;

use OCA\Mcp\Modules\Deck\Integration\CardFormatter;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckView;
use Psr\Log\LoggerInterface;

/**
 * Backs `deck_list_stacks`.
 *
 * `StackService::findAll()` checks read access on the board before listing, and returns each stack
 * with its cards embedded; the handler only counts those cards so the payload does not repeat what
 * `deck_list_cards` already returns.
 */
final class ListStacksHandler extends \OCA\Mcp\Modules\Deck\AbstractHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = 'deck_list_stacks';

	/** Hard ceiling on the answer size. */
	public const MAX_STACKS = 200;

	/**
	 * @param DeckGatewayInterface $gateway Deck access, the only door to the Deck app.
	 * @param LoggerInterface $logger Receives tool name and exception class on failure.
	 * @param CardFormatter $formatter Converts Deck stacks into the tool payload.
	 * @param DeckView|null $view Projection for a request with chat views.
	 */
	public function __construct(
		DeckGatewayInterface $gateway,
		LoggerInterface $logger,
		private CardFormatter $formatter,
		private ?DeckView $view = null,
	) {
		parent::__construct($gateway, $logger);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The payload is `{stacks: list<{id, boardId, title, order, cardsCount}>, truncated: bool}`,
	 * with at most {@see self::MAX_STACKS} stacks.
	 *
	 * @param array<string, mixed> $arguments Requires `boardId`.
	 * @param string $userId UID of the authenticated caller.
	 * @return array{content: list<array{type: string, text: string}>, isError?: bool} MCP result.
	 */
	public function handle(array $arguments, string $userId): array {
		$boardId = (int)$arguments['boardId'];
		return $this->run(function () use ($boardId, $userId): array {
			$stacks = $this->gateway->listStacks($userId, $boardId);
			$truncated = count($stacks) > self::MAX_STACKS;
			$stacks = array_slice($stacks, 0, self::MAX_STACKS);

			return [
				'stacks' => array_map(fn (object $stack) => $this->formatter->stack($stack), $stacks),
				'truncated' => $truncated,
			];
		}, $this->view === null ? null : fn (array $result, array $data): array => $this->view->stacks($result, $data, $boardId));
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string unchanged result of this operation
	 */
	protected function toolName(): string {
		return self::TOOL;
	}
}
