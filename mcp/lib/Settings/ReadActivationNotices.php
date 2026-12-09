<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Settings\Integration\AppReadAvailability;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/** Records audience changes and sends affected permissions to the shared administration notice. */
final class ReadActivationNotices {
	/** Shared review notice ID. */
	public const NOTICE = 'read_activation';
	private const KEY_PREFIX = 'read_activation_';

	/**
	 * @param IAppConfig $config previously observed app audiences, separate from policy
	 * @param AppReadAvailability $availability native app audience
	 * @param ReadActivationRecipients $recipients policy check for people in the newly available audience
	 * @param ReviewNoticeStore $notices shared administration notice
	 * @param LoggerInterface $logger reports failed observations on the admin page
	 */
	public function __construct(
		private IAppConfig $config,
		private AppReadAvailability $availability,
		private ReadActivationRecipients $recipients,
		private ReviewNoticeStore $notices,
		private LoggerInterface $logger,
	) {}

	/**
	 * Record a native activation or reconcile the current audience on the next admin page load.
	 *
	 * @param string $app Nextcloud app ID
	 * @param bool $enabled a native enable event establishes a transition even before the first admin visit
	 * @param bool $disabled a native disable event establishes absence regardless of AppManager's request cache
	 */
	public function observe(string $app, bool $enabled = false, bool $disabled = false): void {
		if (!isset(ReadActivationRecipients::modules()[$app])) {
			return;
		}
		$key = self::KEY_PREFIX . $app;
		$raw = $this->config->getValueString(GrantPolicy::APP, $key, lazy: true);
		$before = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
		$audience = $disabled ? [] : $this->availability->audience($app);
		if ($raw !== '' && $before === $audience) {
			return;
		}
		if (($raw !== '' || $enabled) && $before !== null && ($audience === null || array_diff($audience, $before) !== [])) {
			if ($raw === '') {
				// Retain the first activation signal if recipient resolution fails before the next admin load.
				$this->config->setValueString(GrantPolicy::APP, $key, '[]', lazy: true);
			}
			$affected = array_map(static fn (array $item): array => $item + ['app' => $app], $this->recipients->affected($app, $before));
			$this->notices->append(self::NOTICE, $affected);
		}
		$this->config->setValueString(GrantPolicy::APP, $key, json_encode($audience, JSON_THROW_ON_ERROR), lazy: true);
	}

	/** Reconcile a missed event or an app becoming supported after a version update. */
	public function refresh(): void {
		foreach (array_keys(ReadActivationRecipients::modules()) as $app) {
			try {
				$this->observe($app);
			} catch (Throwable) {
				$this->logger->warning('Could not refresh a default MCP read activation notice.', ['app' => 'mcp']);
			}
		}
	}
}
