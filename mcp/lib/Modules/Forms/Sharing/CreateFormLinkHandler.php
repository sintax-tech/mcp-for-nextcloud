<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

/** Adapts the Forms public-link write to its confirmation flow. */
final class CreateFormLinkHandler {
	/** @param LinkFlow $flow Public-link authorization and native operation. */
	public function __construct(private LinkFlow $flow) {}

	/**
	 * @param array<string,mixed> $arguments Validated tool input.
	 * @param string $actor Authenticated owner user ID.
	 * @return array<string,mixed> Native receipt.
	 */
	public function handle(array $arguments, string $actor): array {
		return $this->flow->handle(LinkFlow::CREATE, $arguments, $actor);
	}
}
