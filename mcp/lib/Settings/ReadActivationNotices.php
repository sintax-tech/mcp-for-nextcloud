<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Settings\Integration\AppReadAvailability;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/** Records audience changes and sends affected permissions to the shared administration notice. */
final class ReadActivationNotices {
	/** Shared review notice ID. */
	public const NOTICE = 'read_activation';
	private const KEY_PREFIX = 'read_activation_';
	private const ATTEMPTS = 3;

	/**
	 * @param IAppConfig $config previously observed app audiences, separate from policy
	 * @param AppReadAvailability $availability native app audience
	 * @param ReadActivationRecipients $recipients policy check for people in the newly available audience
	 * @param ReviewNoticeStore $notices shared administration notice
	 * @param PolicyWriter $writer serializes audience changes with the corresponding notice
	 * @param PolicyStateMapper $state compares the policy generation used to resolve recipients
	 * @param LoggerInterface $logger reports failed observations on the admin page
	 */
	public function __construct(
		private IAppConfig $config,
		private AppReadAvailability $availability,
		private ReadActivationRecipients $recipients,
		private ReviewNoticeStore $notices,
		private PolicyWriter $writer,
		private PolicyStateMapper $state,
		private LoggerInterface $logger,
	) {}

	/**
	 * Reconcile the recorded audience after a native event or on an admin visit.
	 * An app with no baseline counts as previously unavailable. The first observation enumerates
	 * all current default readers, including for apps already enabled when MCP is upgraded.
	 *
	 * @param string $app Nextcloud app ID
	 */
	public function observe(string $app): void {
		if (isset(ReadActivationRecipients::modules()[$app])) {
			$this->config->clearCache(false);
			$this->reconcile($app);
		}
	}

	/** Compare an available app with the last committed observation. */
	private function reconcile(string $app): void {
		$key = self::KEY_PREFIX . $app;
		for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
			$raw = $this->config->getValueString(GrantPolicy::APP, $key, lazy: true);
			$before = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
			$setting = $this->availability->setting($app);
			$audience = $this->availability->audience($app, $setting);
			if ($before === $audience) {
				return;
			}
			$policy = $this->state->state();
			$expanded = $before !== null && ($audience === null || array_diff($audience, $before) !== []);
			$affected = $expanded ? $this->recipients->affected($app, $before, $audience) : [];
			if ($this->record($app, $key, $raw, $setting, $audience, $policy, $affected)) {
				return;
			}
			$this->config->clearCache(false);
		}
		throw new PolicyUnavailable('App audience or policy kept changing while recording default reads');
	}

	/**
	 * @param string $app Nextcloud app ID
	 * @param string $key the app audience preference
	 * @param string $expected the baseline used to resolve the recipients
	 * @param string $setting the native enabled setting used to resolve the recipients
	 * @param list<string>|null $audience the new audience
	 * @param array{revision:string,lock_seq:string,auth_epoch:string} $policy the policy used to resolve the recipients
	 * @param list<array{uid:string,name:string,module:string}> $affected newly available default reads
	 * @return bool whether this observation was still current and committed
	 */
	private function record(string $app, string $key, string $expected, string $setting, ?array $audience, array $policy, array $affected): bool {
		return $this->writer->underMutex(function () use ($app, $key, $expected, $setting, $audience, $policy, $affected): bool {
			$this->config->clearCache(false);
			$current = $this->state->state();
			if ($this->config->getValueString(GrantPolicy::APP, $key, lazy: true) !== $expected
				|| $this->availability->setting($app) !== $setting
				|| $current['revision'] !== $policy['revision']
				|| $current['auth_epoch'] !== $policy['auth_epoch']) {
				return false;
			}
			$this->notices->appendHeld(self::NOTICE, array_map(static fn (array $item): array => $item + ['app' => $app], $affected));
			$this->config->setValueString(GrantPolicy::APP, $key, json_encode($audience, JSON_THROW_ON_ERROR), lazy: true);
			return true;
		});
	}

	/** Reconcile a missed event or an app becoming supported after a version update. */
	public function refresh(): void {
		$this->config->clearCache(false);
		foreach (array_keys(ReadActivationRecipients::modules()) as $app) {
			try {
				$this->reconcile($app);
			} catch (Throwable $e) {
				$this->logger->warning('Could not refresh a default MCP read activation notice.', ['app' => 'mcp', 'exception' => $e]);
			}
		}
	}
}
