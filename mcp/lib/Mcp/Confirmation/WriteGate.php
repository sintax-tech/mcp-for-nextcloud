<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\PreviewsWrites;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolPresentation;

/**
 * The one place where "this tool changes something" is decided.
 *
 * The registry publishes an optional confirmation argument on every write. A write
 * without confirmation returns the plan unless an administrator's policy covers it.
 *
 * `confirm` is deliberately never required and never `const: true`: a call without it is the preview,
 * which is the state every write starts from. A module may implement {@see PreviewsWrites} to answer
 * with a plan of its own; without it the caller gets the generic plan, which still says what the tool
 * is and which arguments it was called with.
 */
final class WriteGate {
	/** Explicit confirmation argument accepted by every writing tool. */
	public const CONFIRM = 'confirm';
	private const WAIVER_NOTICE = 'An administrator policy may waive confirmation for this operation. Pass confirm: false to request a plan.';
	/** The one operation that does not change anything. */
	private const READ_OPERATION = 'read';

	/**
	 * @param ConfirmationPolicies $policies configured rules and live membership
	 * @param PrivateCreationBoundary $files private parent admission in Files
	 * @param ConfirmationAudit $audit audit sink before the effect
	 */
	public function __construct(
		private ConfirmationPolicies $policies,
		private PrivateCreationBoundary $files,
		private ConfirmationAudit $audit,
	) {
	}

	/**
	 * Runs a planned write once only when a live policy covers its exact destination.
	 *
	 * @param string $operation validated tool name
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $actor authenticated account
	 * @param callable(): array<string,mixed> $preview existing tool plan
	 * @param callable(): array<string,mixed> $effect existing tool invocation
	 * @return ?array<string,mixed> receipt or null to follow the normal planning path
	 */
	public function waive(string $operation, array $arguments, string $actor, callable $preview, callable $effect): ?array {
		if (!in_array($operation, ConfirmationPolicy::OPERATIONS, true) || isset($arguments[self::CONFIRM])
			|| ($arguments['confirm_shared'] ?? false) === true) {
			return null;
		}
		$notification = $operation === 'notifications_send';
		$target = $notification ? $actor : PathGuard::normalize($arguments['path']);
		$bytes = $operation === 'files_create' ? strlen($arguments['content']) : 0;
		try {
			$matches = array_filter($this->policies->all(), fn (?ConfirmationPolicy $policy): bool =>
				$policy?->operation === $operation && ($notification || $policy->covers($target, $bytes))
				&& $this->policies->includes($policy, $actor));
		} catch (\Throwable) {
			return null;
		}
		if ($matches === []) {
			return null;
		}
		$plan = $preview();
		if (($plan['isError'] ?? false) || ($plan['requiresSharedConfirmation'] ?? false) || ($plan['shared'] ?? []) !== []
			|| ($plan[$notification ? 'recipient' : 'path'] ?? null) !== $target) {
			return null;
		}
		$apply = function () use ($matches, $effect, $operation, $target, $actor): ?array {
			foreach ($matches as $id => $policy) {
				try {
					if ($this->policies->find($id) != $policy || !$this->policies->includes($policy, $actor)) {
						continue;
					}
					$this->audit->record($actor, $operation, $target, $id);
				} catch (\Throwable) {
					return null;
				}
				try {
					return WaivedWriteReceipt::add($effect(), $id);
				} catch (PartialWriteFailure $failure) {
					return WaivedWriteReceipt::failed($failure, $id);
				}
			}
			return null;
		};
		return $notification ? $apply() : $this->files->run($actor, $target, $apply);
	}

	/**
	 * @param array{operation?:string} $definition tool definition
	 * @return bool whether this tool may change data
	 */
	public static function isWrite(array $definition): bool {
		return ($definition['operation'] ?? self::READ_OPERATION) !== self::READ_OPERATION;
	}

	/**
	 * The `confirm` property every writing tool is published with.
	 *
	 * @return array{type: string, description: string}
	 */
	public static function confirmProperty(): array {
		return ['type' => 'boolean', 'description' => CommonMessages::confirmParameter()];
	}

	/**
	 * Publishes a definition: a write always carries `confirm`, and never demands it.
	 *
	 * @param array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} $definition
	 * @return array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} the definition as the client sees it
	 */
	public static function publish(array $definition): array {
		if (!self::isWrite($definition)) {
			return $definition;
		}
		$schema = $definition['inputSchema'];
		$properties = (array)($schema['properties'] ?? []);
		// The property is set, never merged: one wording for every module is what tells the model the rule once.
		$properties[self::CONFIRM] = self::confirmProperty();
		if (in_array($definition['name'], ConfirmationPolicy::OPERATIONS, true)) {
			$notice = Translator::t('An administrator policy may waive confirmation for this operation. Pass confirm: false to request a plan.');
			$definition['description'] .= ' ' . self::WAIVER_NOTICE;
			$properties[self::CONFIRM]['description'] = Translator::t('Send true only after the user approves the plan.') . ' ' . $notice;
		}
		$schema['properties'] = $properties === [] ? new \stdClass() : $properties;
		if (isset($schema['required'])) {
			$required = array_values(array_diff((array)$schema['required'], [self::CONFIRM]));
			if ($required === []) {
				unset($schema['required']);
			} else {
				$schema['required'] = $required;
			}
		}
		$definition['inputSchema'] = $schema;
		return $definition;
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @return bool whether the caller confirmed the write
	 */
	public static function confirmed(array $arguments): bool {
		return ($arguments[self::CONFIRM] ?? false) === true;
	}

	/**
	 * The plan a call without `confirm: true` answers with.
	 *
	 * The envelope is written here, so a module's own plan cannot answer without saying that nothing
	 * was changed; `+` keeps the module's keys, `requiresConfirmation` first so it is never the one lost.
	 *
	 * @param ToolModule $module module that serves the tool
	 * @param array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} $definition
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user
	 * @return array<string, mixed> the structured content of a non-error result
	 */
	public static function plan(ToolModule $module, array $definition, array $arguments, string $userId): array {
		$plan = $module instanceof PreviewsWrites
			? $module->preview($definition['name'], $arguments, $userId)
			: self::generic($definition, $arguments);
		return self::envelope($definition, $plan);
	}

	/**
	 * The envelope of every plan, the one a call without `confirm` gets and the one a confirmed call whose state
	 * changed gets ({@see PlanChanged}): `requiresConfirmation` first and always true, whatever the module put there.
	 *
	 * @param array{name:string} $definition tool definition
	 * @param array<string, mixed> $plan the module's plan
	 * @return array<string, mixed> the structured content of a non-error result
	 */
	public static function envelope(array $definition, array $plan): array {
		return [
			'requiresConfirmation' => true,
			'tool' => $definition['name'],
			'title' => ToolPresentation::title($definition['name']),
		] + $plan;
	}

	/**
	 * The plan of a module that does not describe its own writes: the tool, its arguments and the
	 * instruction to show them to the user. Enough for the model to ask; the confirmed call then runs.
	 *
	 * @param array{name:string} $definition
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 */
	private static function generic(array $definition, array $arguments): array {
		unset($arguments[self::CONFIRM]);
		return [
			'action' => $definition['name'],
			'arguments' => $arguments,
			'message' => CommonMessages::planNothingChanged(),
		];
	}
}
