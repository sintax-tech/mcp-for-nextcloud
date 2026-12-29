<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Access\Grants\FormsAvailability;
use OCA\Mcp\Access\Grants\MailToolsAvailability;
use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Access\Grants\TablesAvailability;

/** Collect installation-level capability metadata for effective access. */
final class ModuleCapabilityReasons {
	/**
	 * @param NewsAvailability $news News availability port.
	 * @param ActivityAvailability $activity Activity availability port.
	 * @param TablesAvailability $tables Tables availability port.
	 * @param FormsAvailability $forms Forms availability port.
	 * @param \OCA\Mcp\Access\Grants\DeckMembershipAvailability|null $deck Deck availability port.
	 * @param MailToolsAvailability|null $mail Mail availability port.
	 */
	public function __construct(
		private NewsAvailability $news,
		private ActivityAvailability $activity,
		private TablesAvailability $tables,
		private FormsAvailability $forms,
		private ?\OCA\Mcp\Access\Grants\DeckMembershipAvailability $deck = null,
		private ?MailToolsAvailability $mail = null,
	) {}

	/** @return array<string,array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string,supportedVersions?:list<string>,operations?:list<string>,tools?:list<string>,also?:array{code:string,tools:list<string>}|list<array{code:string,tools:list<string>,operations?:list<string>}>}> By module. */
	public function all(): array {
		$reasons = [];
		$news = $this->news->incompatibility();
		if ($news !== null) {
			$reasons['news'] = ['code' => $news];
			if ($news === NewsAvailability::VERSION && ($version = $this->news->unsupportedVersion()) !== null) {
				$reasons['news']['version'] = $version;
			}
		}
		if (($activity = $this->activity->capabilityReason()) !== null) {
			$reasons['activity'] = $activity;
		}
		if (($tables = $this->tables->capabilityReason()) !== null) {
			$reasons['tables'] = $tables;
		}
		if (($forms = $this->forms->capabilityReason()) !== null) {
			$reasons['forms'] = $forms;
		}
		if (($deck = $this->deck?->capabilityReason()) !== null) {
			$reasons['deck'] = $deck;
		}
		if (($mail = $this->mail?->capabilityReason()) !== null) {
			$reasons['mail'] = $mail;
		}
		return $reasons;
	}
}
