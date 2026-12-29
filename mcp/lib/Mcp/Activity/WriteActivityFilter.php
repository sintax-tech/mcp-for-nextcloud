<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\L10n\Translator;
use OCP\Activity\IFilter;
use OCP\IL10N;
use OCP\IURLGenerator;

/** Filter of the Activity app that shows only what was done through MCP. */
final class WriteActivityFilter implements IFilter {
	/**
	 * @param IL10N $l10n translations in the language of the current account
	 * @param IURLGenerator $urls icon of the app
	 */
	public function __construct(private IL10N $l10n, private IURLGenerator $urls) {
	}

	/** @return string stable identifier, part of the address of the filter */
	public function getIdentifier(): string {
		return WriteActivity::TYPE;
	}

	/** @return string name shown in the sidebar of Activity */
	public function getName(): string {
		return Translator::with($this->l10n, static fn (): string => Translator::t('Actions through MCP for Cloud'));
	}

	/** @return int position among the other filters */
	public function getPriority(): int {
		return 70;
	}

	/** @return string absolute address of the icon */
	public function getIcon(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath(WriteActivity::APP, 'app-dark.svg'));
	}

	/**
	 * @param list<string> $types types the account shows in its feed
	 * @return list<string> only the MCP writes, when the account shows them
	 */
	public function filterTypes(array $types): array {
		return array_values(array_intersect([WriteActivity::TYPE], $types));
	}

	/** @return list<string> apps whose events the filter shows */
	public function allowedApps(): array {
		return [WriteActivity::APP];
	}
}
