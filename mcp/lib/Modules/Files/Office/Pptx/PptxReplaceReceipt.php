<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Editing\ReplaceSource;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use Throwable;

/**
 * Re-reads the written PPTX from Nextcloud after {@see \OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement}
 * and verifies that the saved package opens cleanly and carries the expected updated paragraph text.
 *
 * Never retries or rolls back: any failure or mismatch produces an honest `uncertain` receipt asking the user
 * to inspect the file in Nextcloud before trying again.
 */
final class PptxReplaceReceipt {
	/**
	 * @param ActorRoot $roots actor folder roots
	 * @param FilesAccessGuard $visibility scope and hidden-tag visibility gate
	 * @param FileReadLimit $readLimit effective file-read ceiling
	 * @param PptxDocument $pptx presentation verifier
	 */
	public function __construct(
		private ActorRoot $roots,
		private FilesAccessGuard $visibility,
		private FileReadLimit $readLimit,
		private PptxDocument $pptx,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array{inspect:array<string,mixed>,analysis:array<string,mixed>} $built fresh plan bundle
	 * @param array<string, mixed> $receipt receipt returned by ProtectedFileReplacement::replace()
	 * @return array<string, mixed> enriched receipt with honest content verification
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function verify(string $uid, array $built, array $receipt): array {
		$selected = $built['analysis']['selected'];
		$details = [
			'slide' => $selected['slide'],
			'location' => $selected['location'],
			'shape' => $selected['shape'],
			'occurrence' => $selected['occurrence'],
			'before' => $selected['before'],
			'after' => $selected['after'],
			'macros' => $built['analysis']['macros'],
		];
		$backup = (string)($receipt['backup'] ?? '');
		if (($receipt['verified'] ?? false) !== true) {
			return array_merge($receipt, $details, [
				'outcome' => 'uncertain',
				'verified' => false,
				'contentVerified' => false,
				'message' => OfficePptxMessages::writeUnconfirmed($backup, ($receipt['backupVerified'] ?? false) === true),
			]);
		}
		$confirmation = $this->confirmContent($uid, (string)$built['inspect']['path'], $selected, (string)$built['analysis']['expectedParagraph']);
		if ($confirmation !== true) {
			return array_merge($receipt, $details, [
				'outcome' => 'uncertain',
				'verified' => false,
				'contentVerified' => false,
				'message' => OfficePptxMessages::writeUnconfirmed($backup, ($receipt['backupVerified'] ?? false) === true) . (is_string($confirmation) ? ' ' . $confirmation : ''),
			]);
		}
		return array_merge($receipt, $details, [
			'outcome' => 'replaced',
			'verified' => true,
			'contentVerified' => true,
			'message' => OfficePptxMessages::replaced(),
		]);
	}

	/**
	 * @param string $uid actor UID
	 * @param string $path normalized path of the written file
	 * @param array<string, mixed> $selected targeted slide/notes match
	 * @param string $expectedParagraph exact paragraph text expected after replacement
	 * @return bool|string whether the re-read PPTX confirms the replacement, or a safe reason for failure
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	private function confirmContent(string $uid, string $path, array $selected, string $expectedParagraph): bool|string {
		try {
			$this->visibility->clearCache();
			$this->visibility->assertScopeReadable();
			$root = $this->roots->get($uid);
			$file = NodeAccess::run(fn (): File => NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibility)));
			$bytes = ReplaceSource::read($file, min($this->readLimit->maxBytes(), PptxEditLimits::MAX_ARCHIVE_BYTES));
			return $this->pptx->verifyParagraph(
				$bytes,
				(string)$selected['part'],
				$selected['location'] === 'notes',
				(int)$selected['shapeIndex'],
				(int)$selected['paragraphIndex'],
				$expectedParagraph,
			);
		} catch (PolicyUnavailable $e) {
			throw $e;
		} catch (ToolFailure $e) {
			return $e->getMessage();
		} catch (Throwable) {
			return false;
		}
	}
}
