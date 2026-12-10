<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\{PlanCard, WriteCardResult};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\{Calendar\CalendarModule, Mail\MailModule, Tasks\TasksModule};
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriteReceiptPresentationContractTest extends TestCase {
	/** @return iterable<array{string, string, string, string, string, string, string, string, string}> receipt locale and expected display labels */
	public static function languages(): iterable {
		yield 'en' => ['en', 'When', 'Priority', 'high priority', 'Progress', 'Categories', 'Starts', 'Completed at', 'Saved in Sent'];
		yield 'pt_BR' => ['pt_BR', 'Quando', 'Prioridade', 'prioridade alta', 'Progresso', 'Categorias', 'Início', 'Concluída em', 'Salvo em Enviados'];
		yield 'es' => ['es', 'Cuándo', 'Prioridad', 'prioridad alta', 'Progreso', 'Categorías', 'Comienza', 'Completada el', 'Guardado en Enviados'];
		yield 'de' => ['de', 'Wann', 'Priorität', 'hohe Priorität', 'Fortschritt', 'Kategorien', 'Beginnt', 'Abgeschlossen am', 'Unter Gesendet gespeichert'];
	}

	protected function tearDown(): void {
		Translator::reset();
	}

	/**
	 * @param string $locale receipt locale
	 * @param string $when Calendar interval label
	 * @param string $priority priority label
	 * @param string $priorityValue human-readable priority
	 * @param string $progress progress label
	 * @param string $categories categories label
	 * @param string $starts task start label
	 * @param string $completed task completion label
	 * @param string $saved Mail filing label
	 */
	#[DataProvider('languages')]
	public function testCalendarTasksAndMailReceiptFieldsAreLocalized(string $locale, string $when, string $priority, string $priorityValue,
		string $progress, string $categories, string $starts, string $completed, string $saved): void {
		Translator::use(new JsonL10n($locale));
		$builder = new ModuleBuilder($this);
		$calendar = WriteCardResult::receipt(ToolResult::json([
			'summary' => 'Workshop', 'start' => '2026-03-12T12:00:00.000Z', 'end' => '2026-03-12T13:00:00.000Z',
			'timeZone' => 'America/Sao_Paulo', 'status' => 204,
		]), 'calendar_create_event', true, $builder->build(CalendarModule::class));
		$fields = array_column($calendar['structuredContent'][PlanCard::KEY]['rows'], 'text', 'label');
		self::assertMatchesRegularExpression('/\b0?9:00.*\b10:00/u', $fields[$when]);
		self::assertStringContainsString('America/Sao_Paulo', $fields[$when]);
		self::assertStringNotContainsString('12:00', $fields[$when]);
		self::assertStringNotContainsString('204', json_encode($fields));

		$task = WriteCardResult::receipt(ToolResult::json([
			'summary' => 'Workshop', 'priority' => 2, 'percentComplete' => 35, 'categories' => ['Team', 'Workshop'],
			'start' => '2026-03-12T12:00:00.000Z', 'completed' => '2026-03-12T13:00:00.000Z',
			'timeZone' => 'America/Sao_Paulo', 'status' => 'NEEDS-ACTION',
		]), 'tasks_edit_task', true, $builder->build(TasksModule::class));
		$fields = array_column($task['structuredContent'][PlanCard::KEY]['rows'], 'text', 'label');
		self::assertSame($priorityValue, $fields[$priority]);
		self::assertSame('35%', $fields[$progress]);
		self::assertSame('"Team", "Workshop"', $fields[$categories]);
		self::assertMatchesRegularExpression('/\b0?9:00/u', $fields[$starts]);
		self::assertMatchesRegularExpression('/\b10:00/u', $fields[$completed]);
		self::assertStringNotContainsString('NEEDS-ACTION', json_encode($fields));

		$mail = WriteCardResult::receipt(ToolResult::json([
			'draftId' => 60, 'outcome' => 'sent', 'copiedToSent' => true,
		]), 'mail_send_draft', true, $builder->build(MailModule::class));
		$fields = array_column($mail['structuredContent'][PlanCard::KEY]['rows'], 'text', 'label');
		self::assertSame([$saved => Translator::t('yes')], $fields);
	}
}
