<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;

/**
 * Discovery-only seam for mail.flags_batch: the unit runtime has no Mail classes, so the real probe (MailFlagBatchSupport) is off
 * there; its shape checks are proven by MailFlagBatchSupportTest.
 */
final class MailFlagBatchDiscoveryProbe implements CapabilityProbe {
	/** @param bool $enabled simulated flag calls of the installed Mail */
	public function __construct(private bool $enabled = true) {}
	/** @return list<string> the batch key */
	public function keys(): array { return ['mail.flags_batch']; }
	/** @param string $key requested capability @return bool explicit test state */
	public function supports(string $key): bool { return $key === 'mail.flags_batch' && $this->enabled; }
}
