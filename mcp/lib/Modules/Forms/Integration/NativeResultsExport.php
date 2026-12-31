<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Db\Answer;
use OCA\Forms\Service\SubmissionService;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\{ResultsBudget, ResultsMessages};
use OCA\Mcp\Modules\Forms\ResultFileAccess;
use Psr\Container\ContainerInterface;

/** Inspects a bounded native dataset and renders native bytes without invoking the Forms file writer. */
final class NativeResultsExport {
	public const MAX_SUBMISSIONS = 250;
	public const MAX_BYTES = 2097152;
	private const MAX_CELLS = 16000;

	/**
	 * @param ContainerInterface $container Lazy native service resolution.
	 * @param SubmissionReads $reads Native bounded submission and answer reads.
	 * @param ResultsSchema $schema Active schema.
	 * @param ResultFileAccess $files Independent authorization for native attachment references.
	 */
	public function __construct(private ContainerInterface $container, private SubmissionReads $reads,
		private ResultsSchema $schema, private ResultFileAccess $files) {}

	/**
	 * @param int $id Form admitted with full native results.
	 * @param string $uid Authenticated actor.
	 * @return array{count:int,digest:string} Count and private content fingerprint.
	 */
	public function snapshot(int $id, string $uid): array {
		$rows = $this->reads->allPage($id, self::MAX_SUBMISSIONS + 1, 0);
		if (count($rows) > self::MAX_SUBMISSIONS) {
			throw new ToolFailure(ResultsMessages::exportBudget());
		}
		$schema = $this->schema->active($id);
		$columns = 4;
		foreach ($schema as $question) {
			// Grid cells may expand into separate export columns for row and column combinations.
			$options = count($question['options']);
			$columns += $question['type'] === 'grid' ? max(1, $options * $options) : max(1, $options);
		}
		if ($columns * (count($rows) + 2) > self::MAX_CELLS) {
			throw new ToolFailure(ResultsMessages::exportBudget());
		}
		$hash = hash_init('sha256');
		hash_update($hash, serialize([$rows, $schema]));
		$size = strlen(serialize($schema));
		if ($size > self::MAX_BYTES) {
			throw new ToolFailure(ResultsMessages::exportBudget());
		}
		$references = [];
		foreach ($rows as $row) {
			$answers = $this->reads->answers($row['id']);
			if (count($answers) > ResultsBudget::ANSWERS) {
				throw new ToolFailure(ResultsMessages::exportBudget());
			}
			$values = [];
			foreach ($answers as $answer) {
				if (!$answer instanceof Answer || (int)$answer->getSubmissionId() !== $row['id']) {
					throw new ToolFailure(ResultsMessages::structure());
				}
				$data = $answer->read();
				if (isset($schema[$data['questionId']])) {
					$values[$data['id']] = $data;
					$size += strlen($data['text']);
					if ($size > self::MAX_BYTES) {
						throw new ToolFailure(ResultsMessages::exportBudget());
					}
					if ($schema[$data['questionId']]['type'] === 'file' || $data['fileId'] !== null) {
						$references[(int)$data['fileId']] = true;
					}
				}
			}
			ksort($values, SORT_NUMERIC);
			hash_update($hash, serialize($values));
		}
		if ($references !== [] && !$this->files->begin($uid)) {
			throw new ToolFailure(ResultsMessages::exportAttachmentUnavailable());
		}
		foreach ($references as $fileId => $_) {
			if ($this->files->resolve($uid, $fileId) === null) {
				throw new ToolFailure(ResultsMessages::exportAttachmentUnavailable());
			}
		}
		return ['count' => count($rows), 'digest' => hash_final($hash)];
	}

	/**
	 * @param array $context Freshly admitted native results access.
	 * @param string $format Validated native format.
	 * @return string Native spreadsheet or CSV bytes.
	 */
	public function render(array $context, string $format): string {
		$bytes = $this->container->get(SubmissionService::class)->getSubmissionsData($context['form'], $format);
		if ($bytes === '') {
			throw new ToolFailure(ResultsMessages::exportEmpty());
		}
		if (strlen($bytes) > self::MAX_BYTES) {
			throw new ToolFailure(ResultsMessages::exportBudget());
		}
		return $bytes;
	}
}
