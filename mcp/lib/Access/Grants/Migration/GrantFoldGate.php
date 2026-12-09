<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\IConfig;

/**
 * Which modules wait for a grant fold that is not applied yet. The native repair runner logs a failing step and goes
 * on, so an upgrade can end with the new catalog and the old stored grants: until the fold is applied (by the next
 * repair run, or by "Try again" on the admin page), every operation of such a module is denied, never answered under
 * the new meaning with the old policy. An unreadable record of applied folds blocks every module that has a fold.
 */
final class GrantFoldGate {
	/** @var list<GrantFold>|null the folds of this version, built on first use */
	private ?array $folds;

	/**
	 * @param IConfig $config official app values
	 * @param list<GrantFold>|null $folds use the registered folds when omitted
	 */
	public function __construct(private IConfig $config, ?array $folds = null) {
		$this->folds = $folds;
	}

	/** @return list<GrantFold> folds registered for this version */
	public function folds(): array {
		return $this->folds ??= GrantFolds::all();
	}

	/**
	 * @param IConfig $config official app values
	 * @return list<string> ids of the folds already applied, or null when the record is unreadable
	 */
	public static function applied(IConfig $config): ?array {
		$ids = json_decode($config->getAppValue(GrantPolicy::APP, GrantFoldRunner::APPLIED_KEY, '[]'), true);
		return is_array($ids) && array_is_list($ids) && array_filter($ids, 'is_string') === $ids ? $ids : null;
	}

	/** @return list<string> modules whose operations stay denied until their fold is applied */
	public function blocked(): array {
		$folds = $this->folds();
		if ($folds === []) {
			return [];
		}
		$applied = self::applied($this->config);
		$blocked = [];
		foreach ($folds as $fold) {
			if ($applied === null || !in_array($fold->id, $applied, true)) {
				$blocked[] = $fold->module;
			}
		}
		return array_values(array_unique($blocked));
	}
}
