<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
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
	 * @param PolicyWriter $writer serializes audience changes with the corresponding notice
	 * @param LoggerInterface $logger reports failed observations on the admin page
	 */
	public function __construct(
		private IAppConfig $config,
		private AppReadAvailability $availability,
		private ReadActivationRecipients $recipients,
		private ReviewNoticeStore $notices,
		private PolicyWriter $writer,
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
		$affected = [];
		if (($raw !== '' || $enabled) && $before !== null && ($audience === null || array_diff($audience, $before) !== [])) {
			if ($raw === '') {
				// Retain the first activation signal if recipient resolution fails before the next admin load.
				if (!$this->record($key, '', '[]', [])) {
					return;
				}
				$raw = '[]';
			}
			$affected = array_map(static fn (array $item): array => $item + ['app' => $app], $this->recipients->affected($app, $before));
		}
		$this->record($key, $raw, json_encode($audience, JSON_THROW_ON_ERROR), $affected);
	}

	/**
	 * @param string $key the app audience preference
	 * @param string $expected the baseline used to resolve the recipients
	 * @param string $audience the new audience as JSON
	 * @param list<array{uid:string,name:string,module:string,app:string}> $affected newly available default reads
	 * @return bool whether this observation was still current and committed
	 */
	private function record(string $key, string $expected, string $audience, array $affected): bool {
		return $this->writer->underMutex(function () use ($key, $expected, $audience, $affected): bool {
			if ($this->config->getValueString(GrantPolicy::APP, $key, lazy: true) !== $expected) {
				return false;
			}
			$this->notices->appendHeld(self::NOTICE, $affected);
			$this->config->setValueString(GrantPolicy::APP, $key, $audience, lazy: true);
			return true;
		});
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
