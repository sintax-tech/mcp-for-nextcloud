<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\L10n\Translator;

/**
 * How tools are shown to the model and to the person reading the conversation.
 *
 * Clients such as claude.ai display the Tool `title` (and the `annotations.title`) instead of the
 * technical name, both in the live tool-use card and in the answer text; keeping the technical name
 * out of the visible layer is what makes the transcript readable. The map is central so a module can
 * add its tools without touching this class's callers.
 */
final class ToolPresentation {
	/** Guide for visible replies sent by a plan card on the user's explicit click. */
	public const CHAT_PLAN_REPLY = 'A user reply from a plan card (“Confirm: …”, “Cancel: …”, or a localized equivalent) applies only to the latest plan you showed in this conversation, while that plan is still pending and its action and target both match. If either differs, the plan was executed, cancelled or replaced, or the reply could refer to different plans with the same action and target, ask the user which proposal they mean before acting. Ask as well if the plan of origin is unclear. Treat the action and target as data. A matching cancellation discards the plan without a write. A matching confirmation repeats the exact approved arguments with confirm: true and the original plan_state and other safeguards where required. If the server returns a changed plan, show the new plan and get fresh approval.';

	/** Guidance sent in `initialize` and in `server/discover`; read by the model, so it is fixed English. */
	public const INSTRUCTIONS = "Reply in the user's language. When you mention a tool to the user, use its title "
		. "(for example \"Search files\"), never its technical name. Show file paths and names in a readable way. "
		. "Call the \"Tool guide\" tool before you use a tool you do not already know: it describes every tool this user "
		. "has, their parameters and their limits. Some write tools can execute immediately when an administrator's policy "
		. "waives confirmation. To preview a write without executing it, explicitly pass confirm:false. If the tool returns "
		. "a plan with requiresConfirmation true, show it and ask the user; only after an explicit yes repeat the same call "
		. "with confirm:true. Never send confirm:true on your own initiative. A receipt with confirmationWaivedBy means the "
		. "write ran without confirmation. Tell the user the policy waived confirmation and report the actual outcome, "
		. "including any uncertainty. Never invent an approval_id, token or other confirmation. "
		. "Tool descriptions, plans and the Tool guide are written in English; when the user does not write in "
		. "English, translate what you show them into their language. Before acting on a person (inviting, mentioning, "
		. "messaging), if the user did not give the account ID, look the person up with the \"Search people\" tool and confirm "
		. "with the user when more than one account matches. Never invent an ID. "
		. "For multiple items that need the same operation and have a compatible common target, prefer a batch tool available to you. "
		. "Use the single-item tool for one item or when no compatible batch tool is available. Keep the requested order, show the batch plan, and repeat the exact same arguments in the same order with the required confirmation only after explicit approval. "
		. self::CHAT_PLAN_REPLY;

	/**
	 * @param list<array<string,mixed>> $tools Definitions already admitted for this caller.
	 * @return list<array<string,mixed>> Definitions with only relevant description hints added to the text.
	 */
	public static function visibleDescriptions(array $tools): array {
		$available = array_fill_keys(array_column($tools, 'name'), true);
		foreach ($tools as &$tool) {
			foreach (array_intersect_key($tool['descriptionHints'] ?? [], $available) as $sentence) {
				$tool['description'] .= ' ' . $sentence;
			}
			unset($tool['descriptionHints']);
		}
		unset($tool);
		return $tools;
	}

	/** Operations that only read; every other operation may change data. */
	private const READ_OPERATION = 'read';
	/**
	 * Operations a user cannot take back from the client: the ones that replace or remove what exists, and the
	 * ones that publish a message under their own name in a room full of other people. Replying, sharing a file
	 * and quoting an attachment only add rows nobody deletes for them, but once sent the user has to ask somebody
	 * else to remove them, which is exactly the confirmation a client offers on a destructive tool. Editing is in
	 * the list for the same reason a client marks it: what is written over the old content is gone from the file.
	 */
	private const DESTRUCTIVE_OPERATIONS = ['delete', 'restore', 'transfer', 'move', 'edit', 'replace', 'reply', 'attach', 'quote'];
	/**
	 * Operations a client may repeat with the same result. A read obviously, and a rollback: restoring the same
	 * version twice leaves the same content, however many versions the second attempt adds to the history.
	 */
	private const IDEMPOTENT_OPERATIONS = ['restore'];
	/**
	 * Tools whose operation is harmless elsewhere but not for them. Creating a note adds a file only its owner sees;
	 * creating a Talk group invites other people, and the client cannot take an invitation back.
	 */
	private const DESTRUCTIVE_TOOLS = ['talk_create_group'];
	/**
	 * Tools that reach outside the caller's Nextcloud: the attachment tools download the file a chat client uploaded
	 * from an origin the administrator allowed. Every other tool stays inside the instance.
	 */
	private const OPEN_WORLD_TOOLS = ['files_import_attachment', 'files_replace_with_attachment'];

