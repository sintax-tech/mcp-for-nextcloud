<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Mcp\Modules\Forms\Presentation\{ResultsBudget, ResultsMessages};

use OCA\Forms\Db\{Answer, AnswerMapper, Submission};
use OCA\Mcp\Modules\Forms\Presentation\FormsMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Container\ContainerInterface;

/** Calls only the common native mapper read API after access admission; exceptions never become empty arrays. */
class SubmissionReads {
	public const MAX_HEADERS = 50000;
	/** Receives the native container without resolving any app service eagerly.
	 * @param ContainerInterface $container Official app container.
	 */
	public function __construct(private ContainerInterface $container) {
	}
	/** Resolves a native mapper lazily after callers established native ACL.
	 * @param string $name Mapper short name.
	 * @return object Native mapper.
	 */
	private function mapper(string $name): object { return $this->container->get('OCA\\Forms\\Db\\' . $name); }
	/** Loads one bounded header universe, not answers, checking every native identity.
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Native own/all.
	 * @return list<array{id:int,formId:int,userId:string,timestamp:int}> Complete admitted headers.
	 */
	public function headers(int $formId, string $uid, string $mode): array {
		return $this->matchingHeaders($formId, $uid, $mode, null);
	}

	/**
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Native own/all.
	 * @param string|null $query Native submission search; null retains the original listing.
	 * @return list<array{id:int,formId:int,userId:string,timestamp:int}> Complete bounded matching set.
	 */
	public function matchingHeaders(int $formId, string $uid, string $mode, ?string $query): array {
		return $this->headerPage($formId, $uid, $mode, $query, self::MAX_HEADERS + 1, 0, ResultsMessages::universe());
	}
	/**
	 * @param int $formId Form already admitted with native permission to see all results.
	 * @param int $limit Maximum rows in this fetch.
	 * @param int $offset Native offset.
	 * @return list<array{id:int,formId:int,userId:string,timestamp:int}> Authorized headers.
	 */
	public function allPage(int $formId, int $limit, int $offset): array {
		return $this->headerPage($formId, '', 'all', null, $limit, $offset);
	}

	/**
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Native own/all.
	 * @param string|null $query Native search filter.
	 * @param int $limit Maximum native rows.
	 * @param int $offset Native offset.
	 * @param string|null $sentinelRefusal Refuse at the native limit instead of projecting the sentinel.
	 * @return list<array{id:int,formId:int,userId:string,timestamp:int}> Identity-checked headers.
	 */
	private function headerPage(int $formId, string $uid, string $mode, ?string $query, int $limit, int $offset, ?string $sentinelRefusal = null): array {
		$rows = $this->mapper('SubmissionMapper')->findByForm($formId, $mode === 'own' ? $uid : null, $query, $limit, $offset);
		if ($sentinelRefusal !== null && count($rows) >= $limit) {
			throw new ToolFailure($sentinelRefusal);
		}
		return array_map(fn ($row): array => $this->header($row, $formId, $uid, $mode), $rows);
	}

	/**
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Native own/all.
	 * @param int $limit Hard cap for the attachment search check.
	 * @return array<int,array> Complete set, or refuse to search.
	 */
	public function searchUniverse(int $formId, string $uid, string $mode, int $limit): array {
		return $this->headerPage($formId, $uid, $mode, null, $limit + 1, 0, ResultsMessages::searchLimit());
	}

	/** Resolves one native header before its answers; missing and forbidden remain indistinguishable.
	 * @param int $id Submission id.
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Current own/all.
	 * @return array{id:int,formId:int,userId:string,timestamp:int} Native header.
	 */
	public function one(int $id, int $formId, string $uid, string $mode): array {
		try { $row = $this->mapper('SubmissionMapper')->findById($id); }
		catch (DoesNotExistException $error) { throw new ToolFailure(FormsMessages::notFound(), 0, $error); }
		$header = $this->header($row, $formId, $uid, $mode);
		if ($header['id'] !== $id) { throw new ToolFailure(FormsMessages::notFound()); }
		return $header;
	}
	/** Converts a native Submission into private bounded header fields, never public serialization.
	 * @param mixed $row Expected native entity.
	 * @param int $formId Authorized form.
	 * @param string $uid Actor.
	 * @param string $mode Current own/all.
	 * @return array{id:int,formId:int,userId:string,timestamp:int} Checked identity.
	 */
	private function header(mixed $row, int $formId, string $uid, string $mode): array {
		if (!$row instanceof Submission || (int)$row->getFormId() !== $formId || ($mode === 'own' && $row->getUserId() !== $uid)) {
			throw new ToolFailure(FormsMessages::notFound());
		}
		if (!is_string($row->getUserId()) || (int)$row->getId() <= 0) { throw new \UnexpectedValueException('Invalid native header'); }
		return ['id' => (int)$row->getId(), 'formId' => $formId, 'userId' => $row->getUserId(), 'timestamp' => (int)$row->getTimestamp()];
	}
	/** Loads form-relative questions.
	 * @param int $formId Authorized form.
	 * @param bool $includeDeleted Whether to inspect the inactive schema as well.
	 * @return array Native Question entities.
	 */
	public function questions(int $formId, bool $includeDeleted = false): array { return $this->mapper('QuestionMapper')->findByForm($formId, $includeDeleted); }
	/** Reads native options of an already admitted active question.
	 * @param int $questionId Active question.
	 * @return array Native Option entities.
	 */
	public function options(int $questionId): array { return $this->mapper('OptionMapper')->findByQuestion($questionId, null); }
	/** Reads answers of one authorized header, not all submissions in the universe.
	 * @param int $submissionId Authorized selected header.
	 * @return array Native Answer entities.
	 */
	public function answers(int $submissionId): array { return $this->mapper('AnswerMapper')->findBySubmission($submissionId); }
	/**
	 * @param list<int> $ids Authorized submission IDs.
	 * @return iterable<int,list<Answer>> Native answers grouped by admitted submission, in bounded fetches.
	 */
	public function answerGroups(array $ids): iterable {
		// Five full submissions fit the 10,000-answer fetch budget.
		foreach (array_chunk($ids, intdiv(ResultsBudget::PAGE_ANSWERS, ResultsBudget::ANSWERS)) as $chunk) {
			$groups = array_fill_keys($chunk, []);
			$rows = $this->container->get(AnswerMapper::class)->findBySubmissions($chunk);
			if (count($rows) > ResultsBudget::PAGE_ANSWERS) {
				throw new ToolFailure(ResultsMessages::summaryBudget());
			}
			foreach ($rows as $answer) {
				if (!$answer instanceof Answer || !isset($groups[(int)$answer->getSubmissionId()])) {
					throw new ToolFailure(ResultsMessages::structure());
				}
				$groups[(int)$answer->getSubmissionId()][] = $answer;
			}
			yield from $groups;
		}
	}
}
