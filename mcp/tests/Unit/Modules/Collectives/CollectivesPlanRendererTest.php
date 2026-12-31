<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Collectives;

use OCA\Mcp\Tests\Unit\Tools\AssertsReadablePlans;
use OCA\Mcp\Mcp\Confirmation\PlanRenderer;
use PHPUnit\Framework\TestCase;

/** The readability contract, using plans built by the module and the recorded attachment effect flow. */
final class CollectivesPlanRendererTest extends TestCase {
	use AssertsReadablePlans;

	/** @return void every Collectives write renders its own plan text, and text typed by somebody else stays inert */
	public function testEveryWriteHasAReadablePlan(): void {
		$rig = new CollectivesRig($this);
		$module = $rig->module();
		$guide = CollectivesScene::$ids['Guide.md'];
		$attachment = json_decode((string)file_get_contents(__DIR__ . '/../../Contract/effects/collectives.attach-file.json'),
			true, 512, JSON_THROW_ON_ERROR)['steps'][0];
		$this->assertSame('preview', $attachment['step']);
		$photos = (new AttachmentRig($this, $rig))->photos(2);
		$this->assertEveryWriteToolHasAReadablePlan($module, [
			'collectives_create' => $module->preview('collectives_create', ['collective_id' => 7, 'parent_id' => $guide, 'title' => 'Setup'], 'alice'),
			'collectives_edit' => $module->preview('collectives_edit', ['collective_id' => 7, 'page_id' => $guide, 'append' => 'More'], 'alice'),
			'collectives_move' => $module->preview('collectives_move', ['collective_id' => 7, 'page_id' => $guide,
				'parent_id' => CollectivesScene::$ids['Team/Readme.md'], 'title' => 'Manual'], 'alice'),
			'collectives_create_collective' => $module->preview('collectives_create_collective', ['name' => 'Projetos', 'emoji' => '📘'], 'alice'),
			'collectives_add_member' => $module->preview('collectives_add_member', ['collective_id' => 7, 'type' => 'user', 'id' => 'gina'], 'alice'),
			'collectives_set_member_level' => $module->preview('collectives_set_member_level', ['collective_id' => 7, 'member_id' => 'm-carol', 'level' => 'moderator'], 'alice'),
			'collectives_attach_file' => $attachment['response']['body']['result']['structuredContent'],
			'collectives_attach_files' => $module->preview('collectives_attach_files', ['collective_id' => 7, 'page_id' => $guide, 'files' => $photos], 'alice'),
			'collectives_remove_member' => $module->preview('collectives_remove_member', ['collective_id' => 7, 'member_id' => 'm-carol'], 'alice'),
		]);
	}

	/** @return void a long source is complete in the chat text; the card says when it shortens one, and the folder is announced */
	public function testLongAttachmentPathsAreComplete(): void {
		$rig = new CollectivesRig($this);
		$module = $rig->module();
		new AttachmentRig($this, $rig);
		$files = [];
		foreach ([500, 1500] as $length) {
			$path = '/' . implode('/', str_split(str_repeat('a', $length), 200)) . '/photo-' . $length . '.png';
			CollectivesScene::$tree->addFile(CollectivesScene::$tree->root . $path, 'image', 'image/png');
			$files[] = ['source_path' => $path];
		}
		$page = ['collective_id' => 7, 'page_id' => CollectivesScene::$ids['Guide.md']];
		foreach ($files as $index => $file) {
			foreach (['collectives_attach_files' => ['files' => [$file]], 'collectives_attach_file' => $file] as $tool => $arguments) {
				$result = PlanRenderer::result($module, $tool, ['title' => 'Attach'] + $module->preview($tool, $page + $arguments, 'alice'), true, true);
				$this->assertStringContainsString($file['source_path'], $result['content'][0]['text']);
				$this->assertStringContainsString('It will be created.', $result['content'][0]['text']);
				$this->assertSame($index === 1, $result['structuredContent']['writeCard']['truncated'], $tool);
			}
		}
	}

	/** @return void a hostile collective name stays inert text, and every notice the approval covers is in the rendered plan */
	public function testCollectiveCreationPlanKeepsHostileNamesInertAndShowsEveryNotice(): void {
		$rig = new CollectivesRig($this);
		$module = $rig->module();
		foreach (['**bold** [x](https://evil.example) <img src=x>', "\u{202E}Projetos", str_repeat('ação', 21)] as $name) {
			$plan = $module->preview('collectives_create_collective', ['name' => $name], 'alice');
			$text = (string)$module->renderPlan('collectives_create_collective', $plan);
			$this->assertStringNotContainsString('<img', $text);
			$this->assertStringNotContainsString('](https://evil.example)', $text);
			$this->assertSame(count($plan['notices']), substr_count($text, "\n- "), 'one rendered line per notice');
			foreach ($plan['notices'] as $notice) {
				if (!str_contains($notice, $plan['name'])) {
					$this->assertStringContainsString($notice, $text);
				}
			}
			$this->assertCount($plan['name'] !== $name ? 8 : 7, $plan['notices'],
				'stored-as when it changed, team, folder, nobody invited, suffix, team folder, adoption, adoption after failure');
		}
	}
}
