<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

/** Adapts one Forms sharing preview to the common ACL flow. */
final class SetFormInstanceAccessPreview {
	/** @param ShareFlow $flow Shared ACL boundary. */
	public function __construct(private ShareFlow $flow) {}

	/** @return array<string,mixed> Native sharing proposal. */
	public function preview(array $arguments, string $actor): array {
		return $this->flow->preview(ShareFlow::INSTANCE, $arguments, $actor);
	}
}