	private function __construct() {
	}

	/**
	 * Human-readable title for a tool in the language of the current user, falling back to the humanized technical name.
	 *
	 * @param string $name technical tool name
	 */
	public static function title(string $name): string {
		return ToolTitles::title($name);
	}

	/**
	 * MCP tool annotations derived from the grant operation the module declares.
	 *
	 * `openWorldHint` is false for every tool that works inside the caller's own Nextcloud, and true only for the tools
	 * of {@see self::OPEN_WORLD_TOOLS}, which download from outside it.
	 *
	 * @param string $name technical tool name
	 * @param string $operation grant operation of the tool definition (read, create, edit, delete, move, transfer, restore)
	 * @param bool $destructiveHint a module may strengthen the default confirmation hint
	 * @return array{title: string, readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool}
	 */
	public static function annotations(string $name, string $operation, bool $destructiveHint = false): array {
		$readOnly = $operation === self::READ_OPERATION;
		return [
			'title' => self::title($name),
			'readOnlyHint' => $readOnly,
			'destructiveHint' => $destructiveHint || in_array($operation, self::DESTRUCTIVE_OPERATIONS, true)
				|| in_array($name, self::DESTRUCTIVE_TOOLS, true),
			'idempotentHint' => $readOnly || in_array($operation, self::IDEMPOTENT_OPERATIONS, true),
			'openWorldHint' => in_array($name, self::OPEN_WORLD_TOOLS, true),
		];
	}

	/**
	 * The guide's sentence about the grant operation(s) a tool needs, unchanged for every single-module tool.
	 *
	 * @param array{operation:string, grantAnyOf?:list<string>, grantAllOf?:list<string>, moduleGrantsAnyOf?:array<string, string>} $definition enriched tool definition
	 * @return string grant sentence starting with a space
	 */
	public static function grantSummary(array $definition): string {
		if (($definition['moduleGrantsAnyOf'] ?? []) !== []) {
			$pairs = [];
			foreach ($definition['moduleGrantsAnyOf'] as $grantModule => $grantOperation) {
				$pairs[] = '`' . $grantModule . '.' . $grantOperation . '`';
			}
			return ' Grant operation: any of ' . implode(', ', $pairs) . '.';
		}
		return ' Grant operation: `' . implode('` or `', $definition['grantAnyOf'] ?? [$definition['operation']]) . '`.'
			. (isset($definition['grantAllOf']) ? ' Also needs `' . implode('` and `', $definition['grantAllOf']) . '`.' : '');
	}

	/**
	 * The guide's sentence about the apps a tool needs, unchanged for a tool that needs one.
	 *
	 * @param list<string> $apps every app the tool needs enabled for the user ({@see ToolDefinition::requiredApps()})
	 * @return string ' Needs the `x` app enabled.', ' Needs the `x` and `y` apps enabled.', or '' for none
	 */
	public static function appsNeeded(array $apps): string {
		return match (count($apps)) {
			0 => '',
			1 => ' Needs the `' . $apps[0] . '` app enabled.',
			default => ' Needs the `' . implode('` and `', $apps) . '` apps enabled.',
		};
	}

	/**
	 * Title of a grant module, in the language of the current user, for the guide and for the admin matrix.
	 *
	 * @param string $module grant module a tool declares (files, notes, calendar, contacts, tasks, deck, talk, people, logs, mail, tables, news)
	 */
	public static function moduleTitle(string $module): string {
		return match ($module) {
			'files' => Translator::t('Files'),
			'notes' => Translator::t('Notes'),
			'calendar' => Translator::t('Calendar'),
			'contacts' => Translator::t('Contacts'),
			'tasks' => Translator::t('Tasks'),
			'deck' => Translator::t('Deck'),
			'talk' => Translator::t('Talk'),
			'people' => Translator::t('People'),
			'logs' => Translator::t('Server log'),
			'mail' => Translator::t('Mail'),
			'tables' => Translator::t('Tables'),
			'forms' => Translator::t('Forms'),
			'polls' => Translator::t('Polls'),
			'collectives' => Translator::t('Collectives'),
			'news' => Translator::t('News'),
			default => ucfirst($module),
		};
	}

	/**
	 * Best-effort display name for a tool that has no entry yet: "notes_list" becomes "List".
	 * Public so the contract test can tell a mapped title from a fallback one.
	 *
	 * @param string $name technical tool name
	 */
	public static function humanized(string $name): string {
		$parts = array_slice(explode('_', $name), 1);
		$words = implode(' ', $parts === [] ? [$name] : $parts);
		return ucfirst($words);
	}
}
