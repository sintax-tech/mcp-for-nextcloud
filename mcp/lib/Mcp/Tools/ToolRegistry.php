<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use InvalidArgumentException;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanRenderer;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Confirmation\{WriteCardResult, WriteReceiptLinks};
use OCA\Mcp\Mcp\Guide\ToolGuide;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Mcp\Tools\Validation\ChatAttachmentInput;

/**
 * Single policy point for tools/list and tools/call: grant and app availability are re-read on every
 * request, and no tool that changes something runs without `confirm: true`.
 *
 * The two decisions are here and not in the modules on purpose. A module that forgets the check cannot
 * write anything by accident, and a new module is gated by writing `operation: 'create'` and nothing else.
 */
class ToolRegistry {
	private ?ToolGuide $guide = null;
	private ToolAccess $access;
	/**
	 * @param list<ToolModule> $modules explicit module list, in tools/list order
	 * @param GuestRestrictions|null $guests the apps Guests allows a guest; null only in tests without Guests
	 * @param CapabilityRegistry|null $capabilities installation and client capabilities; null only in tests
	 * @param WriteReceiptLinks|null $receiptLinks optional native targets for chat receipts
	 */
	public function __construct(
		private array $modules,
		private GrantPolicy $policy,
		private IAppManager $appManager,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private ?GuestRestrictions $guests = null,
		?CapabilityRegistry $capabilities = null, private ?WriteReceiptLinks $receiptLinks = null,
	) {
		$this->access = new ToolAccess($policy, $appManager, $userManager, $guests, $capabilities ?? new CapabilityRegistry([], $logger));
	}

	/**
	 * Every tool carries the display metadata clients show instead of the technical name:
	 * `title` (Tool.title) and `annotations` derived from the tool's grant operation.
	 *
	 * A writing tool is published with the `confirm` argument {@see WriteGate} adds, so the model reads the
	 * rule in the schema of every write it may call; a read tool is published exactly as the module wrote it.
	 *
	 * The guide is the first tool of the list: it is how the model finds out about the others, so a client
	 * that only shows the beginning of the list still shows it.
	 *
	 * @param string $userId authenticated user
	 * @param bool $chatApps whether to publish chat view metadata and app-only tools
	 * @return list<array{name:string, title:string, description:string, inputSchema:array<string, mixed>, annotations:array<string, bool|string>, _meta?:array<string, mixed>}> tools the user may call now
	 */
	public function list(string $userId, bool $chatApps = false): array {
		$definitions = $this->definitions($userId, $chatApps);
		array_unshift($definitions, $this->present($this->guide()->definition(), $chatApps));
		// Grant modules and operations are internal to the server and its guide.
		$fields = array_fill_keys(['name', 'title', 'description', 'inputSchema', 'annotations', '_meta'], true);
		return array_map(static fn (array $definition): array => array_intersect_key($definition, $fields), $definitions);
	}

	/**
	 * The same tools tools/list answers, with the fields the guide needs to explain them: the grant module
	 * and operation, the app the tool needs, the title and the annotations.
	 *
	 * Reading the processed definitions rather than the raw ones is what keeps the guide honest: whatever
	 * the registry did to a schema before answering tools/list is what the guide describes.
	 *
	 * @param string $userId authenticated user
	 * @param bool $chatApps whether to include app-only tools and their view metadata
	 * @return list<array<string, mixed>> one entry per tool the user may call now, guide excluded; a tool whose grant
	 *     is unknown (GrantUnknown) is left out
	 * @throws PolicyUnavailable when the policy or a role cannot be read
	 */
	public function definitions(string $userId, bool $chatApps = false): array {
		$tools = [];
		foreach ($this->modules as $module) {
			if (!self::permits($module, $userId)) {
				continue;
			}
			foreach (ToolUi::definitions($module) as $definition) {
				if (!ToolUi::available($definition, $chatApps)) {
					continue;
				}
				try {
					$allowed = $this->access->allowed($definition, $userId);
				} catch (GrantUnknown) {
					// Fail-closed for this tool only: a group in needs_confirm never empties the whole list. Calling
					// it still answers 503; a failed read of the policy still fails the whole listing.
					continue;
				}
				if ($allowed) {
					$tools[] = $this->present($definition, $chatApps);
				}
			}
		}
		return $tools;
	}

