<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Deck\Integration\{BoardCloneApi, DeckBoardClone};
use Psr\Log\LoggerInterface;

/** Runs one native clone after fresh authorization and explicit approval. */
final class BoardCloneHandler {
	/** @param BoardClonePreview $planner Revalidates native source and the entire audience.
	 * @param DeckBoardClone $native Native duplication and partial candidate lookup.
	 * @param BoardCloneReceipt $receipts Read-back verification.
	 * @param LoggerInterface $logger Diagnostics without board or participant data. */
	public function __construct(private BoardClonePreview $planner, private DeckBoardClone $native,
		private BoardCloneReceipt $receipts, private LoggerInterface $logger) {}

	/** @param array<string,mixed> $args Approved arguments. @param string $actor Authenticated caller.
	 * @return array<string,mixed> Plan or observation of the clone attempt. */
	public function execute(array $args, string $actor): array {
		if (!WriteGate::confirmed($args)) {
			return WriteGate::envelope(['name' => BoardCloneApi::TOOL], $this->planner->prepare($args, $actor)[1]);
		}
		PlanState::require($args);
		$before = $this->native->owned($actor);
		[$state, $plan] = $this->planner->prepare($args, $actor);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $args)
			|| ($plan['requiresSharedConfirmation'] && ($args['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}
		$id = $candidate = null;
		$checks = array_fill_keys(['board', 'access', 'labels', 'lists', 'cards'], null);
		try {
			$id = $this->native->duplicate($actor, $args['board_id'], $state['options']);
		} catch (\Throwable $error) {
			$this->logger->warning('MCP Deck clone interrupted: {exception}', ['exception' => $error::class]);
		}
		try {
			if (($id ?? 0) < 1) {
				$candidate = $this->native->candidate($actor, $before, $state['identity']);
			}
			$observed = ($id ?? 0) > 0 ? $id : $candidate;
			if ($observed !== null) {
				$checks = $this->receipts->checks($actor, $observed, $state);
			}
		} catch (\Throwable $error) {
			$this->logger->warning('MCP Deck clone read-back interrupted: {exception}', ['exception' => $error::class]);
		}
		$confirmed = ($id ?? 0) > 0 && !in_array(false, $checks, true) && !in_array(null, $checks, true);
		$result = ['confirmed' => $confirmed, 'source_board_id' => $args['board_id']];
		if (($id ?? 0) > 0) {
			$result['board_id'] = $id;
		} elseif ($candidate !== null) {
			$result['possible_board_id'] = $candidate;
		}
		$result['copy_checks'] = $checks;
		$result['message'] = $confirmed
			? Translator::t('Deck confirmed the requested copy. Card colors and start dates are omitted.')
			: self::incomplete($checks);
		return ToolResult::structured(ToolResult::encode($result), $result);
	}

	/** @param array<string,bool|null> $checks Native read-back per section. @return string What differs or could not be read. */
	private static function incomplete(array $checks): string {
		$labels = ['board' => Translator::t('board details'), 'access' => Translator::t('access'),
			'labels' => Translator::t('labels'), 'lists' => Translator::t('lists'), 'cards' => Translator::t('cards')];
		$missing = array_intersect_key($labels, array_filter($checks, static fn (?bool $state): bool => $state !== true));
		$message = Translator::t('Deck could not verify a complete copy. A partial copy may exist. Check your boards before trying again.');
		return $missing === [] ? $message : $message . ' ' . Translator::t('Different or unverified: %s.', [implode(', ', $missing)]);
	}
}
