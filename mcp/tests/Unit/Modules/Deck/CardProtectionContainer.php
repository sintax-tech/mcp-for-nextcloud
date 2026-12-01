<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Access\Excluding\Cards\CardProtections;
use Psr\Container\ContainerInterface;

/** Legacy native-service fixture explicitly supplies the new mandatory policy port without altering native doubles. */
final class CardProtectionContainer implements ContainerInterface {
	/** @param ContainerInterface $native Existing native services. @param CardProtections $cards Explicit test policy. */
	public function __construct(private ContainerInterface $native, private CardProtections $cards) {}
	/** {@inheritDoc} */
	public function get(string $id): mixed { return $id === CardProtections::class ? $this->cards : $this->native->get($id); }
	/** {@inheritDoc} */
	public function has(string $id): bool { return $id === CardProtections::class || $this->native->has($id); }
}
