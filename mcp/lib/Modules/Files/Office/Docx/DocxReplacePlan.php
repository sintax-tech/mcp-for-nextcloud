<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Reading\ReadableFile;
use OCA\Mcp\Modules\Files\Editing\ReplaceSource;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Platform\FileAccess\FileReplacement;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
/** Builds the DOCX candidate only after protected Files inspection; binds the plan to its exact bytes and choice. */
final class DocxReplacePlan {
	public const TOOL = 'files_office_docx_replace';
	/** @param OfficeEditAccess $access grants @param FileReplacement $files protected writes @param FilesCallContext $context actor view @param ReadableFile $readable scoped resolver @param FileReadLimit $limits read ceiling @param DocxReplacement $editor Word codec @param PlanState $states signed plans */
	public function __construct(private OfficeEditAccess $access, private FileReplacement $files, private FilesCallContext $context, private ReadableFile $readable, private FileReadLimit $limits, private DocxReplacement $editor, private PlanState $states) {}
	/** @param string $uid actor @param array<string,mixed> $args arguments @return array<string,mixed> signed plan and candidate */
	public function build(string $uid, array $args): array {
		$this->access->assertGranted($uid);
		$path = PathGuard::normalize($args['path']);
		$inspection = $this->files->inspect($uid, $path, $args['etag'] ?? null);
		return $this->context->run($uid, function (Folder $root) use ($uid, $args, $path, $inspection): array {
			$file = $this->readable->get($root, $path);
			NodeAccess::checkEtag($file, $inspection['replaces']['etag']);
			if ((int)$file->getId() !== $inspection['replaces']['fileId']) { throw new ToolFailure(CommonMessages::notFound()); }
			$raw = ReplaceSource::read($file, min($this->limits->maxBytes(), DocxPreflight::MAX_STORED_BYTES));
			$built = $this->editor->build($raw, $args['find'], $args['replace'], $args['occurrence'] ?? null);
			$bytes = $built['bytes']; unset($built['bytes']);
			$plan = ['action' => self::TOOL] + $inspection + $built;
			$plan['plan_state'] = $this->states->of(self::TOOL, $uid, $plan + ['source_hash' => hash('sha256', $raw), 'candidate_hash' => $bytes === null ? null : hash('sha256', $bytes)]);
			return ['plan' => $plan, 'bytes' => $bytes];
		});
	}
	/** @param array<string,mixed> $args arguments @param string $uid actor @return array<string,mixed> preview */
	public function plan(array $args, string $uid): array { return $this->build($uid, $args)['plan']; }
}
