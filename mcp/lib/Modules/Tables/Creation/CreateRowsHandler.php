<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages, BatchReceipt};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Integration\RowBatchLock;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, RowWriteMessages, TablesMessages, TablesText};
use OCA\Mcp\Modules\Tables\Writing\{RowAccessRevoked, RowCellRefusal, RowValueConflict, RowWritePlan, RowWritePrepared, RowWriteRequest, RowWriter, TablesSharedGuard};
use Psr\Log\LoggerInterface;

/**
 * Creates an approved list of rows in one table or view, one after the other, while no other list writes that table. The
 * total of rows is compared once, before the first write; from then on, right before its own write, every row needs the MCP
 * grant and scope as stored at that moment, and passes the checks of a single creation again. A value Tables does not take leaves out that row only; anything about the table, the
 * view or an unconfirmed write ends the call, and the receipt says what was done.
 */
final class CreateRowsHandler {
	/**
	 * @param RenewedAdmission $admission grant and scope, read again before each row
	 * @param CreateRowsPlan $plans checked rows and their approved state
	 * @param CreateRowsCheck $check checks of one row, repeated before its write
	 * @param RowWritePlan $targets the table or view as a receipt shows it
	 * @param RowWriter $writer the write of tables_create_row
	 * @param RowBatchLock $lock one list at a time per table
	 * @param BatchClock $clock time one call may use
	 * @param LoggerInterface $logger class and code of an unexpected failure, never its message
	 */
	public function __construct(
		private RenewedAdmission $admission,
		private CreateRowsPlan $plans,
		private CreateRowsCheck $check,
		private RowWritePlan $targets,
		private RowWriter $writer,
		private RowBatchLock $lock,
		private BatchClock $clock,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> MCP batch receipt, or the request to confirm a table of somebody else
	 * @throws PlanChanged when the approved state is gone and nothing was written
	 * @throws ToolFailure when the list is refused and nothing was written
	 */
	public function handle(array $arguments, string $userId): array {
		$end = $this->clock->start();
		$requests = CreateRowsRequest::of($arguments);
		PlanState::require($arguments);
		return $this->lock->run($this->plans->tableId($requests, $userId), function () use ($arguments, $requests, $userId, $end): array {
			$approved = $this->plans->build($requests, $userId);
			if (!PlanState::matches($approved['plan'][PlanState::ARGUMENT], $arguments)) {
				throw new PlanChanged(CreateRowsPlan::replacing($approved['plan']));
			}
			return TablesSharedGuard::confirm($approved['rows'][0]['prepared'], $approved['plan']['target'])
				?? $this->create($approved, $requests, $userId, $end);
		});
	}

	/**
	 * @param array<string, mixed> $approved the plan and its checked rows
	 * @param non-empty-list<RowWriteRequest> $requests the same rows, to plan again
	 * @param string $userId authenticated user UID
	 * @param float $end when the call has to be over
	 * @return array<string, mixed> MCP batch receipt
	 */
	private function create(array $approved, array $requests, string $userId, float $end): array {
		$receipt = new BatchReceipt($approved['labels']);
		$cause = null;
		$differs = false;
		foreach ($approved['rows'] as $index => $row) {
			$cause = $this->clock->allowsAnother($end) ? $this->row($index, $row, $userId, $receipt, $differs) : new ToolFailure(BatchMessages::nothingInTime());
			if ($cause !== null) {
				break;
			}
		}
		if ($cause !== null) {
			if ($receipt->untouched()) {
				throw $cause instanceof RowTargetChanged ? new PlanChanged(CreateRowsPlan::replacing($this->plans->build($requests, $userId)['plan'])) : $cause;
			}
			$receipt->stop($this->reason($cause));
		}
		$first = $approved['rows'][0]['prepared'];
		// A stop for any other reason may mean the user lost the table: the receipt then keeps only what this call did.
		$shown = $cause === null || $cause instanceof UncertainWriteFailure || $cause->getMessage() === BatchMessages::nothingInTime();
		$notes = [...CreateRowsPlan::notes($first), ...($differs ? [RowWriteMessages::differs()] : [])];
		$facts = $receipt->toArray(($shown ? ['title' => TablesText::display($approved['name']), 'target' => $this->targets->target($first)] : [])
			+ ($differs ? ['outcome' => 'stored_differs'] : []) + ($notes === [] ? [] : ['notes' => $notes])) + ['notice' => TablesMessages::UNTRUSTED_NOTICE];
		return ToolResult::structured(ToolResult::encode($facts), $facts);
	}

	/**
	 * @param int $index position of the row
	 * @param array{request:RowWriteRequest, prepared:RowWritePrepared, state:string} $row approved row
	 * @param string $userId authenticated user UID
	 * @param BatchReceipt $receipt record of the call
	 * @param bool $differs set when Tables kept another value than the plan showed
	 * @return \Throwable|null why no further row may start, null to go on
	 */
	private function row(int $index, array $row, string $userId, BatchReceipt $receipt, bool &$differs): ?\Throwable {
		try {
			if (!$this->admission->admits($userId, 'tables', 'create', [(string)$row['prepared']->target->tableId])) {
				return new RowAccessRevoked(RowBatchMessages::accessChanged());
			}
			$ready = $this->check->row($row['request'], $userId);
			if (!hash_equals($row['state'], $ready['state'])) {
				return new RowTargetChanged();
			}
			$written = $this->writer->write($ready['prepared'], $userId);
			if ($written['rowId'] < 1) {
				throw new UncertainWriteFailure(RowWriteMessages::createUncertain());
			}
		} catch (RowValueConflict $conflict) {
			$receipt->failed($index, $conflict->getMessage());
			return null;
		} catch (UncertainWriteFailure $failure) {
			$receipt->uncertain($index, $failure->getMessage());
			return $failure;
		} catch (RowCellRefusal) {
			// The approved cells fitted the approved columns, so a column changed.
			return new RowTargetChanged();
		} catch (\Throwable $failure) {
			return $failure;
		}
		$differs = $differs || $written['differs'];
		$receipt->applied($index, ['rowId' => $written['rowId']] + ($written['differs'] ? ['cells' => $written['cells']] : []));
		return null;
	}

	/** @param \Throwable $cause what ended the call @return string client-safe reason; an unexpected failure is logged without its message */
	private function reason(\Throwable $cause): string {
		if ($cause instanceof UncertainWriteFailure) {
			return RowBatchMessages::stoppedUncertain();
		}
		if ($cause instanceof RowAccessRevoked) {
			return RowBatchMessages::accessChanged();
		}
		if ($cause instanceof PolicyUnavailable) {
			return RowBatchMessages::policyUnavailable();
		}
		if ($cause instanceof ToolFailure) {
			return $cause->getMessage() === BatchMessages::nothingInTime() ? BatchMessages::timeUp() : $cause->getMessage();
		}
		$this->logger->warning('Creating a list of rows stopped', ['app' => 'mcp', 'exception_class' => $cause::class, 'code' => $cause->getCode()]);
		return TablesMessages::failed();
	}
}
