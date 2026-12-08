<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Initializing\FileRoomDraft;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomAnswers;
use OCA\Mcp\Modules\Talk\Presentation\TalkPlanRenderer;
use OCA\Mcp\Modules\Talk\Tools\InitializeFileConversation;
use PHPUnit\Framework\TestCase;

/**
 * The public face of talk_initialize_file_conversation: its definition asks for the talk.file.initialize grant and a
 * path only, its plan reads as what Talk will do, and its outcome never carries a token.
 */
final class InitializeFileConversationPlanTest extends TestCase {
	/** @return FileRoomDraft alice's /Projects/Proposal.docx, file 42 */
	private static function draft(): FileRoomDraft {
		return new FileRoomDraft(new FileTarget(42, 'Proposal.docx', '/Projects/Proposal.docx'), 'Proposal.docx');
	}

	/** @return void the tool is a Talk write of the operation file.initialize, with a required path and nothing else */
	public function testTheDefinitionAsksForTheFileInitializeGrantAndAPath(): void {
		$definition = InitializeFileConversation::definition()->toArray();

		$this->assertSame('talk_initialize_file_conversation', $definition['name']);
		$this->assertSame('talk', $definition['module']);
		$this->assertSame('file.initialize', $definition['operation']);
		$this->assertSame(['path'], array_keys($definition['inputSchema']['properties']));
		$this->assertSame(['path'], $definition['inputSchema']['required']);
		$this->assertFalse($definition['inputSchema']['additionalProperties']);
	}

	/** @return void the rendered plan names the room and the file, who can join, the system message and that nobody is added */
	public function testThePlanReadsAsWhatTalkWillDo(): void {
		$this->assertSame(implode("\n", [
			'Talk will create the conversation **Proposal.docx** of the file **/Projects/Proposal.docx**.',
			'',
			'- Everyone the file is shared with can join it from the file in Files.',
			'- Talk posts the system message “conversation created” in your name.',
			'- You are not added to it: joining the conversation is a separate step.',
		]), TalkPlanRenderer::render('talk_initialize_file_conversation', FileRoomAnswers::plan(self::draft())));
		$this->assertNull(TalkPlanRenderer::render('talk_initialize_file_conversation', ['draft' => ['name' => 'Proposal.docx']]));
	}

	/** @return void each outcome names the file and the room, explains itself when it is not a plain creation, and has no token */
	public function testTheOutcomesExplainThemselvesWithoutToken(): void {
		$created = FileRoomAnswers::result(FileRoomAnswers::CREATED, self::draft());
		$this->assertSame(['status', 'file', 'conversation'], array_keys($created));
		foreach ([FileRoomAnswers::CONCURRENT, FileRoomAnswers::UNVERIFIED, FileRoomAnswers::UNCERTAIN] as $status) {
			$result = FileRoomAnswers::result($status, self::draft());
			$this->assertSame($status, $result['status']);
			$this->assertSame(['name' => 'Proposal.docx', 'participant' => false], $result['conversation']);
			$this->assertNotSame('', $result['message'] ?? '');
		}
	}
}
