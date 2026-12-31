<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Exporting;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Forms\Integration\{NativeResultsExport, ResultsAccess};
use OCA\Mcp\Modules\Forms\Presentation\{FormsMessages, ResultsMessages};
use OCA\Mcp\Platform\Text\VisibleText;

/** Prepares and confirms native export through the protected Files port. */
final class ExportSubmissionsFlow {
	public const TOOL = 'forms_export_submissions';
	public const FORMATS = ['csv', 'ods', 'xlsx'];

	/**
	 * @param GrantPolicy $policy Both MCP grants.
	 * @param ResultsAccess $access Native Results permission.
	 * @param NativeResultsExport $native Bounded native data and serializer.
	 * @param ResultsDestination $destination Guarded file destination.
	 * @param PlanState $state Signed plan fingerprint.
	 */
	public function __construct(private GrantPolicy $policy, private ResultsAccess $access, private NativeResultsExport $native,
		private ResultsDestination $destination, private PlanState $state) {}

	/**
	 * @param array $arguments Validated export request.
	 * @param string $uid Authenticated actor.
	 * @param bool $execute Whether the caller requested execution.
	 * @return array Inert plan, confirmation request or Files receipt.
	 */
	public function run(array $arguments, string $uid, bool $execute): array {
		try {
			return $this->policy->within($uid, function () use ($arguments, $uid, $execute): array {
				if (!$this->policy->granted($uid, 'forms', 'results') || !$this->policy->granted($uid, 'files', 'create')
					|| !in_array($arguments['format'], self::FORMATS, true)) {
					throw new ToolFailure(FormsMessages::notFound());
				}
				if ($execute) {
					if (($arguments['confirm'] ?? false) !== true) {
						throw new ToolFailure(FormsMessages::notFound());
					}
					PlanState::require($arguments);
				}
				[$plan, $dest, $context] = $this->prepare($arguments, $uid);
				if (!$execute) {
					return $plan;
				}
				if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
					throw new PlanChanged($plan);
				}
				$shared = ($arguments['confirm_shared'] ?? false) === true;
				if ($dest['needsConfirmation'] && !$shared) {
					return ToolResult::json(['requiresConfirmation' => true, 'plan' => $plan, 'message' => ResultsMessages::exportShared()]);
				}
				$bytes = $this->native->render($context, $arguments['format']);
				[$current, $currentDest] = $this->prepare($arguments, $uid);
				if (!PlanState::matches($current[PlanState::ARGUMENT], $arguments)) {
					throw new PlanChanged($current);
				}
				return ToolResult::json($this->destination->create($uid, $currentDest, $bytes, $shared)
					+ ['formId' => $arguments['form_id'], 'format' => $arguments['format'], 'submissionCount' => $current['submissionCount']]);
			});
		} catch (ToolFailure|PolicyUnavailable|PlanChanged|ArgumentValidationException $error) {
			throw $error;
		} catch (\Throwable $error) {
			throw new ToolFailure(FormsMessages::unavailable(), 0, $error);
		}
	}

	/**
	 * @param array $arguments Validated request.
	 * @param string $uid Authenticated actor.
	 * @return array{array,array,array} Public plan, private destination and admitted native context.
	 */
	private function prepare(array $arguments, string $uid): array {
		$id = $arguments['form_id'];
		$format = $arguments['format'];
		$context = $this->access->full($uid, $id);
		$name = $arguments['name'] ?? "forms-$id.$format";
		if (strpbrk($name, "/\\") !== false || strlen($name) <= strlen($format) + 1
			|| !str_ends_with(strtolower($name), '.' . $format)) {
			throw new ArgumentValidationException('Invalid argument: name', 'name', ResultsMessages::exportName());
		}
		$dest = $this->destination->inspect($uid, $arguments['folder'], $name);
		$snapshot = $this->native->snapshot($id, $uid);
		$plan = ['action' => self::TOOL, 'formId' => $id, 'format' => $format,
			'path' => VisibleText::markControls($dest['path']), 'submissionCount' => $snapshot['count'],
			'access' => $dest['access'], 'audience' => $dest['audience'], 'shared' => $dest['needsConfirmation'],
			'notice' => ResultsMessages::exportNotice()];
		$plan[PlanState::ARGUMENT] = $this->state->of(self::TOOL, $uid,
			[$plan, base64_encode($dest['path']), $dest['folderId'], $dest['audienceDigest'], $context['version'], $snapshot['digest']]);
		return [$plan, $dest, $context];
	}
}
