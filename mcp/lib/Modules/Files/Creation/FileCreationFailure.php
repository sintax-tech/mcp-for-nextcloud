<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use Throwable;

/**
 * Creation left a file whose content write or receipt failed. It is never deleted and the write is never repeated;
 * the message distinguishes incomplete content from a completed write whose current state could not be confirmed.
 */
final class FileCreationFailure extends PartialWriteFailure {
	/**
	 * @param string $message the reason, when there is one, and the file left, written for the user
	 * @param string|null $path the path of the file left as the actor sees it, null when it is not known
	 * @param int|null $fileId the id of the file left, null when it could not be read
	 * @param Throwable|null $previous Cause of the write or receipt failure, retaining its HTTP meaning.
	 */
	public function __construct(
		string $message,
		public readonly ?string $path = null,
		public readonly ?int $fileId = null,
		?Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}
