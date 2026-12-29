<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools\Results;

/** A write that may have taken effect, or did so only in part, told with a message safe to show to the client. */
final class UncertainWriteFailure extends PartialWriteFailure {
	/**
	 * Runs what follows a write that already happened: a refusal there no longer means nothing was written.
	 *
	 * @template T
	 * @param callable(): T $work checks and reads of the receipt
	 * @return T what it returned
	 * @throws PartialWriteFailure the refusal, with the same message
	 */
	public static function after(callable $work): mixed {
		try {
			return $work();
		} catch (PartialWriteFailure $failure) {
			throw $failure;
		} catch (ToolFailure $failure) {
			throw new self($failure->getMessage(), $failure->getCode(), $failure);
		}
	}
}
