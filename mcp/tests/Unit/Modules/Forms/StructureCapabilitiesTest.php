<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/** Probe forms.native_structure_api: exact pins, known majors, app enabled and the complete native shape. */
final class StructureCapabilitiesTest extends TestCase {
	/** Members the probe must check, one by one. */
	private const MEMBERS = [
		['OCA\\Forms\\Controller\\ApiController', 'newQuestion'], ['OCA\\Forms\\Controller\\ApiController', 'reorderQuestions'],
		['OCA\\Forms\\Controller\\ApiController', 'newOption'], ['OCA\\Forms\\Controller\\ApiController', 'reorderOptions'],
		['OCA\\Forms\\Controller\\ApiController', 'deleteQuestion'], ['OCA\\Forms\\Controller\\ApiController', 'deleteOption'],
		['OCA\\Forms\\Controller\\ApiController', 'updateQuestion'], ['OCA\\Forms\\Service\\FormsService', 'getFormIfAllowed'],
		['OCA\\Forms\\Service\\FormsService', 'isFormArchived'], ['OCA\\Forms\\Service\\FormsService', 'areExtraSettingsValid'],
		['OCA\\Forms\\Constants', 'ANSWER_TYPES'],
	];

	/** Valid case, every pin and only the declared key. @return void */
	public function testSupportedPins(): void {
		foreach (array_keys(\OCA\Mcp\Modules\Forms\FormsVersionProfiles::PROFILES) as $version) {
			self::assertTrue($this->probe($version)->supports(StructureCapabilities::KEY), $version);
		}
		self::assertSame([StructureCapabilities::KEY, StructureCapabilities::SETTINGS, StructureCapabilities::SHARE, StructureCapabilities::LINK, StructureCapabilities::ANALYSIS, StructureCapabilities::CLONE_FORM, StructureCapabilities::CLONE_QUESTION, StructureCapabilities::DELETE], $this->probe('5.4.1')->keys());
		self::assertFalse($this->probe('5.4.1')->supports('forms.other'));
	}

	/** Versions off the pins (below, between, above), unknown major and disabled app. @return void */
	public function testVersionsMajorsAndEnablement(): void {
		foreach (['5.2.10', '5.3.1', '5.5.3', '5.6.0', '6.0.0', ''] as $version) {
			self::assertFalse($this->probe($version)->supports(StructureCapabilities::KEY), $version);
		}
		self::assertFalse($this->probe('5.4.2', 32)->supports(StructureCapabilities::KEY));
		foreach ([31, 36] as $major) {
			self::assertFalse($this->probe('5.4.1', $major)->supports(StructureCapabilities::KEY), (string)$major);
		}
		self::assertFalse($this->probe('5.4.1', 35, false)->supports(StructureCapabilities::KEY));
	}

