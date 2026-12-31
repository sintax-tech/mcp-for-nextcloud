<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Contacts\Reading\FormatPhoneHandler;
use OCA\Mcp\Modules\Contacts\Reading\PhoneRegion;
use OCA\Mcp\Modules\Contacts\Tools\FormatPhone;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IPhoneNumberUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** contacts_format_phone: one number in E.164, with the region it needed, or a refusal that says what is missing. */
final class FormatPhoneTest extends TestCase {
	/** What the native service answers: E.164 by number and region; the empty region is a number with its own country code. */
	private const NUMBERS = [
		'+55 11 98765-4321' => ['' => '+5511987654321', 'BR' => '+5511987654321', 'DE' => '+5511987654321'],
		'(11) 98765-4321' => ['BR' => '+5511987654321'],
		'030 123456' => ['DE' => '+4930123456'],
	];

	/** @return void the tool only reads and is the approved addition of 1.8.0 */
	public function testIsAReadTool(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$definition = FormatPhone::definition();
		self::assertSame(LegacyCatalogContract::CONTACTS_PHONE_TOOLS_1_8_0, [$definition->name => $definition->operation]);
		self::assertSame(['phone'], $definition->inputSchema['required']);
	}

	/**
	 * @param array<string, string> $arguments call
	 * @param string $locale locale the user chose, empty for none
	 * @param string $server default phone region of the server
	 * @param array{0:string, 1:string|null, 2:string|null} $expected E.164, region and where it came from
	 * @return void
	 */
	#[DataProvider('formatted')]
	public function testFormats(array $arguments, string $locale, string $server, array $expected): void {
		$answer = $this->format($arguments, $locale, $server);
		self::assertSame(['phone' => $arguments['phone'], 'e164' => $expected[0], 'region' => $expected[1], 'region_source' => $expected[2]], $answer);
	}

	/** @return array<string, array{0:array<string, string>, 1:string, 2:string, 3:array{0:string, 1:string|null, 2:string|null}}> valid calls */
	public static function formatted(): array {
		$national = ['phone' => '(11) 98765-4321'];
		$number = '+5511987654321';
		return [
			'region of the call' => [$national + ['region' => 'BR'], 'de_DE', 'DE', [$number, 'BR', 'argument']],
			'lowercase region' => [$national + ['region' => 'br'], '', '', [$number, 'BR', 'argument']],
			'locale of the user first' => [$national, 'pt_BR', 'DE', [$number, 'BR', 'profile']],
			'locale with a script' => [$national, 'pt_Latn_BR', '', [$number, 'BR', 'profile']],
			'server default' => [$national, '', 'BR', [$number, 'BR', 'server']],
			'locale without a country' => [$national, 'pt', 'BR', [$number, 'BR', 'server']],
			'locale of a region without phones' => [$national, 'en_XX', 'BR', [$number, 'BR', 'server']],
			'own country code' => [['phone' => '+55 11 98765-4321'], 'de_DE', 'DE', [$number, null, null]],
			'own country code and a region' => [['phone' => '+55 11 98765-4321', 'region' => 'DE'], '', '', [$number, null, null]],
		];
	}

	/**
	 * @param array<string, string> $arguments call
	 * @param string $server default phone region of the server
	 * @param string $said part of the refusal
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefuses(array $arguments, string $server, string $said): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage($said);
		$this->format($arguments, '', $server);
	}

	/** @return array<string, array{0:array<string, string>, 1:string, 2:string}> calls without an answer, and why */
	public static function refused(): array {
		return [
			'no region is known' => [['phone' => '(11) 98765-4321'], '', 'its region is not known'],
			'the server default is not a region' => [['phone' => '(11) 98765-4321'], 'Brasil', 'its region is not known'],
			'unknown region' => [['phone' => '(11) 98765-4321', 'region' => 'ZZ'], 'BR', '“ZZ” is unknown'],
			'number of another region' => [['phone' => '(11) 98765-4321', 'region' => 'DE'], '', 'not valid in the region DE'],
			'no digits' => [['phone' => 'abc'], 'BR', '“abc” is not valid. Check'],
			'no digits and no region' => [['phone' => 'abc'], '', '“abc” is not valid. Check'],
			'too short' => [['phone' => '12'], 'BR', 'not valid in the region BR'],
			'invalid country code' => [['phone' => '+999 1'], 'BR', 'Check the country code'],
			'invalid with a parenthesis' => [['phone' => '(+999) 1'], '', 'Check the country code'],
			'hidden characters are shown' => [['phone' => "1\u{202E}2"], 'BR', "“1\u{FFFD}2”"],
		];
	}

	/**
	 * @param array<string, string> $arguments call
	 * @param string $locale locale the user chose
	 * @param string $server default phone region of the server
	 * @return array<string, string|null> the answer
	 */
	private function format(array $arguments, string $locale, string $server): array {
		$phones = $this->createMock(IPhoneNumberUtil::class);
		$phones->method('getCountryCodeForRegion')->willReturnCallback(static fn (string $region): ?int => ['BR' => 55, 'DE' => 49][$region] ?? null);
		$phones->method('convertToStandardFormat')->willReturnCallback(
			static fn (string $input, ?string $region = null): ?string => self::NUMBERS[$input][$region ?? ''] ?? null);
		$user = $this->createMock(IUserConfig::class);
		$user->method('getValueString')->willReturnCallback(
			static fn (string $uid, string $app, string $key, string $default = ''): string => [$uid, $app, $key] === ['alice', 'core', 'locale'] ? $locale : $default);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => $key === 'default_phone_region' ? $server : $default);
		$tool = new FormatPhone(new FormatPhoneHandler($phones, new PhoneRegion($phones, $user, $config)));
		return json_decode($tool->execute($arguments, new ToolContext('alice'))['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
