<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ChatAttachmentInput;
use OCA\Mcp\Modules\Files\Integration\AttachmentDownload;
use OCA\Mcp\Modules\Files\Integration\ImportTransport;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use Psr\Log\LoggerInterface;

/**
 * What both attachment tools check before planning, before downloading and again once the download ended: the
 * administrator's switch and hosts, the transport profile, files.import_url together with the write operation of the
 * tool (create or edit), as the policy says now, and the shape and origin of the attachment, without any network.
 */
final class AttachmentAdmission {
	/**
	 * @param AttachmentImportSettings $settings the administrator's switch, hosts and limit
	 * @param ImportTransport $transport the server's HTTP transport profile
	 * @param GrantPolicy $policy the grants of the user, read again on every check
	 * @param AttachmentDownload $download the single download
	 * @param PolicyResolver $resolver reassembles the current policy without recording observations
	 * @param LoggerInterface $logger administrator log for refused attachment links
	 */
	public function __construct(
		private AttachmentImportSettings $settings,
		private ImportTransport $transport,
		private GrantPolicy $policy,
		private AttachmentDownload $download,
		private PolicyResolver $resolver,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed> $file the validated `file` argument
	 * @param string $userId the actor
	 * @param string $operation the write operation the tool needs with files.import_url: create or edit
	 * @return array{0: AttachmentReference, 1: int} the admitted attachment and the limit in bytes
	 * @throws ToolFailure when imports are off, a grant is missing or the attachment is refused; nothing was fetched
	 * @throws PolicyUnavailable when the grants cannot be read now
	 */
	public function admit(#[\SensitiveParameter] array $file, string $userId, string $operation): array {
		$this->recheck($userId, $operation);
		return [AttachmentReference::parse($file, $this->settings->hosts(), $this->logger), $this->settings->maxBytes()];
	}

	/**
	 * The source a protected write runs once its destination passed: the download, then the same checks again, since
	 * the policy or the administrator may have changed while the bytes arrived. A refusal closes what was fetched.
	 *
	 * @param AttachmentReference $attachment the admitted attachment
	 * @param int $limit the limit in bytes
	 * @param string $userId the actor
	 * @param string $operation the write operation the tool needs with files.import_url
	 * @return callable(): DownloadedAttachment the source, run at most once by the protected write
	 */
	public function source(AttachmentReference $attachment, int $limit, string $userId, string $operation): callable {
		return function () use ($attachment, $limit, $userId, $operation): DownloadedAttachment {
			$revision = $this->policy->operationRevision($userId);
			$this->assertRevision($userId, $revision);
			$downloaded = $this->download->fetch($attachment, $limit);
			try {
				$this->recheck($userId, $operation);
				$this->assertRevision($userId, $revision);
				if (!in_array($attachment->host(), $this->settings->hosts(), true)) {
					throw new ToolFailure(ChatAttachmentInput::refusedHost($this->logger, $attachment->host()));
				}
				$currentLimit = $this->settings->maxBytes();
				if ($downloaded->size > $currentLimit) {
					throw new ToolFailure(ImportMessages::tooLarge($currentLimit));
				}
			} catch (\Throwable $e) {
				$downloaded->close();
				throw $e;
			}
			return $downloaded;
		};
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $revision revision of the active operation snapshot
	 * @throws PolicyUnavailable when an administrator changed the policy since admission
	 */
	private function assertRevision(string $userId, string $revision): void {
		$fresh = $this->resolver->begin($userId, observe: false);
		try {
			if ($fresh->revision !== $revision) {
				throw new PolicyUnavailable('Policy changed during the operation');
			}
		} finally {
			$fresh->close();
		}
	}

	/**
	 * @param string $userId the actor
	 * @param string $operation the write operation the tool needs with files.import_url
	 * @return void
	 * @throws ToolFailure when imports are off or a grant is missing
	 * @throws PolicyUnavailable when the grants cannot be read now
	 */
	private function recheck(string $userId, string $operation): void {
		if (!$this->settings->enabled() || $this->settings->hosts() === [] || $this->transport->problems() !== []) {
			throw new ToolFailure(ImportMessages::unavailable());
		}
		if (!$this->policy->granted($userId, 'files', 'import_url') || !$this->policy->granted($userId, 'files', $operation)) {
			throw new ToolFailure(Translator::t('Saving chat attachments needs both the files.import_url and the files.%s permissions of this app.', [$operation]));
		}
	}
}