	/**
	 * A write without `confirm: true` answers with its plan and never reaches the module; with it, the module
	 * runs and every guard it holds — ACL, ETag, ownership, {@see PlanState} — is checked again at that moment. A
	 * module that finds a state other than the one its plan showed throws {@see PlanChanged} and the answer is the
	 * new plan, in the same envelope.
	 *
	 * @param string $name tool name
	 * @param array<string, mixed> $arguments raw arguments from tools/call
	 * @param string $userId authenticated user
	 * @param bool $chatApps whether a view may accompany the result
	 * @param bool $compactChatApps whether the client explicitly negotiated Apps and accepts compact cards
	 * @return array{content: list<array{type:string, text:string}>, structuredContent?: array<string, mixed>, isError?: bool} MCP tool result
	 * @throws InvalidArgumentException for unknown, hidden or invalid calls (JSON-RPC -32602)
	 * @throws PolicyUnavailable when the grant or the role cannot be resolved now (the endpoint answers 503)
	 */
	public function call(string $name, #[\SensitiveParameter] array $arguments, string $userId, bool $chatApps = false, bool $compactChatApps = false): array {
		if ($name === ToolGuide::TOOL) {
			return $this->describe(
				ArgumentValidator::validate($this->guide()->definition()['inputSchema'], $arguments),
				$userId,
				$chatApps,
			);
		}
		foreach ($this->modules as $module) {
			foreach (ToolUi::definitions($module) as $definition) {
				if ($definition['name'] !== $name) {
					continue;
				}
				// A restricted module records every attempt with its outcome, the refused ones included. A failing audit
				// is logged without the arguments and reported as false: the caller decides what that costs.
				$audit = function (string $outcome) use ($module, $name, $userId, &$arguments): bool {
					if (!$module instanceof RestrictedModule) {
						return true;
					}
					try {
						$module->audit($name, $userId, $outcome, $arguments);
						return true;
					} catch (\Throwable $e) {
						try {
							$this->logger->error('MCP audit failed: {tool}, {outcome}: {exception_class} (code {exception_code})', ['app' => 'mcp', 'tool' => $name, 'outcome' => $outcome, 'exception_class' => $e::class, 'exception_code' => ExceptionDetails::code($e)]);
						} catch (\Throwable) {
							// Even the contingency logger can fail; preserve the original outcome.
						}
						return false;
					}
				};
				if (!ToolUi::available($definition, $chatApps) || !self::permits($module, $userId) || !$this->access->allowed($definition, $userId)) {
					$audit(RestrictedModule::DENIED);
					break 2;
				}
				// An argument with its own grant is admitted by its presence, before its content is validated.
				if (($refusal = ArgumentGrants::refusal($this->policy, $definition, $arguments, $userId)) !== null) {
					$audit(RestrictedModule::DENIED);
					return ToolResult::error($refusal);
				}
				$published = WriteGate::publish($definition);
				try {
					$arguments = ArgumentValidator::validate($published['inputSchema'], $arguments);
				} catch (InvalidArgumentException $e) {
					$audit(RestrictedModule::INVALID);
					throw ChatAttachmentInput::explain($e, $definition, $arguments, $this->logger);
				}
				try {
					if (WriteGate::isWrite($definition) && !WriteGate::confirmed($arguments)) {
						$plan = WriteGate::plan($module, $definition, $arguments, $userId);
						return PlanRenderer::result($module, $name, $plan, $chatApps, $compactChatApps);
					}
					$result = $module->call($name, $arguments, $userId);
				} catch (InvalidArgumentException $e) {
					$audit(RestrictedModule::INVALID);
					throw $e;
				} catch (PlanChanged $e) {
					// Nothing was written: the person approved another state, so the answer is the new plan to approve.
					$plan = WriteGate::envelope($definition, $e->plan);
					return PlanRenderer::result($module, $name, $plan, $chatApps, $compactChatApps);
				} catch (ToolFailure $e) {
					$audit(RestrictedModule::READ_ERROR);
					return ToolResult::error($e->getMessage());
				} catch (LockedException $e) {
					// A locked file is an expected refusal, never a server error, even from a module that did not map it.
					$audit(RestrictedModule::READ_ERROR);
					return ToolResult::error(NodeAccess::lockFailure($e)->getMessage());
				} catch (PolicyUnavailable $e) {
					// A grant re-checked inside the tool (a share type, a linked module) that cannot be resolved now:
					// the whole request answers 503, never a tool error that reads as a refusal.
					$audit(RestrictedModule::READ_ERROR);
					throw $e;
				} catch (\Throwable $e) {
					$this->logger->error('MCP tool failed: {tool}: {exception_detail}', ['app' => 'mcp', 'tool' => $name, 'exception_class' => $e::class, 'exception_detail' => self::loggable($e)]);
					$audit(RestrictedModule::READ_ERROR);
					return ToolResult::error(Translator::t('Unexpected error while accessing Nextcloud.'));
				}
				// A read that could not be audited hands no data out.
				if (!$audit(RestrictedModule::SUCCESS)) {
					return ToolResult::error(Translator::t('Unexpected error while accessing Nextcloud.'));
				}
				$result = $chatApps && WriteGate::isWrite($definition) ? WriteCardResult::receipt($result, $name, $compactChatApps, $module,
					fn (array $data): ?string => $this->receiptLinks?->url($name, $data, $userId, $this->access)) : $result;
				return ToolUi::presentResult($definition, $result, $chatApps);
			}
		}
		throw new UnknownToolException();
	}

