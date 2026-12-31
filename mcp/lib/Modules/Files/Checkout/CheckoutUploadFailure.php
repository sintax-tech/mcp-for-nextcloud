<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Checkout;

use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Backups\AfterCopyFailure;
use OCA\Mcp\Modules\Files\Backups\KeptCopy;
use OCA\Mcp\Modules\Files\Backups\UnverifiedCopy;
use OCA\Mcp\Modules\Files\Presentation\CheckoutMessages;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\UncheckedWrite;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\LockMessages;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The HTTP refusal of a checkout upload that failed after its link was spent.
 *
 * Once the pre-write copy exists, a refusal says where the original is kept, as files_edit does, unless the file is no
 * longer visible: the copy mirrors a hidden file, so the answer is then 404 with the plain refusal, the one a missing
 * file gets. When the scope cannot be read to decide, the answer is 503, which asks for a new checkout: the link is spent.
 */
final class CheckoutUploadFailure {
	/**
	 * @param CheckoutRefusals $refusals Safe HTTP responses.
	 * @param LoggerInterface $logger Diagnostics of a write that failed.
	 * @param FilesAccessGuard|null $visibilityGuard Scope and exclusion tags.
	 */
	public function __construct(
		private CheckoutRefusals $refusals,
		private LoggerInterface $logger,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param \Throwable $error What stopped the upload.
	 * @param File $file The file being replaced.
	 * @param KeptCopy|null $kept The copy, once that step finished, so a refusal must account for it; null before.
	 * @param bool $written Whether the native write returned before receipt construction failed.
	 * @return Response The refusal with its status.
	 */
	public function response(\Throwable $error, File $file, ?KeptCopy $kept, bool $written = false): Response {
		if ($error instanceof UncertainWriteFailure && $error->getPrevious() instanceof LockWriteFailure) {
			// A lock met while the copy was being made is still answered as a lock.
			$error = $error->getPrevious();
		}
		if ($error instanceof PolicyUnavailable) {
			return $this->refusals->refuseSpent(Http::STATUS_SERVICE_UNAVAILABLE, CheckoutMessages::uploadUnavailableAfterSpend(), 'unavailable');
		}
		if ($kept !== null) {
			try {
				if (!AfterCopyFailure::stillVisible($file, $this->visibilityGuard)) {
					return $this->refusals->refuseSpent(Http::STATUS_NOT_FOUND, CommonMessages::notFound(), 'target_unavailable');
				}
			} catch (PolicyUnavailable) {
				return $this->refusals->refuseSpent(Http::STATUS_SERVICE_UNAVAILABLE, CheckoutMessages::uploadUnavailableAfterSpend(), 'unavailable');
			}
		}
		$written = $written || $error instanceof UncheckedWrite;
		// A copy that does not hold the original is never called that.
		$note = $kept !== null && !$error instanceof UnverifiedCopy ? ' ' . $kept->note() : '';
		if ($error instanceof NotFoundException) {
			// Also raised after a write that went through, by metadata read for the receipt: not a write failure.
			$error = new ToolFailure(CommonMessages::notFound());
		}
		if ($error instanceof FileTypeDenied || $error instanceof FileWritePolicyUnavailable) {
			return $this->refusals->refuseSpent(Http::STATUS_FORBIDDEN, $error->getMessage() . $note, 'type_policy');
		}
		[$copy, $holds] = [$kept?->path ?? '', $kept?->holds() ?? true];
		if ($error instanceof LockedException) {
			if ($written) {
				return $this->refusals->refuseSpent(Http::STATUS_INTERNAL_SERVER_ERROR, EditingMessages::writeUnconfirmed($copy, $holds), 'write_failed');
			}
			$error = NodeAccess::lockFailure($error);
			if (!$error instanceof LockWriteFailure) {
				return $this->refusals->refuseSpent(Http::STATUS_LOCKED, $error->getMessage() . $note . ' ' . LockMessages::newCheckoutNeeded(), 'locked');
			}
		}
		if ($error instanceof LockWriteFailure) {
			// The link is spent all the same; a backup taken before the refusal holds the untouched original.
			return $this->refusals->lockRefusal($error, $copy === '' ? '' : trim($note));
		}
		if ($error instanceof ToolFailure) {
			return match ($error->getMessage()) {
				CommonMessages::conflict() => $this->refusals->refuseSpent(Http::STATUS_CONFLICT, CheckoutMessages::uploadConflict() . $note, 'conflict'),
				CommonMessages::notFound() => $this->refusals->refuseSpent(Http::STATUS_NOT_FOUND, $error->getMessage() . $note, 'target_unavailable'),
				default => $this->refusals->refuseSpent(Http::STATUS_BAD_REQUEST, $error->getMessage() . $note, 'invalid_request'),
			};
		}
		$this->logger->error('MCP checkout upload failed: {exception_class} (code {exception_code})', [
			'app' => 'mcp', 'exception_class' => $error::class, 'exception_code' => ExceptionDetails::code($error),
		]);
		// The copy exists by now, so the message can point at the one thing that still holds the original.
		return $this->refusals->refuseSpent(Http::STATUS_INTERNAL_SERVER_ERROR, $written ? EditingMessages::writeUnconfirmed($copy, $holds) : CheckoutMessages::uploadFailed($copy, $holds), 'write_failed');
	}
}
