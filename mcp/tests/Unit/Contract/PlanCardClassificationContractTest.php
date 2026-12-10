<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanRenderer};
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the shared card classifier to the actual writers of the lines it recognizes. */
final class PlanCardClassificationContractTest extends TestCase {
	/** @return iterable<string, array{string, string, string, array<string, list<string>>, array<string, mixed>}> fixture and controlled plan variation */
	public static function plans(): iterable {
		yield 'calendar guests' => ['Calendar', 'calendar.invite-guests', 'preview', [
			'affected' => ['Participants:', 'Invitations:', 'Guests removed:'],
		], ['removedGuests' => ['guest@example.invalid']]];
		yield 'calendar shared' => ['Calendar', 'calendar.transfer-event', 'preview', [
			'affected' => ['Shared calendar *Equipe (bob)* of Roberto Almeida.', 'Shared calendar of Example owner.'],
		], ['shared' => [
			['ownerDisplayName' => 'Roberto Almeida', 'resource' => 'Equipe (bob)'],
			['ownerDisplayName' => 'Example owner'],
		]]];
		yield 'calendar consequences' => ['Calendar', 'calendar.delete-event', 'preview', [
			'safeguard' => ['Consequence:'],
		], []];
		yield 'deck singular' => ['Deck', 'deck.create-card-shared', 'preview', [
			'affected' => ['Assignee: Alex', 'Shared board of Paulo Exemplo.'],
		], ['card' => ['title' => 'Meeting', 'assignedUsers' => ['Alex']]]];
		yield 'deck plural' => ['Deck', 'deck.create-card-shared', 'preview', [
			'affected' => ['Assignees: Alex, Robin'],
		], ['card' => ['title' => 'Meeting', 'assignedUsers' => ['Alex', 'Robin']]]];
		yield 'deck owner' => ['Deck', 'deck.set-card-done', 'preview', [
			'affected' => ['Shared board owner:'],
		], []];
		yield 'files shared' => ['Files', 'files.add-comment', 'plan-changed', [
			'affected' => ['It was shared with you by', 'It is in the team folder'],
			'warning' => ['Because other people are affected, an extra confirmation of the shared content is needed.'],
		], ['shared' => [
			['scope' => 'shared', 'sharedBy' => 'Bob Lima'],
			['scope' => 'team', 'teamFolder' => 'Studio'],
		]]];
		yield 'files copy' => ['Files', 'files.pptx-replace', 'preview', [
			'safeguard' => ['A copy of the current file is saved first in'],
		], []];
		yield 'files undo' => ['Files', 'files.move-batch', 'preview', [
			'safeguard' => ['You can undo the whole batch afterwards.'],
		], []];
		yield 'files version' => ['Files', 'files.version-restore', 'preview', [
			'safeguard' => ['The current content is replaced by that version.'],
		], []];
		yield 'files trash warning' => ['Files', 'files.delete-file', 'preview', [
			'safeguard' => ['This item belongs to another person'],
			'warning' => ['Try the trash bin first:'],
		], ['trashDestination' => 'owner_trash_not_checked']];
		yield 'contacts shared' => ['Contacts', 'contacts.edit-contact', 'preview', [
			'affected' => ['The address book *Contatos* belongs to **Alex** and is shared with you'],
		], ['shared' => [['ownerDisplayName' => 'Alex', 'resource' => 'Contatos']]]];
		yield 'contacts backup' => ['Contacts', 'contacts.delete-contact', 'preview', [
			'safeguard' => ['A copy of the card', 'The card stays there:'],
		], []];
		yield 'mail addressing' => ['Mail', 'mail.create-draft', 'preview', [
			'affected' => ['To: bob@example.com', 'Cc: carol@example.com', 'Bcc: auditoria@example.com'],
			'target' => ['Subject: **Proposta revisada**'],
		], []];
		yield 'mail send' => ['Mail', 'mail.send-draft', 'preview', [
			'warning' => ['This message may go to recipients outside your organization'],
			'target' => ['Send from alice@example.com'],
		], []];
		yield 'generic fallback' => ['', 'files.version-restore', 'preview', [
			'target' => ['Path: /', 'Destination: /Archive'],
			'safeguard' => ['Backup: /Backups', 'Recoverable: yes', 'Consequence: Review the restored version'],
		], ['destination' => '/Archive', 'backup' => '/Backups', 'recoverable' => true, 'consequence' => 'Review the restored version']];
	}

	/**
	 * @param string $module Presenter owner. An empty string exercises the registry's generic fallback.
	 * @param string $fixture Existing effect oracle file, without its extension.
	 * @param string $step Recorded preview step.
	 * @param array<string, list<string>> $expected Lines emitted by the presenter, grouped as the card should show them.
	 * @param array<string, mixed> $override Fields that exercise a presenter branch not captured by the effect oracle.
	 */
	#[DataProvider('plans')]
	public function testRendererStillEmitsEachClassifiedTemplate(string $module, string $fixture, string $step, array $expected, array $override): void {
		$input = json_decode(file_get_contents(__DIR__ . "/effects/$fixture.json"), true, flags: JSON_THROW_ON_ERROR);
		$steps = array_column($input['steps'], null, 'step');
		$plan = array_replace($steps[$step]['response']['body']['result']['structuredContent'], $override);
		$renderer = $module === '' ? $this->createStub(ToolModule::class)
			: (new ModuleBuilder($this))->build("OCA\\Mcp\\Modules\\$module\\{$module}Module");
		$result = PlanRenderer::result($renderer, $input['tool'], $plan, true, false);
		$card = $result['structuredContent'][PlanCard::KEY];
		foreach ($expected as $kind => $snippets) {
			$rows = array_filter($card['rows'], static fn (array $row): bool => $row['kind'] === $kind);
			$classified = implode("\n", array_column($rows, 'text'));
			foreach ($snippets as $snippet) {
				self::assertStringContainsString($snippet, $result['content'][0]['text']);
				self::assertStringContainsString($snippet, $classified);
			}
		}
	}
}
