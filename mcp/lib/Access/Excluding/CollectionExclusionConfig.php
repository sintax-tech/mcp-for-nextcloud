<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use Throwable;

/** Exact presence-aware config access used only inside the policy engine's local transaction. */
final class CollectionExclusionConfig {
	/** @param IAppConfig $config Official storage sharing the policy engine connection. */
	public function __construct(private IAppConfig $config) {}

	/** @return string|null Valid complete raw document, or null for an absent key.
	 * @throws PolicyUnavailable On invalid data or unavailable storage; never substitutes an empty selection.
	 */
	public function read(): ?string {
		try {
			$this->config->clearCache(false);
			if (!$this->config->hasKey('mcp', CollectionExclusionStore::CONFIG_KEY, null)) { return null; }
			$raw = $this->config->getValueString('mcp', CollectionExclusionStore::CONFIG_KEY, '', true);
			CollectionExclusionStore::identities($raw);
			return $raw;
		} catch (Throwable) { throw new PolicyUnavailable('Collection exclusion policy unavailable'); }
	}

	/** @param string|null $raw Valid snapshot, or null to delete the key instead of writing an empty string.
	 * @return void @throws PolicyUnavailable On a failed official write.
	 */
	public function write(?string $raw): void {
		try {
			if ($raw === null) { $this->config->deleteKey('mcp', CollectionExclusionStore::CONFIG_KEY); }
			else {
				CollectionExclusionStore::identities($raw);
				if (!$this->config->setValueString('mcp', CollectionExclusionStore::CONFIG_KEY, $raw, true)) {
					throw new PolicyUnavailable();
				}
			}
		} catch (Throwable) { throw new PolicyUnavailable('Collection exclusion policy unavailable'); }
	}
}
