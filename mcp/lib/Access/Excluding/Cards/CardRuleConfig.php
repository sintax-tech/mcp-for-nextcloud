<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use Throwable;

/** Presence-aware official config participant; called inside the same policy transaction as revision and outbox. */
final class CardRuleConfig {
	/** Official app-wide key containing both card protection layers. */
	public const CONFIG_KEY = 'excluded_card_objects';

	/** @param IAppConfig $config Official app configuration sharing the policy engine connection.
	 * @param CardRuleCodec $codec Closed versioned envelope and capacity validation.
	 */
	public function __construct(private IAppConfig $config, private CardRuleCodec $codec = new CardRuleCodec()) {}

	/** @return string|null Exact valid raw state; null means the key was absent, never an empty string.
	 * @throws PolicyUnavailable On invalid or unavailable native state, sanitized without a previous exception.
	 */
	public function read(): ?string {
		try {
			$this->config->clearCache(false);
			$raw = $this->config->hasKey('mcp', self::CONFIG_KEY, null) ? $this->config->getValueString('mcp', self::CONFIG_KEY, '', true) : null;
			$this->codec->decode($raw);
			return $raw;
		} catch (Throwable) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
	}

	/** @param string|null $raw Complete validated state, or null for exact deletion during undo.
	 * @return void No partial/oversized state is sent to the native setter.
	 * @throws PolicyUnavailable On rejected input or failed official storage, with no actor/content in the chain.
	 */
	public function write(?string $raw): void {
		try {
			$this->codec->decode($raw);
			if ($raw === null) { $this->config->deleteKey('mcp', self::CONFIG_KEY); }
			elseif (!$this->config->setValueString('mcp', self::CONFIG_KEY, $raw, true)) { throw new PolicyUnavailable(); }
		} catch (Throwable) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
	}
}
