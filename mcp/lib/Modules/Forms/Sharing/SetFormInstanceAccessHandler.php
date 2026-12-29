<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

/** Adapts one Forms sharing write to the common ACL flow. */
final class SetFormInstanceAccessHandler {
	/** @param ShareFlow $flow Shared ACL boundary. */
	public function __construct(private ShareFlow $flow) {}

	/** @return array<string,mixed> Native sharing receipt. */
	public function handle(array $arguments, string $actor): array {
		return $this->flow->handle(ShareFlow::INSTANCE, $arguments, $actor);
	}
}
