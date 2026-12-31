<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools\Results;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/** A write that may have taken effect, or did so only in part, told with a message safe to show to the client. */
final class UncertainWriteFailure extends PartialWriteFailure {
	/**
	 * Runs what follows a write that already happened: a refusal there no longer means nothing was written.
	 *
	 * The public answer does not change. A storage refusal, a lock included, keeps the message {@see NodeAccess::run()}
	 * gives it, and a policy that cannot be read still answers 503, only marked as uncertain.
	 *
	 * @template T
	 * @param callable(): T $work checks and reads of the receipt
	 * @return T what it returned
	 * @throws PartialWriteFailure the refusal, with the same message
	 * @throws PolicyUnavailable marked as uncertain, when a policy cannot be read after the write
	 */
	public static function after(callable $work): mixed {
		try {
			return NodeAccess::run($work);
		} catch (PartialWriteFailure $failure) {
			throw $failure;
		} catch (ToolFailure $failure) {
			throw new self($failure->getMessage(), $failure->getCode(), $failure);
		} catch (PolicyUnavailable $failure) {
			throw $failure->uncertain ? $failure : new PolicyUnavailable($failure->getMessage(), true, $failure);
		}
	}
}
