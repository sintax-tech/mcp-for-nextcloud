<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCP\App\IAppManager;

/** The capability mail.reply: the installed Mail app answers in the thread as {@see MailReplySupport} records. */
final class MailReplyProbe implements CapabilityProbe {
	/** @param IAppManager $apps installed Mail version */
	public function __construct(private IAppManager $apps) {
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return ['mail.reply'];
	}

	/** {@inheritDoc} */
	public function supports(string $key): bool {
		return $key === 'mail.reply' && MailReplySupport::available($this->apps);
	}
}
