<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\News;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;

/** Discovery seam only; native shape and versions are proved separately against both source pins. */
final class NewsDiscoveryProbe implements CapabilityProbe {
	/** @param bool $enabled Simulated `news.native` capability state. */
	public function __construct(private bool $enabled = true) {
	}

	/** @return list<string> Supported capability key. */
	public function keys(): array {
		return ['news.native'];
	}

	/**
	 * @param string $key Queried capability key.
	 * @return bool Explicit discovery state.
	 */
	public function supports(string $key): bool {
		return $key === 'news.native' && $this->enabled;
	}
}
