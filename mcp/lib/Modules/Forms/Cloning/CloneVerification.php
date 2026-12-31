<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Cloning;

use OCA\Mcp\Modules\Forms\Editing\EditValues;

/** Compares native readback through copied fields, fresh identities and expected source changes. */
final class CloneVerification {
	private const INHERITED = ['description', 'submissionMessage', 'maxSubmissions', 'allowComments',
		'confirmationEmailEnabled', 'confirmationEmailSubject', 'confirmationEmailBody'];

	private const RESET = ['state' => 0, 'fileId' => null, 'fileFormat' => null, 'lockedBy' => null,
		'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0, 'opens' => 0,
		'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false];

	/**
	 * @param array $before Original admitted form snapshot.
	 * @param array $original Source after the copy.
	 * @param array $copy Private readback of the new copy.
	 * @param string $actor Expected new owner.
	 * @return bool Complete native private copy.
	 */
	public static function form(array $before, array $original, array $copy, string $actor): bool {
		$source = $before['form'];
		$target = $copy['form'];
		$inherit = array_fill_keys(self::INHERITED, true);
		$prefix = $source['title'] . ' - ';
		if ($before !== $original || $source['id'] === $target['id'] || $target['ownerId'] !== $actor
			|| $copy['shares'] !== [] || $copy['submissions'] !== 0 || $copy['archived']
			|| array_intersect_key($target, self::RESET) !== EditValues::canonical(self::RESET)
			|| array_intersect_key($source, $inherit) !== array_intersect_key($target, $inherit)
			|| !is_string($target['hash']) || $target['hash'] === '' || $source['hash'] === $target['hash']
			|| !str_starts_with($target['title'], $prefix) || strlen($target['title']) <= strlen($prefix)
			|| count($before['questions']) !== count($copy['questions'])) {
			return false;
		}
		if (!self::freshIdentities($before['questions'], $copy['questions'])) {
			return false;
		}
		$recipient = null;
		foreach ($before['questions'] as $index => $question) {
			$new = $copy['questions'][$index];
			if ($question['order'] !== $new['order'] || self::content($question) !== self::content($new)) {
				return false;
			}
			if ($question['id'] === $source['confirmationEmailQuestionId']) {
				$recipient = $new['id'];
			}
		}
		return $target['confirmationEmailQuestionId'] === $recipient;
	}

	/**
	 * @param array $before Source snapshot before inserting the copy.
	 * @param array $after Native readback with one inserted question.
	 * @param array $question Source question.
	 * @param int $created Copied question ID.
	 * @param int $position Expected new order.
	 * @param string $actor Expected native lock holder.
	 * @return bool The new question matches and the original content stayed intact.
	 */
	public static function question(array $before, array $after, array $question, int $created, int $position, string $actor): bool {
		$old = array_column($before['questions'], null, 'id');
		$new = array_column($after['questions'], null, 'id');
		$copy = $new[$created] ?? null;
		if (isset($old[$created]) || $copy === null || $copy['order'] !== $position
			|| $after['form']['lockedBy'] !== $actor || $after['form']['lockedUntil'] <= time()
			|| self::content($question) !== self::content($copy) || !self::freshIdentities($old, [$copy])) {
			return false;
		}
		unset($new[$created]);
		foreach ($old as &$prior) {
			if ($prior['order'] >= $position) {
				$prior['order']++;
			}
		}
		unset($prior);
		$volatile = array_fill_keys(['lastUpdated', 'lockedBy', 'lockedUntil'], true);
		return $old === $new && $before['shares'] === $after['shares']
			&& array_diff_key($before['form'], $volatile) === array_diff_key($after['form'], $volatile);
	}

	/**
	 * @param array $original Source questions.
	 * @param array $copies Observed new questions.
	 * @return bool Each new question and each copied option has a fresh native ID.
	 */
	private static function freshIdentities(array $original, array $copies): bool {
		$optionIds = static fn (array $questions): array => array_merge([], ...array_map(
			static fn (array $q): array => array_column($q['options'], 'id'), $questions));
		return array_intersect(array_column($original, 'id'), array_column($copies, 'id')) === []
			&& array_intersect($optionIds($original), $optionIds($copies)) === [];
	}

	/**
	 * @param array $question One question from the admitted native snapshot.
	 * @return array Stored question content independent of new object IDs and insertion order.
	 */
	private static function content(array $question): array {
		unset($question['id'], $question['formId'], $question['order']);
		foreach ($question['options'] as &$option) {
			unset($option['id'], $option['questionId']);
		}
		return $question;
	}
}
