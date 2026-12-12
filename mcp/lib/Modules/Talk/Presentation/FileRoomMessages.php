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
 * Localized texts of starting the conversation of a file: Talk's refusals, the plan and the outcome. Each method
 * translates its English source text for the authenticated user through Translator.
 */
final class FileRoomMessages {
	/** Static presentation only. */
	private function __construct() {
	}

	/** @return string the refusal for a file nobody else reaches, in the language of the current user */
	public static function notShared(): string {
		return Translator::t('Talk starts a conversation only for a file shared with someone else');
	}

	/** @return string the refusal when Talk's conversations on files are off, in the language of the current user */
	public static function turnedOff(): string {
		return Translator::t('conversations on files are turned off in Talk on this server');
	}

	/** @return string the refusal when Talk forces passwords on public rooms, in the language of the current user */
	public static function passwordsEnforced(): string {
		return Translator::t('Talk requires a password for public conversations on this server, so it cannot start the conversation of a file');
	}

	/** @return string the refusal for a file that already has its room, in the language of the current user */
	public static function alreadyExists(): string {
		return Translator::t('the file already has a Talk conversation');
	}

	/**
	 * @param string $path the file in the actor's tree
	 * @return string the instruction of the plan, in the language of the current user
	 */
	public static function confirmationInstruction(string $path): string {
		return Translator::t('I will start the Talk conversation of the file \'%s\'. Show this plan to the user and only repeat the same call with confirm: true after they explicitly say yes. Without that confirmation the server creates nothing.', [$path]);
	}

	/**
	 * @param string $room the name Talk gives the room
	 * @param string $path the file in the actor's tree
	 * @return string the opening line of the plan, in the language of the current user
	 */
	public static function planCreating(string $room, string $path): string {
		return Translator::t('Talk will create the conversation **%s** of the file **%s**.', [PlanText::inline($room), PlanText::identifier($path)]);
	}

	/** @return string who reaches the new room, in the language of the current user */
	public static function planAudience(): string {
		return Translator::t('Everyone the file is shared with can join it from the file in Files.');
	}

	/** @return string the system message Talk posts, in the language of the current user */
	public static function planSystemMessage(): string {
		return Translator::t('Talk posts the system message “conversation created” in your name.');
	}

	/** @return string that the actor is not added, in the language of the current user */
	public static function planNotJoined(): string {
		return Translator::t('You are not added to it: joining the conversation is a separate step.');
	}

	/** @return string the outcome when another room of the file appeared at the same time, in the language of the current user */
	public static function concurrent(): string {
		return Translator::t('Another conversation of this file was created at the same time; Talk uses the oldest one. Nothing was deleted.');
	}

	/** @return string the outcome when Talk failed during the creation, in the language of the current user */
	public static function uncertain(): string {
		return Translator::t('Talk failed while creating the conversation, so it may exist without having been confirmed. Check the file in Files before trying again; nothing was retried or deleted.');
	}

	/** @return string the outcome when the new room could not be read back, in the language of the current user */
	public static function unverified(): string {
		return Translator::t('Talk created the conversation, but it could not be read back to confirm it.');
	}
}
