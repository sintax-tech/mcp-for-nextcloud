<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every signal the modules use to reserve, refuse or finish a write leads to one of three outcomes. */
final class WriteOutcomeReaderTest extends TestCase {
	/**
	 * @param array<string, mixed> $receipt fields of the receipt
	 */
	#[DataProvider('receipts')]
	public function testAReceiptIsReadByItsSignals(WriteOutcome $expected, array $receipt): void {
		$reader = new WriteOutcomeReader();
		self::assertSame($expected, $reader->result(ToolResult::json($receipt)), 'in the text');
		self::assertSame($expected, $reader->result(['content' => [['type' => 'text', 'text' => 'A readable sentence.']], 'structuredContent' => $receipt]), 'in the structured content');
	}

	/** @return iterable<string, array{WriteOutcome, array<string, mixed>}> */
	public static function receipts(): iterable {
		yield 'plain receipt' => [WriteOutcome::Written, ['id' => 1, 'title' => 'x']];
		foreach (['requiresConfirmation', 'requiresSharedConfirmation', 'noop', 'noOp', 'alreadyCancelled'] as $flag) {
			yield $flag => [WriteOutcome::Nothing, ['id' => 1, $flag => true]];
		}
		yield 'nothing changed' => [WriteOutcome::Nothing, ['id' => 1, 'changed' => false]];
		yield 'no changed field' => [WriteOutcome::Nothing, ['id' => 1, 'changed' => []]];
		yield 'changed field' => [WriteOutcome::Written, ['id' => 1, 'changed' => ['title']]];
		foreach (['not_attempted', 'not_applied', 'not_sent', 'not_changed', 'nothing_to_do', 'notCreated', 'refused', 'rejected', 'preserved', 'absent'] as $state) {
			yield 'status ' . $state => [WriteOutcome::Nothing, ['status' => $state]];
			yield 'outcome ' . $state => [WriteOutcome::Nothing, ['outcome' => $state]];
		}
		foreach (['uncertain', 'partial', 'unconfirmed', 'unverified', 'different', 'copy_differs', 'source_not_removed', 'stored_differs', 'sentNotCopied', 'concurrent'] as $state) {
			yield 'status ' . $state => [WriteOutcome::Incomplete, ['status' => $state]];
			yield 'outcome ' . $state => [WriteOutcome::Incomplete, ['outcome' => $state]];
		}
		foreach (['confirmed', 'verified', 'docx_verified', 'complete', 'saved', 'added', 'success', 'captionSent', 'colorApplied'] as $flag) {
			yield $flag . ' false' => [WriteOutcome::Incomplete, ['id' => 1, $flag => false]];
			yield $flag . ' true' => [WriteOutcome::Written, ['id' => 1, $flag => true]];
		}
		yield 'partial' => [WriteOutcome::Incomplete, ['partial' => true]];
		yield 'partial without a changed field' => [WriteOutcome::Incomplete, ['partial' => true, 'changed' => []]];
		yield 'probable' => [WriteOutcome::Incomplete, ['confirmed' => 'probable']];
		yield 'color not confirmed' => [WriteOutcome::Incomplete, ['colorApplied' => 'unconfirmed']];
		foreach (['failed', 'invitations_failed', 'missingLabels', 'missingAssignees', 'conflicts'] as $list) {
			yield $list => [WriteOutcome::Incomplete, [$list => [['id' => 1]]]];
			yield 'empty ' . $list => [WriteOutcome::Written, ['id' => 1, $list => []]];
		}
		yield 'failed assignee' => [WriteOutcome::Incomplete, ['assignees' => ['added' => [], 'failed' => ['bob']]]];
		yield 'nested receipt' => [WriteOutcome::Incomplete, ['id' => 1, 'inviteReceipt' => ['status' => 'uncertain']]];
		yield 'nested write result' => [WriteOutcome::Incomplete, ['id' => 1, 'writeResult' => ['state' => 'uncertain']]];
		yield 'nested write result applied' => [WriteOutcome::Written, ['id' => 1, 'writeResult' => ['state' => 'applied']]];
		yield 'verified unchanged' => [WriteOutcome::Nothing, ['confirmed' => false, 'changed' => false]];
		yield 'state of the user data' => [WriteOutcome::Written, ['id' => 1, 'state' => 'uncertain']];
		yield 'refused message waiting in the Outbox' => [WriteOutcome::Incomplete, ['status' => 'refused', 'outboxId' => 9]];
		yield 'upload link' => [WriteOutcome::Nothing, ['uploadUrl' => 'https://cloud.test/u']];
		yield 'undo that put nothing back' => [WriteOutcome::Nothing, ['undone' => 0, 'conflicts' => [['path' => '/a']]]];
		yield 'undo that stopped halfway' => [WriteOutcome::Incomplete, ['undone' => 1, 'conflicts' => [['path' => '/a']]]];
		yield 'routine stopped at once' => [WriteOutcome::Nothing, ['status' => 'stopped', 'steps' => [['status' => 'failed'], ['status' => 'not_attempted']]]];
		yield 'routine stopped halfway' => [WriteOutcome::Incomplete, ['status' => 'stopped', 'steps' => [['status' => 'applied'], ['status' => 'failed']]]];
		// Values of the user's data are never signals.
		yield 'task status' => [WriteOutcome::Written, ['uid' => 'a', 'status' => 'IN-PROCESS']];
		yield 'HTTP status' => [WriteOutcome::Written, ['uri' => 'a', 'status' => 201]];
		yield 'draft' => [WriteOutcome::Written, ['id' => 1, 'sent' => false, 'recoverable' => false]];
	}

	public function testASentenceAloneIsReadByItsErrorFlag(): void {
		$reader = new WriteOutcomeReader();
		self::assertSame(WriteOutcome::Written, $reader->result(['content' => [['type' => 'text', 'text' => 'Done.']]]));
		self::assertSame(WriteOutcome::Nothing, $reader->result(ToolResult::error('Not allowed.')));
	}

	/** An error that carries a receipt with a reservation may have written. */
	public function testAnErrorWithAReservationIsIncomplete(): void {
		$reader = new WriteOutcomeReader();
		self::assertSame(WriteOutcome::Incomplete, $reader->result(['isError' => true, 'structuredContent' => ['outcome' => 'uncertain']] + ToolResult::error('Check it.')));
		self::assertSame(WriteOutcome::Nothing, $reader->result(['isError' => true] + ToolResult::json(['id' => 1])));
	}

	public function testOnlyARefusalProvesThatNothingWasWritten(): void {
		$reader = new WriteOutcomeReader();
		self::assertSame(WriteOutcome::Nothing, $reader->failure(new ToolFailure('Not allowed.')));
		self::assertSame(WriteOutcome::Nothing, $reader->failure(new ToolFailure('Conflict.', 412)));
		self::assertSame(WriteOutcome::Incomplete, $reader->failure(new ToolFailure('Server error.', 500)));
		self::assertSame(WriteOutcome::Incomplete, $reader->failure(new UncertainWriteFailure('Check it.')));
		self::assertSame(WriteOutcome::Incomplete, $reader->failure(new \RuntimeException('private')));
		self::assertSame(WriteOutcome::Incomplete, $reader->failure(new PolicyUnavailable('x', true)));
		self::assertSame(WriteOutcome::Nothing, $reader->failure(new PolicyUnavailable()));
	}
}
