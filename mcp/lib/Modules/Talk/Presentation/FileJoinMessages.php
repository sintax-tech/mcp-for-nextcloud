<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * Localized texts of joining the conversation of a file: the refusals, the plan and the outcome. Each method translates
 * its English source text for the authenticated user through Translator.
 */
final class FileJoinMessages {
	/** Static presentation only. */
	private function __construct() {
	}

	/** @return string the refusal for a file without a room, in the language of the current user */
	public static function noConversation(): string {
		return Translator::t('the file has no Talk conversation yet');
	}

	/** @return string the refusal for an actor already in the room, in the language of the current user */
	public static function alreadyJoined(): string {
		return Translator::t('you already take part in the conversation of this file');
	}

	/** @return string the refusal when Talk's Files listener cancels the join, in the language of the current user */
	public static function refusedByTalk(): string {
		return Translator::t('Talk did not let you join the conversation of this file');
	}

	/**
	 * @param string $path the file in the actor's tree
	 * @return string the instruction of the plan, in the language of the current user
	 */
	public static function confirmationInstruction(string $path): string {
		return Translator::t('I will make you a participant of the Talk conversation of the file \'%s\'. Show this plan to the user and only repeat the same call with confirm: true after they explicitly say yes. Without that confirmation the server changes nothing.', [$path]);
	}

	/**
	 * @param string $path the file in the actor's tree
	 * @return string the opening line of the plan, in the language of the current user
	 */
	public static function planJoining(string $path): string {
		return Translator::t('You will join the Talk conversation of the file **%s** and stay in it as a participant.', [PlanText::identifier($path)]);
	}

	/** @return string that the whole history becomes read, in the language of the current user */
	public static function planHistoryRead(): string {
		return Translator::t('Talk marks every message already in the conversation as read for you.');
	}

	/** @return string the system message Talk posts, in the language of the current user */
	public static function planSystemMessage(): string {
		return Translator::t('Talk posts a system message saying that you were added.');
	}

	/** @return string what leaving the session may do to a call, in the language of the current user */
	public static function planCall(): string {
		return Translator::t('The session MCP opens is closed right away; if the conversation has a call nobody is still active in, Talk ends that call.');
	}

	/** @return string the outcome when the session could not be closed, in the language of the current user */
	public static function sessionOpen(): string {
		return Translator::t('You joined, but Talk could not close the session MCP opened; it ends by itself when it times out. Nothing was retried.');
	}

	/** @return string the outcome when the join could not be read back, in the language of the current user */
	public static function unverified(): string {
		return Translator::t('Talk joined you, but your participation could not be read back to confirm it.');
	}

	/** @return string the outcome when Talk failed during the join, in the language of the current user */
	public static function uncertain(): string {
		return Translator::t('Talk failed while joining you, so you may already take part in the conversation. Check it with talk_resolve_file_conversation before trying again; nothing was retried or removed.');
	}
}
