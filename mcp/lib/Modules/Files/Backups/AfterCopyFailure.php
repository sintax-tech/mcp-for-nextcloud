<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Backups;

use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\UncheckedWrite;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Lock\LockedException;

/**
 * The failure a write reports once its pre-write copy exists: the cause, closed by where the original is kept.
 *
 * The exception is a file that is no longer visible, for example because an exclusion tag was applied while the copy
 * was taken. Its copy mirrors a hidden file, so naming it would reveal the file: the answer is then the plain
 * visibility refusal, the same one a file hidden from the start gets.
 */
final class AfterCopyFailure {
	/** Static mapping only. */
	private function __construct() {
	}

	/**
	 * @param \Throwable $error What stopped the write after the copy.
	 * @param KeptCopy $copy The copy, compared with the original before it is called that.
	 * @param File $file The file being written, checked again for visibility.
	 * @param FilesAccessGuard|null $guard Scope and exclusion tags; null where the surface has none.
	 * @param bool $written The native write returned successfully before receipt construction failed.
	 * @return ToolFailure The failure to report. It names the copy unless the file is now hidden or the copy is not the original.
	 * @throws PolicyUnavailable When the scope cannot be read to decide whether the file is visible.
	 */
	public static function explain(\Throwable $error, KeptCopy $copy, File $file, ?FilesAccessGuard $guard, bool $written = false): ToolFailure {
		$written = $written || $error instanceof UncheckedWrite;
		// Anything that is not a refusal may have come in the middle of the write.
		$refused = $error instanceof LockedException || $error instanceof NotFoundException
			|| ($error instanceof ToolFailure && !$error instanceof PartialWriteFailure);
		// The copy stays in the user's files, so even a refusal left something behind.
		$effect = $copy->path !== '' || $written || !$refused;
		try {
			$visible = self::stillVisible($file, $guard);
		} catch (PolicyUnavailable $e) {
			throw self::unavailable($e, $copy->path, $written || !$refused);
		}
		if (!$visible) {
			return self::failure(CommonMessages::notFound(), $effect);
		}
		if ($error instanceof UnverifiedCopy) {
			return self::failure($error->getMessage(), $effect, $error);
		}
		$note = $copy->note();
		if ($error instanceof NotFoundException) {
			// Also raised after a write that went through, by metadata read for the receipt: not a write failure.
			$error = new ToolFailure(CommonMessages::notFound());
		}
		if ($error instanceof LockedException) {
			if ($written) {
				return new UncertainWriteFailure(EditingMessages::writeUnconfirmed($copy->path, $copy->holds()));
			}
			$error = NodeAccess::lockFailure($error);
			if (!$error instanceof LockWriteFailure) {
				return self::failure(EditingMessages::writeFailed($copy->path, $copy->holds()), $effect);
			}
		}
		return match (true) {
			$error instanceof FileTypeDenied, $error instanceof FileWritePolicyUnavailable => self::failure(EditingMessages::writeFailed($copy->path, $copy->holds()), $effect),
			$error instanceof LockWriteFailure => $effect ? self::failure($error->withNote($note)->getMessage(), true, $error) : $error->withNote($note),
			$error instanceof ToolFailure => self::failure($error->getMessage() . ' ' . $note, $effect),
			// The storage failed in the middle of the write: nothing proves the file is still the original.
			default => new UncertainWriteFailure($written ? EditingMessages::writeUnconfirmed($copy->path, $copy->holds()) : EditingMessages::writeFailed($copy->path, $copy->holds())),
		};
	}

	/**
	 * @param PolicyUnavailable $error the scope that could not be read, still answered with a 503
	 * @param string $copy path of the pre-write copy, empty when copies are suspended
	 * @param bool $written whether the file was, or may have been, written
	 * @return PolicyUnavailable marked as coming after an effect when there is a copy or a write
	 */
	public static function unavailable(PolicyUnavailable $error, string $copy, bool $written = false): PolicyUnavailable {
		return $copy !== '' || $written ? new PolicyUnavailable($error->getMessage(), true, $error) : $error;
	}

	/**
	 * @param string $message what the person reads
	 * @param bool $effect whether the copy was made, or the file was or may have been written
	 * @param \Throwable|null $cause the refusal itself, when its type says more than its message
	 * @return ToolFailure a refusal that left nothing behind, or a call that did leave something
	 */
	private static function failure(string $message, bool $effect, ?\Throwable $cause = null): ToolFailure {
		return $effect ? new UncertainWriteFailure($message, 0, $cause) : new ToolFailure($message, 0, $cause);
	}

	/**
	 * Whether a failure after the copy may name it: the file is checked again, past any cached decision.
	 *
	 * @param File $file The file being written.
	 * @param FilesAccessGuard|null $guard Scope and exclusion tags.
	 * @return bool Whether the file may still be shown; a check that fails for another reason counts as hidden.
	 * @throws PolicyUnavailable When the scope cannot be read.
	 */
	public static function stillVisible(File $file, ?FilesAccessGuard $guard): bool {
		if ($guard === null) {
			return true;
		}
		$guard->clearCache();
		try {
			return $guard->isVisible($file);
		} catch (PolicyUnavailable $e) {
			throw $e;
		} catch (\Throwable) {
			return false;
		}
	}
}