	/**
	 * What the server log keeps of an unexpected exception: its class and code, never its message. A message may
	 * carry the names and paths of the user's files in any form, so the simple guarantee is not to write it. The
	 * client never sees any of it.
	 *
	 * @param \Throwable $e the unexpected exception
	 * @return string "Class (code N)"
	 */
	public static function loggable(\Throwable $e): string {
		return ExceptionDetails::describe($e);
	}

	/**
	 * The guide tool reads the definitions of this user like any other read, so it goes through the same
	 * permission filter and reports a module or a tool the user cannot see as a readable refusal.
	 *
	 * @param array<string, mixed> $arguments validated arguments of the guide call
	 * @param string $userId authenticated user
	 * @param bool $chatApps whether to include guidance on chat views
	 * @return array{content: list<array{type:string, text:string}>, structuredContent: array<string, mixed>, isError?: bool}
	 */
	private function describe(array $arguments, string $userId, bool $chatApps): array {
		try {
			return $this->guide()->result($this->definitions($userId), $arguments, $chatApps);
		} catch (ToolFailure $e) {
			return ToolResult::error($e->getMessage());
		}
	}

	/**
	 * The definition as the client sees it: {@see WriteGate::publish()} runs first, so tools/list and the
	 * guide both describe the `confirm` argument of every write.
	 *
	 * @param array<string, mixed> $definition a tool definition of a module, or of the guide itself
	 * @param bool $chatApps whether to publish view metadata
	 * @return array{name:string, title:string, description:string, inputSchema:array<string, mixed>, annotations:array<string, bool|string>, module:string, operation:string, app?:string, apps?:list<string>, grantAnyOf?:list<string>, grantAllOf?:list<string>, _meta?:array<string, mixed>}
	 */
	private function present(array $definition, bool $chatApps): array {
		$definition = WriteGate::publish($definition);
		return [
			'name' => $definition['name'],
			'title' => ToolPresentation::title($definition['name']),
			'description' => $definition['description'],
			'inputSchema' => $definition['inputSchema'],
			'annotations' => ToolPresentation::annotations($definition['name'], $definition['operation'], ($definition['destructiveHint'] ?? false) === true),
			'module' => $definition['module'],
			'operation' => $definition['operation'],
		] + (isset($definition['app']) ? ['app' => $definition['app']] : [])
			+ (isset($definition['apps']) ? ['apps' => $definition['apps']] : [])
			+ (isset($definition['grantAnyOf']) ? ['grantAnyOf' => $definition['grantAnyOf']] : [])
			+ (isset($definition['grantAllOf']) ? ['grantAllOf' => $definition['grantAllOf']] : [])
			+ ToolUi::publish($definition, $chatApps);
	}

	/**
	 * The guide is built once with the module list it reads the behaviour notes from. Public so the resource
	 * registry renders mcp://guide from the very same guide the mcp_guide tool returns.
	 *
	 * @return ToolGuide the shared guide for this registry's modules
	 */
	public function guide(): ToolGuide {
		return $this->guide ??= new ToolGuide($this->modules);
	}

	/**
	 * The role of a {@see RestrictedModule} comes before everything else: outside it the module does not exist.
	 *
	 * @param ToolModule $module module whose tools are about to be listed or called
	 * @param string $userId authenticated user
	 */
	private static function permits(ToolModule $module, string $userId): bool {
		return !$module instanceof RestrictedModule || $module->permits($userId);
	}
}
