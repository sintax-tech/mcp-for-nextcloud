<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Deletion;

use OCA\Mcp\Modules\Deck\AbstractHandler;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Writing\CommentChange;
use Psr\Log\LoggerInterface;

/** Applies the approved delete operation to an owned comment. */
final class DeleteCommentHandler extends AbstractHandler {
	public const TOOL = 'deck_delete_comment';

	/** @param DeckGatewayInterface $gateway Scoped Deck gateway.
	 * @param LoggerInterface $logger Deck failure logger.
	 * @param CommentChange $change Confirmed native comment change. */
	public function __construct(DeckGatewayInterface $gateway, LoggerInterface $logger, private CommentChange $change) {
		parent::__construct($gateway, $logger);
	}

	/** {@inheritDoc} */
	public function handle(array $arguments, string $userId): array {
		return $this->run(fn (): array => $this->change->apply(self::TOOL, $arguments, $userId));
	}

	/** {@inheritDoc} */
	protected function toolName(): string {
		return self::TOOL;
	}
}
