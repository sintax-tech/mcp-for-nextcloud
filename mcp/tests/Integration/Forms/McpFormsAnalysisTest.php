<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\SystemTag\{ISystemTagManager, ISystemTagObjectMapper};
use PHPUnit\Framework\Attributes\Group;

/** Verifies aggregate results and guarded file creation against pinned native Forms. */
#[Group('forms')]
final class McpFormsAnalysisTest extends IntegrationTestCase {
	/** @return void Native choice counts, exact CSV rows, collision, exclusion and insufficient native Results. */
	public function testNativeSummarySearchAndExport(): void {
		if (getenv('MCP_IT_WITH_FORMS') !== '1' || !in_array(getenv('MCP_IT_FORMS_VERSION'), ['5.4.6', '5.5.2'], true)) {
			self::markTestSkipped('Requires Forms 5.4.6 or 5.5.2.');
		}
		$service = ServiceSwitchFixture::open();
		$api = new FormsApiScene();
		$policy = Server::get(GrantPolicy::class);
		$visibility = Server::get(VisibilityGuard::class);
		$manager = Server::get(ISystemTagManager::class);
		$oldTags = $visibility->getHiddenTagIds();
		$readerResults = $policy->granted(FormsScene::READER, 'forms', 'results');
		$id = $tag = $folder = null;
		try {
			$id = $api->form('FM-48g fixture', ['submitMultiple' => true]);
			$root = Server::get(IRootFolder::class)->getUserFolder(FormsScene::OWNER);
			$folder = $root->newFolder("fm48g-$id");
			$folderPath = '/' . $folder->getName();
			$policy->setGrant(FormsScene::OWNER, 'forms', 'results', true);
			$policy->setGrant(FormsScene::OWNER, 'files', 'create', true);
			$policy->setGrant(FormsScene::READER, 'forms', 'results', true);
			$policy->setGrant(FormsScene::READER, 'files', 'create', true);
			$api->share($id, 0, FormsScene::READER, ['submit']);
			$single = $this->question($api, $id, 'multiple_unique', 'Single choice');
			$multi = $this->question($api, $id, 'multiple', 'Multiple choice');
			$scale = $this->question($api, $id, 'linearscale', 'Scale');
			$notes = $this->question($api, $id, 'short', 'Free text');
			$left = $this->options($api, $id, $single);
			$both = $this->options($api, $id, $multi);
			$api->api(FormsScene::OWNER, 'POST', "forms/$id/submissions", ['answers' => [
				$single => [(string)$left[0]], $multi => array_map(strval(...), $both), $scale => ['2'], $notes => ['synthetic-needle'],
			]]);
			$api->api(FormsScene::READER, 'POST', "forms/$id/submissions", ['answers' => [
				$single => [(string)$left[1]], $multi => [(string)$both[0]], $scale => ['4'],
			]]);

			$owner = new McpClient(LoginFactory::bearer(FormsScene::OWNER));
			$reader = new McpClient(LoginFactory::bearer(FormsScene::READER));
			$args = ['form_id' => $id];
			$native = $api->api(FormsScene::OWNER, 'GET', "forms/$id/submissions");
			$summary = $owner->tool('forms_summarize_submissions', $args);
			self::assertTrue($summary->ok(), $summary->describe());
			$data = $summary->json();
			self::assertTrue($data['complete']);
			self::assertSame($native['filteredSubmissionsCount'], $data['total']);
			self::assertSame(2, array_sum($data['byDay']));
			$questions = array_column($data['untrusted']['questions'], null, 'questionId');
			self::assertSame([1, 1], array_column($questions[$single]['choices'], 'count'));
			self::assertSame([2, 1], array_column($questions[$multi]['choices'], 'count'));
			self::assertSame([['value' => 2, 'count' => 1], ['value' => 4, 'count' => 1]], $questions[$scale]['choices']);
			self::assertSame(1, $questions[$notes]['unanswered']);
			self::assertStringNotContainsString('synthetic-needle', $summary->text());
			self::assertFalse($reader->tool('forms_summarize_submissions', $args)->ok());
			$search = $owner->tool('forms_list_submissions', $args + ['query' => 'synthetic-needle']);
			self::assertTrue($search->ok(), $search->describe());
			self::assertSame(1, $search->json()['filteredSubmissionsCount']);
			self::assertSame(0, $reader->tool('forms_list_submissions', $args + ['query' => 'synthetic-needle'])->json()['filteredSubmissionsCount']);

			$tool = 'forms_export_submissions';
			$export = $args + ['folder' => $folderPath, 'format' => 'csv'];
			$fileName = "forms-$id.csv";
			$plan = $owner->tool($tool, $export);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertSame(2, $plan->structured()['submissionCount']);
			self::assertFalse($folder->nodeExists($fileName));
			self::assertFalse($reader->tool($tool, $export)->ok());
			$done = $owner->tool($tool, $export + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($done->ok(), $done->describe());
			self::assertTrue($done->json()['verified']);
			$bytes = $folder->get($fileName)->getContent();
			$csv = fopen('php://temp', 'w+');
			try {
				fwrite($csv, $bytes);
				rewind($csv);
				self::assertNotFalse(fgetcsv($csv, escape: ''));
				$ids = [];
				while (($row = fgetcsv($csv, escape: '')) !== false) {
					if (ctype_digit((string)$row[0])) {
						$ids[] = (int)$row[0];
					}
				}
				self::assertEqualsCanonicalizing(array_column($native['submissions'], 'id'), $ids);
			} finally {
				fclose($csv);
			}
			self::assertFalse($owner->tool($tool, $export)->ok());
			self::assertSame($bytes, $folder->get($fileName)->getContent());

			$spreadsheets = $folder->newFolder('spreadsheets');
			foreach (['ods' => 'content.xml', 'xlsx' => 'xl/worksheets/sheet1.xml'] as $format => $entry) {
				$request = $args + ['folder' => $folderPath . '/spreadsheets', 'format' => $format];
				$sheetName = $format === 'ods' ? 'analysis.ods' : "forms-$id.$format";
				if ($format === 'ods') {
					$request['name'] = $sheetName;
				}
				$sheetPlan = $owner->tool($tool, $request);
				self::assertTrue($sheetPlan->ok(), $sheetPlan->describe());
				$sheet = $owner->tool($tool, $request + ['confirm' => true, 'plan_state' => $sheetPlan->structured()['plan_state']]);
				self::assertTrue($sheet->ok(), $sheet->describe());
				self::assertTrue($sheet->json()['verified']);
				$path = tempnam(sys_get_temp_dir(), 'fm48g-');
				try {
					file_put_contents($path, $spreadsheets->get($sheetName)->getContent());
					$zip = new \ZipArchive();
					self::assertTrue($zip->open($path) === true);
					try {
						self::assertNotFalse($zip->locateName($entry));
					} finally {
						$zip->close();
					}
				} finally {
					unlink($path);
				}
			}

			$tag = $manager->createTag("fm48g-hidden-$id", true, true)->getId();
			Server::get(ISystemTagObjectMapper::class)->assignTags((string)$folder->getId(), 'files', [$tag]);
			$visibility->setHiddenTagIds([...$oldTags, $tag]);
			self::assertFalse($owner->tool($tool, $args + ['folder' => $folderPath, 'format' => 'xlsx'])->ok());
			self::assertFalse($folder->nodeExists("forms-$id.xlsx"));
		} finally {
			$visibility->setHiddenTagIds($oldTags);
			if ($tag !== null) {
				$manager->deleteTags([$tag]);
			}
			$folder?->delete();
			if ($id !== null) {
				$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
			}
			$policy->setGrant(FormsScene::OWNER, 'files', 'create', false);
			$policy->setGrant(FormsScene::READER, 'forms', 'results', $readerResults);
			$policy->setGrant(FormsScene::READER, 'files', 'create', false);
			$service->restore();
		}
	}

	/**
	 * @param FormsApiScene $api Native API fixture.
	 * @param int $id Form ID.
	 * @param string $type Native question type.
	 * @param string $text Synthetic label.
	 * @return int New question ID.
	 */
	private function question(FormsApiScene $api, int $id, string $type, string $text): int {
		return (int)$api->api(FormsScene::OWNER, 'POST', "forms/$id/questions", ['type' => $type, 'text' => $text])['id'];
	}

	/**
	 * @param FormsApiScene $api Native API fixture.
	 * @param int $id Form ID.
	 * @param int $question Question ID.
	 * @return list<int> Created option IDs.
	 */
	private function options(FormsApiScene $api, int $id, int $question): array {
		$options = $api->api(FormsScene::OWNER, 'POST', "forms/$id/questions/$question/options", ['optionTexts' => ['A', 'B'], 'optionType' => 'choice']);
		return array_map(intval(...), array_column($options, 'id'));
	}
}
