<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\L10n\Translator;
use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/** The type of the MCP write events: feed only, never an email nor a push notification. */
final class WriteActivityType extends ActivitySettings {
	/** @param IL10N $l10n translations in the language of the current account */
	public function __construct(private IL10N $l10n) {
	}

	/** @return string stored identifier of the type */
	public function getIdentifier(): string {
		return WriteActivity::TYPE;
	}

	/** @return string name shown in the Activity settings */
	public function getName(): string {
		return Translator::with($this->l10n, static fn (): string => Translator::t('Actions through MCP for Cloud'));
	}

	/** @return string group of the type in the Activity settings */
	public function getGroupIdentifier(): string {
		return WriteActivity::APP;
	}

	/** @return string the product name; a brand, never translated */
	public function getGroupName(): string {
		return 'MCP for Cloud';
	}

	/** @return int position among the other types */
	public function getPriority(): int {
		return 70;
	}

	/** @return bool no email for these events */
	public function canChangeMail(): bool {
		return false;
	}

	/** @return bool no email for these events */
	public function isDefaultEnabledMail(): bool {
		return false;
	}

	/** @return bool no push notification for these events */
	public function canChangeNotification(): bool {
		return false;
	}

	/** @return bool no push notification for these events */
	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}
