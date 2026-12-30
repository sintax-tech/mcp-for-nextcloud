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
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCP\App\IAppManager;

/** Applies the same installed-version restrictions to tool discovery and the access inspector. */
final class MailProfileAvailability implements MailToolsAvailability {
	/** Tools with native paths still awaiting their Mail 6 ports or end-to-end verification. */
	private const DEFERRED = [
		'mail_create_draft', 'mail_send_draft', 'mail_send_message', 'mail_reply_message',
		'mail_read_attachment', 'mail_save_attachment', 'mail_set_tags',
	];

	/** @param MailVersionProfile $profile Mail native signatures. @param MailFlagBatchSupport $batch Legacy batch probe. @param IAppManager $apps App enablement. */
	public function __construct(
		private readonly MailVersionProfile $profile,
		private readonly MailFlagBatchSupport $batch,
		private readonly IAppManager $apps,
	) {}

	/** @param list<array<string,mixed>> $definitions Mail definitions. @return list<array<string,mixed>> Available definitions. */
	public function filter(array $definitions): array {
		if (!$this->profile->needsProfile()) {
			return $definitions;
		}
		if (!$this->profile->supported()) {
			return [];
		}
		$available = [];
		foreach ($definitions as $tool) {
			if (in_array($tool['name'], self::DEFERRED, true)) {
				continue;
			}
			if ($tool['name'] === 'mail_search_messages') {
				unset($tool['inputSchema']['properties']['body']);
			}
			$available[] = $tool;
		}
		return $available;
	}

	/** @param string $name Tool name. @param array<string,mixed> $arguments Tool arguments. @return string|null Reason for a deferred argument. */
	public function unsupportedArgument(string $name, array $arguments): ?string {
		return $name === 'mail_search_messages' && array_key_exists('body', $arguments) && $this->profile->needsProfile()
			? MailMessages::bodySearchUnavailable()
			: null;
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
			'operations' => $supported ? ['draft', 'send', 'tags', 'read_attachments', 'save_attachments'] : GrantCatalog::CATALOG['mail'],
			'tools' => $supported ? self::DEFERRED : array_map(static fn (string $tool): string => $tool::definition()->name, MailToolCatalog::TOOLS),
		];
	}
}
