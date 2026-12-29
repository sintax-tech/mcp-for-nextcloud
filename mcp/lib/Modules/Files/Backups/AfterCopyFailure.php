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
		try {
			$visible = self::stillVisible($file, $guard);
		} catch (PolicyUnavailable $e) {
			throw self::unavailable($e, $copy->path, $written || !$refused);
		}
		if (!$visible) {
			return self::failure(CommonMessages::notFound(), $written || !$refused);
		}
		if ($error instanceof UnverifiedCopy) {
			return $error;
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
				return new ToolFailure(EditingMessages::writeFailed($copy->path, $copy->holds()));
			}
		}
		return match (true) {
			$error instanceof FileTypeDenied, $error instanceof FileWritePolicyUnavailable => new ToolFailure(EditingMessages::writeFailed($copy->path, $copy->holds())),
			$error instanceof LockWriteFailure => $error->withNote($note),
			$error instanceof ToolFailure => self::failure($error->getMessage() . ' ' . $note, $written || $error instanceof PartialWriteFailure),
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
	 * @param bool $written whether the file was, or may have been, written
	 * @return ToolFailure a refusal, or a write whose result is not known
	 */
	private static function failure(string $message, bool $written): ToolFailure {
		return $written ? new UncertainWriteFailure($message) : new ToolFailure($message);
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
