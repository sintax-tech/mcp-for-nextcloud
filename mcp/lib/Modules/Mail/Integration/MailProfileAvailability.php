<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Access\Grants\{GrantCatalog, MailToolsAvailability};
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Modules\Mail\MailToolCatalog;
use OCA\Mcp\Modules\Mail\Presentation\MailSyncMessages;
use OCP\App\IAppManager;

/** Applies the same installed-version restrictions to tool discovery and the access inspector. */
final class MailProfileAvailability implements MailToolsAvailability {
	/** Tools with native paths still awaiting their Mail 6 ports or end-to-end verification. */
	private const DEFERRED = [
		'mail_send_message',
		'mail_read_attachment', 'mail_save_attachment',
	];

	/** @param MailVersionProfile $profile Mail native signatures. @param MailFlagBatchSupport $batch Legacy batch probe. @param IAppManager $apps App enablement. */
	public function __construct(
		private readonly MailVersionProfile $profile,
		private readonly MailFlagBatchSupport $batch,
		private readonly IAppManager $apps,
		private readonly ?MailSyncProfile $sync = null,
	) {}

	/** @param list<array<string,mixed>> $definitions Mail definitions. @return list<array<string,mixed>> Available definitions. */
	public function filter(array $definitions): array {
		if ($this->sync !== null && $this->sync->mode() === null) {
			$definitions = array_values(array_filter($definitions, static fn (array $tool): bool => $tool['name'] !== 'mail_sync'));
			foreach ($definitions as &$tool) {
				if (!in_array($tool['name'], ['mail_list_mailboxes', 'mail_list_messages', 'mail_search_messages'], true)) { continue; }
				unset($tool['inputSchema']['properties']['sync_before'], $tool['inputSchema']['properties']['live']);
				$tool['description'] = str_replace(
					[MailSyncMessages::REFRESH_TREE, MailSyncMessages::REFRESH_FOLDER, MailSyncMessages::REFRESH_SEARCH],
					'', $tool['description'],
				);
			}
			unset($tool);
		}
		if (!$this->profile->needsProfile()) {
			return $definitions;
		}
		if (!$this->profile->supported()) {
			return [];
		}
		return array_values(array_filter($definitions, static fn (array $tool): bool => !in_array($tool['name'], self::DEFERRED, true)));
	}

	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		if (!$this->profile->needsProfile()) {
			return $this->batch->capabilityReason();
		}
		if (!AppEnablement::forAnyone($this->apps, 'mail')) {
			return null;
		}
		$supported = $this->profile->supported();
		return [
			'code' => $supported ? 'mail_profile_deferred' : 'mail_profile_unsupported',
			'operations' => $supported ? ['send', 'read_attachments', 'save_attachments'] : GrantCatalog::CATALOG['mail'],
			'tools' => $supported ? self::DEFERRED : array_map(static fn (string $tool): string => $tool::definition()->name, MailToolCatalog::TOOLS),
		];
	}
}
