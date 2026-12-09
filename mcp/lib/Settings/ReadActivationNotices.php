<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Settings\Integration\AppReadAvailability;
use OCP\IAppConfig;
use OCP\IUserManager;

/** Stores the previously observed audiences and the affected users for notices in admin settings. */
final class ReadActivationNotices {
	private const KEY_PREFIX = 'read_activation_';

	/**
	 * @param IAppConfig $config persistent notice state, separate from policy
	 * @param AppReadAvailability $availability native app audience
	 * @param ReadActivationRecipients $recipients policy check for people in the newly available audience
	 * @param IUserManager $users display names for the admin page
	 */
	public function __construct(
		private IAppConfig $config,
		private AppReadAvailability $availability,
		private ReadActivationRecipients $recipients,
		private IUserManager $users,
	) {}

	/**
	 * Record a native activation or reconcile the current audience on the next admin page load.
	 *
	 * @param string $app Nextcloud app ID
	 * @param bool $enabled a native enable event establishes a transition even before the first admin visit
	 * @param bool $disabled a native disable event establishes absence regardless of AppManager's request cache
	 * @return array{audience:list<string>|null, id?:string, users?:list<array{uid:string,module:string}>}
	 */
	public function observe(string $app, bool $enabled = false, bool $disabled = false): array {
		if (!isset(ReadActivationRecipients::modules()[$app])) {
			return ['audience' => []];
		}
		$key = self::KEY_PREFIX . $app;
		$raw = $this->config->getValueString(GrantPolicy::APP, $key);
		$state = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
		$audience = $disabled ? [] : $this->availability->audience($app);
		$known = array_key_exists('audience', $state);
		$before = $known ? $state['audience'] : [];
		if ($known && $before === $audience) {
			return $state;
		}
		if (($known || $enabled) && $before !== null && ($audience === null || array_diff($audience, $before) !== [])) {
			$affected = $this->recipients->affected($app, $before);
			if ($affected !== []) {
				$state['id'] = bin2hex(random_bytes(16));
				$state['users'] = $affected;
			}
		}
		$state['audience'] = $audience;
		$this->config->setValueString(GrantPolicy::APP, $key, json_encode($state, JSON_THROW_ON_ERROR));
		return $state;
	}

	/** @return list<array{id:string, app:string, items:list<array{module:string,uid:string,name:string}>}> activation notices for presentation */
	public function notices(): array {
		$out = [];
		foreach (array_keys(ReadActivationRecipients::modules()) as $app) {
			$state = $this->observe($app);
			$items = [];
			foreach ($state['users'] ?? [] as $item) {
				$user = $this->users->get($item['uid']);
				if ($user !== null) {
					$items[] = $item + ['name' => $user->getDisplayName()];
				}
			}
			if ($items !== []) {
				$out[] = ['id' => $state['id'], 'app' => $app, 'items' => $items];
			}
		}
		return $out;
	}
}
