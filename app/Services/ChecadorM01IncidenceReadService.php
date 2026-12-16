<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** M01-only projection over the existing, independently authorized M06 SQL reader. */
final class ChecadorM01IncidenceReadService
{
    private const PAGE_SIZE = 100;
    private const MAX_ITEMS = 2000;

    /** @var callable(Usuario,int,array,int,int):array|null */
    private $readPage;
    /** @var callable(Usuario,int):bool|null */
    private $authorizeM01;

    /** Test seams are accepted only for isolated APP_ENV=test regressions. */
    public function __construct(?callable $readPage = null, ?callable $authorizeM01 = null)
    {
        if (($readPage !== null || $authorizeM01 !== null)
            && strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: ''))) !== 'test') {
            throw new \InvalidArgumentException('M01 incidence reader overrides are restricted to isolated tests.');
        }
        $this->readPage = $readPage;
        $this->authorizeM01 = $authorizeM01;
    }

    /** @param list<int> $authorizedLocalityIds */
    public function readForWorker(
        Usuario $actor,
        int $workplaceId,
        string $localDate,
        int $workerId,
        array $authorizedLocalityIds
    ): array {
        if ($workplaceId < 1 || $workerId < 1 || !self::isCivilDate($localDate)
            || !in_array($workplaceId, $authorizedLocalityIds, true)) {
            return self::failure('not_authorized');
        }

        try {
            if ($this->authorizeM01 !== null) {
                if (!(($this->authorizeM01)($actor, $workplaceId))) return self::failure('not_authorized');
            } else {
                $sessionActor = Auth::user();
                if ($sessionActor === null || (int) ($sessionActor->id ?? 0) !== (int) ($actor->id ?? 0)
                    || (ChecadorAccessService::authorize($workplaceId)['allowed'] ?? false) !== true) {
                    return self::failure('not_authorized');
                }
            }
        } catch (Throwable) {
            return self::failure('authorization_unavailable');
        }

        $pageReader = $this->readPage ?? static function (
            Usuario $user,
            int $locality,
            array $filters,
            int $page,
            int $perPage
        ): array {
            // listForWorkplace retains the independent M06 authorizeIncidenceRead ACL.
            return (new ChecadorAdministrativeIncidenceSqlService())->listForWorkplace(
                $user,
                $locality,
                $filters,
                $page,
                $perPage,
                'start_date',
                'asc'
            );
        };
        $filters = ['worker_id' => $workerId, 'start_date' => $localDate, 'end_date' => $localDate];
        $items = [];
        $seen = [];
        $expectedTotal = null;
        $expectedPages = null;

        for ($page = 1; ; $page++) {
            if ($page > 20) return self::failure('pagination_incomplete');
            try {
                $result = $pageReader($actor, $workplaceId, $filters, $page, self::PAGE_SIZE);
            } catch (Throwable) {
                return self::failure('read_unavailable');
            }
            if (($result['ok'] ?? false) !== true || !is_array($result['data'] ?? null)) {
                $error = is_string($result['error'] ?? null) ? $result['error'] : '';
                return self::failure($error === 'permission_denied' ? 'not_authorized' : 'read_unavailable');
            }

            $data = $result['data'];
            $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
            $total = filter_var($pagination['total_records'] ?? null, FILTER_VALIDATE_INT);
            $pages = filter_var($pagination['total_pages'] ?? null, FILTER_VALIDATE_INT);
            $reportedPage = filter_var($pagination['page'] ?? null, FILTER_VALIDATE_INT);
            $reportedPerPage = filter_var($pagination['per_page'] ?? null, FILTER_VALIDATE_INT);
            if ($total === false || $pages === false || $reportedPage === false
                || $reportedPerPage !== self::PAGE_SIZE
                || $total < 0 || $pages < 0 || $reportedPage !== $page
                || $total > self::MAX_ITEMS
                || $pages !== ($total === 0 ? 0 : (int) ceil($total / self::PAGE_SIZE))
                || ($expectedTotal !== null && ($expectedTotal !== $total || $expectedPages !== $pages))) {
                return self::failure('pagination_incomplete');
            }
            $expectedTotal = $total;
            $expectedPages = $pages;
            $pageItems = $data['items'] ?? null;
            if (!is_array($pageItems)) return self::failure('pagination_incomplete');
            foreach ($pageItems as $item) {
                if (!is_array($item)
                    || (int) ($item['worker_id'] ?? 0) !== $workerId
                    || (int) ($item['workplace_id'] ?? 0) !== $workplaceId
                    || !self::isCivilDate((string) ($item['start_date'] ?? ''))
                    || !self::isCivilDate((string) ($item['end_date'] ?? ''))
                || (string) $item['start_date'] > (string) $item['end_date']
                    || (string) $item['start_date'] > $localDate
                    || (string) $item['end_date'] < $localDate
                    || !is_string($item['uuid_incidencia'] ?? null)
                    || !self::isUuid($item['uuid_incidencia'])
                    || !in_array($item['category'] ?? null, ChecadorAdministrativeIncidenceSqlService::CATEGORIES, true)
                    || !is_string($item['current_status'] ?? null)
                    || trim($item['current_status']) === ''
                    || filter_var($item['current_revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    return self::failure('persisted_data_inconsistent');
                }
                $uuid = strtolower(trim($item['uuid_incidencia']));
                if (isset($seen[$uuid])) return self::failure('persisted_data_inconsistent');
                $seen[$uuid] = true;
                $projectedIncidence = [
                    'uuid_incidencia' => $uuid,
                    'worker_id' => $workerId,
                    'workplace_id' => $workplaceId,
                    'category' => (string) ($item['category'] ?? ''),
                    'date_range' => ['start_date' => (string) $item['start_date'], 'end_date' => (string) $item['end_date']],
                    'current_status' => (string) ($item['current_status'] ?? ''),
                    'current_revision' => (int) ($item['current_revision'] ?? 0),
                ];
                if (($item['category'] ?? null) === 'AUTHORIZED_LATENESS') {
                    $scope = $item['scope'] ?? null;
                    $currentRevision = (int) ($item['current_revision'] ?? 0);
                    $revisionRows = $item['revisions'] ?? null;
                    if (!in_array($scope, ['WORKER', 'WORKPLACE'], true) || !is_array($revisionRows)) {
                        return self::failure('persisted_data_inconsistent');
                    }
                    $revisionsByNumber = [];
                    foreach ($revisionRows as $revision) {
                        if (!is_array($revision)) return self::failure('persisted_data_inconsistent');
                        $number = filter_var($revision['revision_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                        $status = $revision['status'] ?? null;
                        $policyId = $revision['policy_id'] ?? null;
                        if ($number === false || isset($revisionsByNumber[$number])
                            || !is_string($status) || trim($status) === ''
                            || ($policyId !== null && filter_var($policyId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                            return self::failure('persisted_data_inconsistent');
                        }
                        $revisionsByNumber[$number] = [
                            'revision_number' => $number,
                            'status' => $status,
                            'policy_id' => $policyId === null ? null : (int) $policyId,
                            'reason' => is_string($revision['reason'] ?? null) ? $revision['reason'] : null,
                        ];
                    }
                    $activeRevision = $revisionsByNumber[$currentRevision] ?? null;
                    $originalRevision = $revisionsByNumber[1] ?? null;
                    if (!is_array($activeRevision) || !is_array($originalRevision)
                        || $activeRevision['status'] !== $item['current_status']) {
                        return self::failure('persisted_data_inconsistent');
                    }
                    // M01 receives only the source reason and the one revision
                    // needed to validate an effective M06 lateness application.
                    $projectedIncidence['scope'] = $scope;
                    $projectedIncidence['revisions'] = [[
                        'revision_number' => $activeRevision['revision_number'],
                        'status' => $activeRevision['status'],
                        'policy_id' => $activeRevision['policy_id'],
                    ]];
                    $projectedIncidence['reason'] = $originalRevision['reason'];
                }
                $items[] = $projectedIncidence;
            }

            if ($expectedPages === 0) {
                if ($pageItems !== [] || $expectedTotal !== 0) return self::failure('pagination_incomplete');
                break;
            }
            if ($page >= $expectedPages) break;
        }

        if (count($items) !== ($expectedTotal ?? -1)) return self::failure('pagination_incomplete');
        return ['ok' => true, 'data' => ['items' => $items, 'count' => count($items), 'complete' => true]];
    }

    /**
     * Scoped bulk read over the same authorized M06 SQL reader (chunks of <= 25 workers)
     * to avoid N+1 per-worker queries on daily and weekly attendance grids.
     *
     * @param list<int> $workerIds
     * @param list<int> $authorizedLocalityIds
     * @return array{ok:bool,data?:array{by_worker:array<int,array{items:list<array<string,mixed>>,count:int,complete:bool}>},error?:array{kind:string}}
     */
    public function readForWorkers(
        Usuario $actor,
        int $workplaceId,
        string $localDate,
        array $workerIds,
        array $authorizedLocalityIds
    ): array {
        return $this->readForWorkersInRange($actor, $workplaceId, $localDate, $localDate, $workerIds, $authorizedLocalityIds);
    }

    /**
     * Scoped bulk read over the same authorized M06 SQL reader for an inclusive
     * civil-date range (chunks of <= 25 workers). Preserves multi-day incidences
     * overlapping any day in [$startDate, $endDate] and identical fail-closed semantics.
     *
     * @param list<int> $workerIds
     * @param list<int> $authorizedLocalityIds
     * @return array{ok:bool,data?:array{by_worker:array<int,array{items:list<array<string,mixed>>,count:int,complete:bool}>},error?:array{kind:string}}
     */
    public function readForWorkersInRange(
        Usuario $actor,
        int $workplaceId,
        string $startDate,
        string $endDate,
        array $workerIds,
        array $authorizedLocalityIds
    ): array {
        if ($workplaceId < 1 || !self::isCivilDate($startDate) || !self::isCivilDate($endDate) || $endDate < $startDate
            || !in_array($workplaceId, $authorizedLocalityIds, true)) {
            return self::failure('not_authorized');
        }
        $normalizedIds = [];
        foreach ($workerIds as $rawId) {
            $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) return self::failure('not_authorized');
            $normalizedIds[$id] = $id;
        }
        if ($normalizedIds === []) {
            return ['ok' => true, 'data' => ['by_worker' => []]];
        }

        try {
            if ($this->authorizeM01 !== null) {
                if (!(($this->authorizeM01)($actor, $workplaceId))) return self::failure('not_authorized');
            } else {
                $sessionActor = Auth::user();
                if ($sessionActor === null || (int) ($sessionActor->id ?? 0) !== (int) ($actor->id ?? 0)
                    || (ChecadorAccessService::authorize($workplaceId)['allowed'] ?? false) !== true) {
                    return self::failure('not_authorized');
                }
            }
        } catch (Throwable) {
            return self::failure('authorization_unavailable');
        }

        $sqlService = $this->readPage === null ? new ChecadorAdministrativeIncidenceSqlService() : null;
        $pageReader = $this->readPage ?? static function (
            Usuario $user,
            int $locality,
            array $filters,
            int $page,
            int $perPage
        ) use ($sqlService): array {
            return $sqlService->listForWorkplace($user, $locality, $filters, $page, $perPage, 'start_date', 'asc');
        };

        $byWorker = [];
        foreach ($normalizedIds as $id) {
            $byWorker[$id] = ['items' => [], 'count' => 0, 'complete' => true];
        }

        foreach (array_chunk(array_values($normalizedIds), 25) as $chunk) {
            $chunkLookup = array_fill_keys($chunk, true);
            $filters = ['worker_ids' => $chunk, 'start_date' => $startDate, 'end_date' => $endDate];
            $seen = [];
            $chunkCount = 0;
            $expectedTotal = null;
            $expectedPages = null;

            for ($page = 1; ; $page++) {
                if ($page > 20) return self::failure('pagination_incomplete');
                try {
                    $result = $pageReader($actor, $workplaceId, $filters, $page, self::PAGE_SIZE);
                } catch (Throwable) {
                    return self::failure('read_unavailable');
                }
                if (($result['ok'] ?? false) !== true || !is_array($result['data'] ?? null)) {
                    $error = is_string($result['error'] ?? null) ? $result['error'] : '';
                    return self::failure($error === 'permission_denied' ? 'not_authorized' : 'read_unavailable');
                }

                $data = $result['data'];
                $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
                $total = filter_var($pagination['total_records'] ?? null, FILTER_VALIDATE_INT);
                $pages = filter_var($pagination['total_pages'] ?? null, FILTER_VALIDATE_INT);
                $reportedPage = filter_var($pagination['page'] ?? null, FILTER_VALIDATE_INT);
                $reportedPerPage = filter_var($pagination['per_page'] ?? null, FILTER_VALIDATE_INT);
                if ($total === false || $pages === false || $reportedPage === false
                    || $reportedPerPage !== self::PAGE_SIZE
                    || $total < 0 || $pages < 0 || $reportedPage !== $page
                    || $total > self::MAX_ITEMS
                    || $pages !== ($total === 0 ? 0 : (int) ceil($total / self::PAGE_SIZE))
                    || ($expectedTotal !== null && ($expectedTotal !== $total || $expectedPages !== $pages))) {
                    return self::failure('pagination_incomplete');
                }
                $expectedTotal = $total;
                $expectedPages = $pages;
                $pageItems = $data['items'] ?? null;
                if (!is_array($pageItems)) return self::failure('pagination_incomplete');

                foreach ($pageItems as $item) {
                    $itemWorkerId = is_array($item) ? (int) ($item['worker_id'] ?? 0) : 0;
                    if (!is_array($item)
                        || !isset($chunkLookup[$itemWorkerId])
                        || (int) ($item['workplace_id'] ?? 0) !== $workplaceId
                        || !self::isCivilDate((string) ($item['start_date'] ?? ''))
                        || !self::isCivilDate((string) ($item['end_date'] ?? ''))
                        || (string) $item['start_date'] > (string) $item['end_date']
                        || (string) $item['start_date'] > $endDate
                        || (string) $item['end_date'] < $startDate
                        || !is_string($item['uuid_incidencia'] ?? null)
                        || !self::isUuid($item['uuid_incidencia'])
                        || !in_array($item['category'] ?? null, ChecadorAdministrativeIncidenceSqlService::CATEGORIES, true)
                        || !is_string($item['current_status'] ?? null)
                        || trim($item['current_status']) === ''
                        || filter_var($item['current_revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                        return self::failure('persisted_data_inconsistent');
                    }
                    $uuid = strtolower(trim($item['uuid_incidencia']));
                    if (isset($seen[$uuid])) return self::failure('persisted_data_inconsistent');
                    $seen[$uuid] = true;
                    $projectedIncidence = [
                        'uuid_incidencia' => $uuid,
                        'worker_id' => $itemWorkerId,
                        'workplace_id' => $workplaceId,
                        'category' => (string) ($item['category'] ?? ''),
                        'date_range' => ['start_date' => (string) $item['start_date'], 'end_date' => (string) $item['end_date']],
                        'current_status' => (string) ($item['current_status'] ?? ''),
                        'current_revision' => (int) ($item['current_revision'] ?? 0),
                    ];
                    if (($item['category'] ?? null) === 'AUTHORIZED_LATENESS') {
                        $scope = $item['scope'] ?? null;
                        $currentRevision = (int) ($item['current_revision'] ?? 0);
                        $revisionRows = $item['revisions'] ?? null;
                        if (!in_array($scope, ['WORKER', 'WORKPLACE'], true) || !is_array($revisionRows)) {
                            return self::failure('persisted_data_inconsistent');
                        }
                        $revisionsByNumber = [];
                        foreach ($revisionRows as $revision) {
                            if (!is_array($revision)) return self::failure('persisted_data_inconsistent');
                            $number = filter_var($revision['revision_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                            $status = $revision['status'] ?? null;
                            $policyId = $revision['policy_id'] ?? null;
                            if ($number === false || isset($revisionsByNumber[$number])
                                || !is_string($status) || trim($status) === ''
                                || ($policyId !== null && filter_var($policyId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                                return self::failure('persisted_data_inconsistent');
                            }
                            $revisionsByNumber[$number] = [
                                'revision_number' => $number,
                                'status' => $status,
                                'policy_id' => $policyId === null ? null : (int) $policyId,
                                'reason' => is_string($revision['reason'] ?? null) ? $revision['reason'] : null,
                            ];
                        }
                        $activeRevision = $revisionsByNumber[$currentRevision] ?? null;
                        $originalRevision = $revisionsByNumber[1] ?? null;
                        if (!is_array($activeRevision) || !is_array($originalRevision)
                            || $activeRevision['status'] !== $item['current_status']) {
                            return self::failure('persisted_data_inconsistent');
                        }
                        $projectedIncidence['scope'] = $scope;
                        $projectedIncidence['revisions'] = [[
                            'revision_number' => $activeRevision['revision_number'],
                            'status' => $activeRevision['status'],
                            'policy_id' => $activeRevision['policy_id'],
                        ]];
                        $projectedIncidence['reason'] = $originalRevision['reason'];
                    }
                    $byWorker[$itemWorkerId]['items'][] = $projectedIncidence;
                    $byWorker[$itemWorkerId]['count']++;
                    $chunkCount++;
                }

                if ($expectedPages === 0) {
                    if ($pageItems !== [] || $expectedTotal !== 0) return self::failure('pagination_incomplete');
                    break;
                }
                if ($page >= $expectedPages) break;
            }
            if ($chunkCount !== ($expectedTotal ?? -1)) return self::failure('pagination_incomplete');
        }

        return ['ok' => true, 'data' => ['by_worker' => $byWorker]];
    }

    private static function isCivilDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d') === $date
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []);
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1;
    }

    /** @return array{ok:false,error:array{kind:string}} */
    private static function failure(string $kind): array
    {
        return ['ok' => false, 'error' => ['kind' => $kind]];
    }
}
