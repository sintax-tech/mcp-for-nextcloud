<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/**
 * Binds the confirmation of a replacement to the bytes its plan was made over: the plan_state signs the SHA-256 of the
 * original with its path, id and ETag and with the new content, so a write in the same second, which keeps the ETag,
 * is still a different original. Its first half signs only the request, which is told apart before anything is copied.
 */
final class PlannedOriginal {
	/** @param PlanState $states the signature of plans */
	public function __construct(private PlanState $states) {
	}

	/**
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated caller
	 * @param array{path: string, fileId: int, etag: string} $file the original
	 * @param list<string> $content the texts or bytes the call sends
	 * @param string $sha256 SHA-256 of the original
	 * @return string the plan_state
	 */
	public function state(string $tool, string $userId, array $file, #[\SensitiveParameter] array $content, string $sha256): string {
		$request = $this->request($tool, $userId, $file, $content);
		return $request . $this->states->of($tool, $userId, ['request' => $request, 'original' => $sha256]);
	}

	/**
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated caller
	 * @param array{path: string, fileId: int, etag: string} $file the original as found now, its bytes not read
	 * @param list<string> $content the texts or bytes the call sends
	 * @param string $given plan_state of the confirmed call
	 * @return void
	 * @throws ToolFailure a conflict, when the plan was made for another file, version or content
	 */
	public function assertRequest(string $tool, string $userId, array $file, #[\SensitiveParameter] array $content, string $given): void {
		self::assertSame(substr($given, 0, 64), $this->request($tool, $userId, $file, $content));
	}

	/**
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated caller
	 * @param array{path: string, fileId: int, etag: string} $file the original
	 * @param list<string> $content the texts or bytes the call sends
	 * @return string signature of the request alone
	 */
	private function request(string $tool, string $userId, array $file, #[\SensitiveParameter] array $content): string {
		return $this->states->of($tool, $userId, ['path' => $file['path'], 'fileId' => $file['fileId'], 'etag' => $file['etag'],
			'content' => array_map(static fn (string $part): string => hash('sha256', $part), $content)]);
	}

	/**
	 * @param string|null $given plan_state of the confirmed call; null when the call carries none
	 * @param string $current {@see self::state()} of what the call found
	 * @return void
	 * @throws ToolFailure a conflict, when it is not the state of the plan
	 */
	public static function assertSame(?string $given, string $current): void {
		if ($given !== null && !hash_equals($current, $given)) {
			throw new ToolFailure(CommonMessages::conflict());
		}
	}
}
