<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Cloning;

/** Delegates the question clone handle path. */
final class CloneQuestionHandler {
	/** @param CloneFlow $flow Confirmed native cloning flow. */
	public function __construct(private CloneFlow $flow) {}

	/**
	 * @param array $args Validated arguments.
	 * @param string $uid Authenticated actor.
	 * @return array MCP handle result.
	 */
	public function handle(array $args, string $uid): array {
		return $this->flow->handle(CloneFlow::QUESTION, $args, $uid);
	}
}
