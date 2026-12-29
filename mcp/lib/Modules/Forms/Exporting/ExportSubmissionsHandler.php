<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Exporting;

/** Delegates the export handle operation. */
final class ExportSubmissionsHandler {
	/** @param ExportSubmissionsFlow $flow Shared export state and policy. */
	public function __construct(private ExportSubmissionsFlow $flow) {}

	/**
	 * @param array $arguments Validated request.
	 * @param string $uid Authenticated actor.
	 * @return array Export operation result.
	 */
	public function handle(array $arguments, string $uid): array {
		return $this->flow->run($arguments, $uid, true);
	}
}
