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
 * Backs `deck_read_card`.
 *
 * `CardService::find()` checks read access and refuses a deleted card. The gateway filters native
 * card references; the formatter exposes only its whitelist and omits native file counts.
 */
final class ReadCardHandler extends \OCA\Mcp\Modules\Deck\AbstractHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = 'deck_read_card';

	/**
	 * @param DeckGatewayInterface $gateway Deck access, the only door to the Deck app.
	 * @param LoggerInterface $logger Receives tool name and exception class on failure.
	 * @param CardFormatter $formatter Converts the Deck card into the tool payload.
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
	 * The payload is the card itself, with `description` in full.
	 *
	 * @param array<string, mixed> $arguments Requires `cardId`.
	 * @param string $userId UID of the authenticated caller.
	 * @return array{content: list<array{type: string, text: string}>, isError?: bool} MCP result.
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->run(function () use ($arguments, $userId): array {
			return $this->formatter->cardWithLabels($this->gateway->findCard($userId, (int)$arguments['cardId']));
		}, $this->view === null ? null : fn (array $result, array $card): array => $this->view->detail($result, $card, $userId));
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
