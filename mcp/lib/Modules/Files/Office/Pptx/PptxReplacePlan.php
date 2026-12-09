<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Editing\ReplaceSource;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;

/**
 * Builds the read-only confirmation plan (or occurrence disambiguation plan) for `files_office_pptx_replace`.
 *
 * Enforces {@see OfficeEditAccess} before any node lookup or content read, then inspects the file through
 * {@see ProtectedFileReplacement} so scope, exclusion tags, backup path, ETag, file-type policy, updateability
 * and shared-write guards apply identically to every other Files write.
 */
final class PptxReplacePlan {
	/** Public tool name bound into {@see PlanState}. */
	public const TOOL = 'files_office_pptx_replace';

	/**
	 * @param OfficeEditAccess $access files.edit check in addition to the registry’s files.office_edit requirement
	 * @param ProtectedFileReplacement $replacement Files inspect/replace boundary
	 * @param ActorRoot $roots actor folder roots
	 * @param FilesAccessGuard $visibility scope and hidden-tag visibility gate
	 * @param FileReadLimit $readLimit effective file-read ceiling
	 * @param PptxDocument $pptx OOXML presentation scanner and rewriter
	 * @param PlanState $states signed plan-state fingerprint
	 */
	public function __construct(
		private OfficeEditAccess $access,
		private ProtectedFileReplacement $replacement,
		private ActorRoot $roots,
		private FilesAccessGuard $visibility,
		private FileReadLimit $readLimit,
		private PptxDocument $pptx,
		private PlanState $states,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array{ambiguous:bool,plan:array<string,mixed>,inspect:array<string,mixed>,analysis:array<string,mixed>}
	 * @throws ToolFailure when grants, access, file type, ETag, limits or presentation structure refuse the edit
	 */
	public function build(string $uid, array $arguments): array {
		$this->access->assertGranted($uid);
		$path = (string)$arguments['path'];
		$find = (string)$arguments['find'];
		$replace = (string)$arguments['replace'];
		$slide = isset($arguments['slide']) ? (int)$arguments['slide'] : null;
		$occurrence = isset($arguments['occurrence']) ? (int)$arguments['occurrence'] : null;
		$notes = ($arguments['notes'] ?? false) === true;
		$etag = isset($arguments['etag']) && is_string($arguments['etag']) && $arguments['etag'] !== '' ? $arguments['etag'] : null;

		$inspect = $this->replacement->inspect($uid, $path, $etag);
		if (!PptxDocument::isSupportedName($inspect['path'])) {
			throw new ToolFailure(OfficePptxMessages::notPptx());
		}
		$maxBytes = min($this->readLimit->maxBytes(), PptxEditLimits::MAX_ARCHIVE_BYTES);
		$raw = $this->readBytes($uid, $inspect['path'], (int)$inspect['replaces']['fileId'], (string)$inspect['replaces']['etag'], $maxBytes);
		$analysis = $this->pptx->prepare($raw, $find, $replace, $slide, $occurrence, $notes, $maxBytes);
		$alternate = $analysis['ambiguous']
			? array_filter(array_column($analysis['matches'], 'variant')) !== []
			: $analysis['selected']['variant'] !== null;
		$warnings = self::warnings($inspect, (bool)$analysis['macros'], $alternate, $analysis['ambiguous']);

		if ($analysis['ambiguous']) {
			$plan = $this->ambiguousPlan($inspect, $analysis, $warnings);
			return ['ambiguous' => true, 'plan' => $plan, 'inspect' => $inspect, 'analysis' => $analysis];
		}
		$plan = $this->singlePlan($uid, $inspect, $analysis, $find, $slide, $notes, $warnings);
		return ['ambiguous' => false, 'plan' => $plan, 'inspect' => $inspect, 'analysis' => $analysis];
	}

	/**
	 * Reads the inspected file's raw bytes after verifying fileId and ETag still match what inspect() returned.
	 *
	 * @param string $uid actor UID
	 * @param string $path normalized path
	 * @param int $fileId inspected file ID
	 * @param string $etag inspected ETag
	 * @param int $maxBytes effective read ceiling
	 * @return string raw file bytes
	 */
	private function readBytes(string $uid, string $path, int $fileId, string $etag, int $maxBytes): string {
		$root = $this->roots->get($uid);
		$file = NodeAccess::run(fn (): File => NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibility)));
		if ((int)$file->getId() !== $fileId || (string)$file->getEtag() !== $etag) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		return ReplaceSource::read($file, $maxBytes);
	}

	/**
	 * @param array<string, mixed> $inspect result of {@see ProtectedFileReplacement::inspect()}
	 * @param array<string, mixed> $analysis ambiguous analysis from {@see PptxDocument::prepare()}
	 * @param list<array<string, mixed>> $warnings accumulated plan warnings
	 * @return array<string, mixed> read-only disambiguation plan
	 */
	private function ambiguousPlan(array $inspect, array $analysis, array $warnings): array {
		$occurrences = [];
		foreach ($analysis['matches'] as $match) {
			$occurrences[] = [
				'occurrence' => $match['occurrence'],
				'slide' => $match['slide'],
				'location' => $match['location'],
				'shape' => $match['shape'],
				'context' => $match['context_before'],
				'variant' => $match['variant'],
			];
		}
		return [
			'action' => self::TOOL,
			'path' => $inspect['path'],
			'etag' => $inspect['replaces']['etag'],
			'ambiguous' => true,
			'total_occurrences' => count($occurrences),
			'occurrences' => $occurrences,
			'macros' => $analysis['macros'],
			'backup' => $inspect['backup'],
			'access' => $inspect['access'],
			'shared' => $inspect['shared'],
			'requiresSharedConfirmation' => $inspect['requiresSharedConfirmation'],
			'recoverable' => $inspect['recoverable'],
			'consequence' => $inspect['backupNote'],
			'message' => OfficePptxMessages::chooseOccurrence(count($occurrences)),
		] + ($warnings === [] ? [] : ['warnings' => $warnings]);
	}

	/**
	 * @param string $uid actor UID
	 * @param array<string, mixed> $inspect result of {@see ProtectedFileReplacement::inspect()}
	 * @param array<string, mixed> $analysis concrete analysis from {@see PptxDocument::prepare()}
	 * @param string $find search passage
	 * @param int|null $slide optional slide filter
	 * @param bool $notes whether notes were searched
	 * @param list<array<string, mixed>> $warnings accumulated plan warnings
	 * @return array<string, mixed> signed confirmation plan
	 */
	private function singlePlan(
		string $uid,
		array $inspect,
		array $analysis,
		string $find,
		?int $slide,
		bool $notes,
		array $warnings,
	): array {
		$selected = $analysis['selected'];
		$sizeAfter = strlen((string)$analysis['bytes']);
		$shown = [
			'fileId' => $inspect['replaces']['fileId'],
			'path' => $inspect['path'],
			'etag' => $inspect['replaces']['etag'],
			'find' => $find,
			'replace' => $selected['after'],
			'slide' => $slide,
			'occurrence' => $selected['occurrence'],
			'notes' => $notes,
			'part' => $selected['part'],
			'shape' => $selected['shape'],
			'context_before' => $selected['context_before'],
			'context_after' => $selected['context_after'],
			'macros' => $analysis['macros'],
			'size_before' => $inspect['replaces']['size'],
			'size_after' => $sizeAfter,
		];
		if ($selected['variant'] !== null) {
			$shown['variant'] = $selected['variant'];
		}
		return [
			'action' => self::TOOL,
			'path' => $inspect['path'],
			'etag' => $inspect['replaces']['etag'],
			'ambiguous' => false,
			'slide' => $selected['slide'],
			'location' => $selected['location'],
			'shape' => $selected['shape'],
			'occurrence' => $selected['occurrence'],
			'total_occurrences' => $analysis['total'],
			'before' => $selected['before'],
			'after' => $selected['after'],
			'context_before' => $selected['context_before'],
			'context_after' => $selected['context_after'],
			'size' => ['before' => $inspect['replaces']['size'], 'after' => $sizeAfter],
			'macros' => $analysis['macros'],
			'backup' => $inspect['backup'],
			'access' => $inspect['access'],
			'shared' => $inspect['shared'],
			'requiresSharedConfirmation' => $inspect['requiresSharedConfirmation'],
			'recoverable' => $inspect['recoverable'],
			'consequence' => $inspect['backupNote'],
			'message' => OfficePptxMessages::planReplace(),
			PlanState::ARGUMENT => $this->states->of(self::TOOL, $uid, $shown),
		] + ($warnings === [] ? [] : ['warnings' => $warnings]);
	}

	/**
	 * @param array<string, mixed> $inspect inspect result
	 * @param bool $macros whether the presentation carries macros
	 * @param bool $alternate whether a match is in compatibility markup
	 * @param bool $ambiguous whether the plan lists multiple matches
	 * @return list<array<string, mixed>>
	 */
	private static function warnings(array $inspect, bool $macros, bool $alternate, bool $ambiguous): array {
		$warnings = is_array($inspect['warnings'] ?? null) ? array_values($inspect['warnings']) : [];
		if ($macros) {
			$warnings[] = ['code' => 'macros_preserved', 'message' => OfficePptxMessages::macrosPreserved()];
		}
		if ($alternate) {
			$warnings[] = ['code' => 'alternate_shape', 'message' => OfficePptxMessages::alternateShapeWarning($ambiguous)];
		}
		return $warnings;
	}
}
