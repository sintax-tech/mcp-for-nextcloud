<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use Throwable;

/** Exact official configuration presence/value; mutation belongs only to the existing policy transaction. */
final class EventRuleConfig {
	public const KEY = 'excluded_calendar_objects';

	/** @param IAppConfig $config Official same-connection app config, with EX-1's string type and true flag.
	 * @param EventRuleDocument $document Closed registry and bounded envelope validation.
	 */
	public function __construct(private IAppConfig $config, private EventRuleDocument $document) {}

	/** @return string|null Complete validated raw value, or actual absence. Never substitute absence after read failure.
	 * @throws PolicyUnavailable For invalid or unavailable data, without private exception chains.
	 */
	public function read(): ?string {
		try {
			$this->config->clearCache(false);
			if (!$this->config->hasKey('mcp', self::KEY, null)) { return null; }
			$raw = $this->config->getValueString('mcp', self::KEY, '', true);
			$this->document->decode($raw);
			return $raw;
		} catch (Throwable) { throw new PolicyUnavailable('Event exclusion policy unavailable'); }
	}

	/** @param string|null $raw Fully encoded bounded document, or null for exact absence restoration.
	 * @return void Must be invoked only by the local callback of the shared policy engine, never by an HTTP adapter.
	 * @throws PolicyUnavailable Before writing bad snapshots, or when the official write fails.
	 */
	public function write(?string $raw): void {
		try {
			if ($raw === null) { $this->config->deleteKey('mcp', self::KEY); return; }
			$this->document->decode($raw);
			if (!$this->config->setValueString('mcp', self::KEY, $raw, true)) { throw new PolicyUnavailable(); }
		} catch (Throwable) { throw new PolicyUnavailable('Event exclusion policy unavailable'); }
	}
}