	/** A missing member reports only editing as unavailable and records a diagnostic. */
	public function testMissingMemberReportsAnEditCapabilityFailure(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with('The Forms app compatibility could not be confirmed.', ['operations' => ['edit']]);
		$probe = $this->probe('5.5.2', 35, true, static fn (string $class, string $member): bool => $member !== 'reorderOptions', $logger);
		self::assertFalse($probe->supports(StructureCapabilities::KEY));
		self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['edit']], $probe->capabilityReason());
	}

	/** The inspector reports an unavailable native update API for settings and instance access. */
	public function testMissingFormUpdateHidesSettingsAndSharing(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with('The Forms app compatibility could not be confirmed.', ['operations' => ['settings', 'share', 'link']]);
		$probe = $this->probe('5.5.2', 35, true, static fn (string $class, string $member): bool => $member !== 'updateForm', $logger);
		self::assertTrue($probe->supports(StructureCapabilities::KEY));
		self::assertFalse($probe->supports(StructureCapabilities::SETTINGS));
		self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['settings', 'share', 'link']], $probe->capabilityReason());
	}

	/** Older known Forms versions keep their other tools; an incomplete pinned API hides only sharing. */
	public function testSharingVersionAndNativeShape(): void {
		self::assertFalse($this->probe('5.5.1')->supports(StructureCapabilities::SHARE));
		$analysis = ['tools' => ['forms_summarize_submissions', 'forms_export_submissions'], 'toolReason' => 'forms_analysis_version',
			'also' => ['tools' => ['forms_clone_form', 'forms_clone_question'], 'code' => 'forms_clone_version']];
		$olderIncomplete = $this->probe('5.5.1', native: static fn (string $type, string $member): bool => $member !== 'newQuestion');
		self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['edit', 'share', 'link', 'delete']] + $analysis, $olderIncomplete->capabilityReason());
		self::assertSame(['code' => 'forms_version', 'version' => '5.5.1', 'supportedVersions' => ['5.5.2'], 'operations' => ['share', 'link', 'delete']] + $analysis,
			$this->probe('5.5.1')->capabilityReason());
		self::assertTrue($this->probe('5.5.2')->supports(StructureCapabilities::SHARE));
		self::assertTrue($this->probe('5.5.2')->supports(StructureCapabilities::LINK));
		$missing = $this->probe('5.5.2', native: static fn (string $type, string $member): bool => $member !== 'deleteShare');
		self::assertFalse($missing->supports(StructureCapabilities::SHARE));
		self::assertFalse($missing->supports(StructureCapabilities::LINK));
		self::assertTrue($missing->supports(StructureCapabilities::SETTINGS));
		self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['share', 'link']], $missing->capabilityReason());
	}

	/** Results tools require the pinned native exporter and report a tool-only reason when it is missing. */
	public function testMissingNativeExporterLeavesLegacyResultsUntouched(): void {
		self::assertTrue($this->probe('5.4.6')->supports(StructureCapabilities::ANALYSIS));
		self::assertFalse($this->probe('5.5.1')->supports(StructureCapabilities::ANALYSIS));
		$probe = $this->probe('5.5.2', native: static fn (string $class, string $member): bool => $member !== 'getSubmissionsData');
		self::assertFalse($probe->supports(StructureCapabilities::ANALYSIS));
		self::assertSame([], $probe->capabilityReason()['operations']);
		self::assertSame(['forms_summarize_submissions', 'forms_export_submissions'], $probe->capabilityReason()['tools']);
	}

	/** One absent native clone method affects only the tools that use it. */
	public function testCloneRequiresExactVersionAndMethod(): void {
		self::assertFalse($this->probe('5.5.1')->supports(StructureCapabilities::CLONE_FORM));
		self::assertFalse($this->probe('5.5.3')->supports(StructureCapabilities::CLONE_QUESTION));
		$probe = $this->probe('5.5.2', native: static fn (string $class, string $member): bool => $member !== 'newForm');
		self::assertFalse($probe->supports(StructureCapabilities::CLONE_FORM));
		self::assertTrue($probe->supports(StructureCapabilities::CLONE_QUESTION));
		self::assertSame(['tools' => ['forms_clone_form'], 'code' => 'forms_capability_unknown'], $probe->capabilityReason()['also']);
		self::assertSame([], $probe->capabilityReason()['operations']);
	}

	public function testDeletionRequiresExactPinAndNativeFolderAndUploadEvidence(): void {
		self::assertFalse($this->probe('5.5.1')->supports(StructureCapabilities::DELETE));
		self::assertTrue($this->probe('5.5.2')->supports(StructureCapabilities::DELETE));
		foreach (['deleteForm', 'findByFormId', 'removeAllForForm'] as $method) {
			$probe = $this->probe('5.5.2', native: static fn (string $class, string $member): bool => $member !== $method);
			self::assertFalse($probe->supports(StructureCapabilities::DELETE));
			self::assertTrue($probe->supports(StructureCapabilities::KEY));
			self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['delete']], $probe->capabilityReason());
		}
	}

	/** Each missing native member alone turns the probe off; an exception propagates to the registry, which fails closed. @return void */
	public function testIncompleteShapeAndException(): void {
		foreach (self::MEMBERS as $missing) {
			$probe = $this->probe('5.4.1', 35, true, static fn (string $class, string $member): bool => [$class, $member] !== $missing);
			self::assertFalse($probe->supports(StructureCapabilities::KEY), implode('::', $missing));
		}
		$probe = $this->probe('5.4.1', 35, true, static fn (): bool => throw new \RuntimeException('autoload'));
		$this->expectException(\RuntimeException::class);
		$probe->supports(StructureCapabilities::KEY);
	}

	/**
	 * @param string $version Forms version
	 * @param int $major Nextcloud major
	 * @param bool $enabled app enabled for someone
	 * @param callable|null $native introspection seam
	 * @param \Psr\Log\LoggerInterface|null $logger captures capability diagnostics
	 * @return StructureCapabilities probe
	 */
	private function probe(string $version, int $major = 35, bool $enabled = true, ?callable $native = null, ?\Psr\Log\LoggerInterface $logger = null): StructureCapabilities {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		$apps->method('isEnabledForAnyone')->willReturn($enabled);
		$apps->method('isInstalled')->willReturn($enabled);
		$apps->method('isEnabledForUser')->willReturn($enabled);
		return new StructureCapabilities($apps, $logger ?? new \Psr\Log\NullLogger(), $major, $native ?? static fn (): bool => true);
	}
}
