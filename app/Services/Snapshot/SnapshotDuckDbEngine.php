<?php

namespace App\Services\Snapshot;

use App\Services\CustomersList\ActiveCustomers;
use App\Services\CustomersList\BillingValue;
use App\Services\CustomersList\FailureSubcategories;
use App\Services\CustomersList\FilterCriteria;
use App\Services\CustomersList\PostpaidSegmentations;
use App\Services\CustomersList\PrepaidRecency;
use App\Services\CustomersList\PrepaidSegmentations;
use App\Services\CustomersList\QueryBuilder;

/**
 * The dashboard's production SnapshotQueryEngine: SQL over the version's
 * DuckDB index (SnapshotIndex) — same answers as SnapshotScanEngine, the
 * PHP reference, on the same file (parity tests), 20–100× faster.
 *
 * Every filter value reaching SQL has been validated against the version's
 * own values (FilterCriteria / AllowedValues) and is still quoted by
 * DuckDb::literal(); dates come from FilterCriteria as DateTimeImmutable;
 * the free-text search is matched with contains() — no LIKE, no wildcard;
 * column names only ever come from this class's constants.
 *
 * The index holds every row of the file; where() always restricts STATUS to
 * FilterCriteria::effectiveStatuses(), so every query — the unfiltered
 * reference and the filter options included — covers ActiveCustomers only.
 */
final class SnapshotDuckDbEngine implements SnapshotQueryEngine
{

    /** @var array<string, true> columns the version's index holds */
    private array $columns;

    /** The version carries both PrepaidRecency columns (source columns 29-30). */
    private bool $hasRecency;

    /**
     * @param bool $contractUniqueNumeric verified for this version when its
     *        index was built (SnapshotIndex): every CONTRACT is a distinct
     *        number. Then "distinct contracts" are simply rows and CONTRACT
     *        alone orders rows totally — same answers, ~6× cheaper KPIs.
     *        False (or unknown): the exact COUNT(DISTINCT) / text tie-break SQL.
     * @param bool $indexHasFailure the index was built with FailureSubcategories::COLUMN.
     *        False: an older index, whose SEGMENTATION still holds the former labels.
     */
    public function __construct(
        private readonly ActiveSnapshot $snapshot,
        private readonly DuckDb $duckdb,
        private readonly string $database,
        private readonly bool $contractUniqueNumeric = false,
        private readonly bool $indexHasFailure = false,
    ) {
        $header        = (string) ($snapshot->meta['header'] ?? '');
        $this->columns    = array_fill_keys($header !== '' ? explode($snapshot->delimiter(), $header) : [], true);
        $this->hasRecency = PrepaidRecency::availableIn(array_keys($this->columns));
    }

    public function version(): string
    {
        return $this->snapshot->id;
    }

    public function snapshot(): ActiveSnapshot
    {
        return $this->snapshot;
    }

    /**
     * The index, as every query must see it: the former segment values
     * translated, and FailureSubcategories::COLUMN on every row whatever the index.
     */
    private function table(): string
    {
        // ActiveSnapshot::reader() twin: LEGACY, then a blank PREPAID segment -> BLANK_TO.
        $segment    = self::translated('SEGMENTATION', PostpaidSegmentations::ALL_LEGACY, false);
        $translated = "CASE WHEN trim(METER) = " . DuckDb::literal(PrepaidSegmentations::METER)
            . " AND trim(COALESCE({$segment}, '')) = '' THEN " . DuckDb::literal(PrepaidSegmentations::BLANK_TO)
            . " ELSE {$segment} END AS SEGMENTATION"
            . ', ' . self::translated('SEGMENT_RFM_2', PrepaidSegmentations::LEGACY);

        if ($this->indexHasFailure) {
		    $failureNormalized = "TRIM(COALESCE("
			            . FailureSubcategories::COLUMN
				            . ", '')) AS "
					            . FailureSubcategories::COLUMN;

		        return "(SELECT * REPLACE ({$translated}, {$failureNormalized}) FROM "
				        . SnapshotIndex::TABLE . ')';
	}

        $failure = '';
        foreach (FailureSubcategories::LEGACY as $from => $to) {
            $failure .= ' WHEN ' . DuckDb::literal($from) . ' THEN ' . DuckDb::literal($to);
        }

        return "(SELECT * REPLACE ({$translated}), CASE SEGMENTATION{$failure} ELSE '' END AS " . FailureSubcategories::COLUMN
            . ' FROM ' . SnapshotIndex::TABLE . ')';
    }

    /** @param array<string, string> $map */
    private static function translated(string $column, array $map, bool $alias = true): string
    {
        $case = '';
        foreach ($map as $from => $to) {
            $case .= ' WHEN ' . DuckDb::literal($from) . ' THEN ' . DuckDb::literal($to);
        }

        return "(CASE {$column}{$case} ELSE {$column} END)" . ($alias ? " AS {$column}" : '');
    }

    public function count(FilterCriteria $criteria, string $search = ''): int
    {
        $rows = $this->run('SELECT COUNT(*) AS n FROM ' . $this->table() . $this->where($criteria, $search));

        return (int) ($rows[0]['n'] ?? 0);
    }

    public function kpis(FilterCriteria $criteria, array $meteredMeters): array
    {
        return self::kpiRow($this->run($this->kpiSql($criteria, $meteredMeters))[0] ?? []);
    }

    public function summary(FilterCriteria $criteria, array $meteredMeters): array
    {
        // KPIs and the four charts in ONE DuckDB process, rows tagged by q.
        $rows = $this->run("SELECT 'kpi' AS q, * FROM (" . $this->kpiSql($criteria, $meteredMeters) . ");\n"
            . "SELECT 'dist' AS q, * FROM (" . $this->distributionSql($criteria) . ')');

        $kpi  = [];
        $dist = [];
        foreach ($rows as $r) {
            if ($r['q'] === 'kpi') {
                $kpi = $r;
            } else {
                $dist[] = $r;
            }
        }

        return ['kpis' => self::kpiRow($kpi), 'distributions' => $this->distributionRows($dist)];
    }

    /** One scan for every KPI (contracts counted distinctly — see $contractUniqueNumeric). */
    private function kpiSql(FilterCriteria $criteria, array $meteredMeters): string
    {
        $active  = $this->list(ActiveCustomers::STATUSES);
        $metered = $this->list($meteredMeters);

        return 'SELECT
                ' . $this->contracts('TRUE') . ' AS total,
                ' . $this->contracts('STATUS IN (' . $active . ')') . ' AS actifs,
                ' . $this->contracts('METER IN (' . $metered . ')') . ' AS avec_compteur,
                ' . $this->contracts('contains(upper(NUI_QC), \'CORRECT\')') . ' AS nui_correct,
                COALESCE(SUM(CASE WHEN trim(PHONE_NUMBERS) <> \'\' OR trim(E_MAIL) <> \'\' THEN 1 ELSE 0 END), 0) AS contact_ok
            FROM ' . $this->table() . $this->where($criteria);
    }

    /** COUNT(DISTINCT CONTRACT) of the rows meeting $condition. */
    private function contracts(string $condition): string
    {
        return $this->contractUniqueNumeric
            ? "COUNT(*) FILTER (WHERE {$condition})"
            : "COUNT(DISTINCT CASE WHEN {$condition} THEN CONTRACT END)";
    }

    /** @param array<string, mixed> $row */
    private static function kpiRow(array $row): array
    {
        return [
            'total'        => (int) ($row['total'] ?? 0),
            'actifs'       => (int) ($row['actifs'] ?? 0),
            'avecCompteur' => (int) ($row['avec_compteur'] ?? 0),
            'nuiCorrect'   => (int) ($row['nui_correct'] ?? 0),
            'contactOk'    => (int) ($row['contact_ok'] ?? 0),
        ];
    }

    public function reference(): array
    {
        $row = $this->run('SELECT ' . $this->contracts('TRUE') . ' AS total,
                ' . $this->contracts('trim(NUI_QC) <> \'\'') . ' AS nui
            FROM ' . $this->table() . $this->where(FilterCriteria::none()))[0] ?? [];

        return ['totalClients' => (int) ($row['total'] ?? 0), 'totalNui' => (int) ($row['nui'] ?? 0)];
    }

    public function distributions(FilterCriteria $criteria): array
    {
        return $this->distributionRows($this->run($this->distributionSql($criteria)));
    }

    /**
     * One scan for every chart (GROUPING SETS, as the Oracle query did) -
     * the PREPAID recency classes included when the version carries them:
     * same rows, same filters, no extra query.
     */
    private function distributionSql(FilterCriteria $criteria): string
    {
        $failure = FailureSubcategories::COLUMN;
        $source  = $this->table() . $this->where($criteria);
        $dim     = "ELSE 'failure'";
        $val     = "COALESCE(REGION, STATUS, SEGMENTATION, METER, {$failure})";
        $sets    = "(REGION), (STATUS), (SEGMENTATION), (METER), ({$failure})";
        if ($this->hasRecency) {
            $source = '(SELECT *, ' . PrepaidRecency::sqlCase() . ' AS __recency FROM ' . $source . ')';
            $dim    = "WHEN GROUPING({$failure}) = 0 THEN 'failure' ELSE 'recency'";
            $val    = "COALESCE(REGION, STATUS, SEGMENTATION, METER, {$failure}, __recency)";
            $sets  .= ', (__recency)';
        }

        return "SELECT
                CASE WHEN GROUPING(REGION) = 0 THEN 'region'
                     WHEN GROUPING(STATUS) = 0 THEN 'status'
                     WHEN GROUPING(SEGMENTATION) = 0 THEN 'segmentation'
                     WHEN GROUPING(METER) = 0 THEN 'meterType'
                     {$dim} END AS dim,
                {$val} AS val,
                COUNT(*) AS n
            FROM {$source}
            GROUP BY GROUPING SETS ({$sets})";
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * recency: rows per PrepaidRecency class (PREPAID rows only), null when
     * the version does not carry the columns.
     */
    private function distributionRows(array $rows): array
    {
        $out = ['region' => [], 'status' => [], 'segmentation' => [], 'meterType' => [], 'failure' => [], 'recency' => $this->hasRecency ? [] : null];
        foreach ($rows as $r) {
            $out[$r['dim']][(string) $r['val']] = (int) $r['n'];
        }
        unset($out['failure']['']); // every row outside the 6 Défaillant profile
        if ($out['recency'] !== null) {
            unset($out['recency']['']); // every non-PREPAID row
        }

        return $out;
    }

    public function segmentationCounts(FilterCriteria $criteria): array
    {
        $out = [];
        foreach ($this->run('SELECT SEGMENTATION AS val, COUNT(*) AS n FROM ' . $this->table() . $this->where($criteria) . ' GROUP BY SEGMENTATION') as $r) {
            $out[(string) $r['val']] = (int) $r['n'];
        }

        return $out;
    }

    public function filterOptions(): array
    {
        $scope = $this->where(FilterCriteria::none());
        $flat  = [];
        foreach (SnapshotFilterOptions::flatColumns(array_keys($this->columns)) as $key => $column) {
            $flat[] = "SELECT 'flat' AS q, " . DuckDb::literal($key) . " AS k, \"{$column}\" AS val, COUNT(*) AS n FROM " . $this->table()
                . $scope . " AND \"{$column}\" <> '' GROUP BY \"{$column}\"";
        }

        $rows = $this->run(implode("\nUNION ALL\n", $flat) . ";\n"
            . "SELECT 'geo' AS q, REGION AS r, DIVISION AS d, AGENCE AS a, COUNT(*) AS n FROM " . $this->table() . $scope . " GROUP BY REGION, DIVISION, AGENCE;\n"
            . "SELECT 'dates' AS q, strftime(MIN(DATE_AB), '%Y-%m-%d') AS mn, strftime(MAX(DATE_AB), '%Y-%m-%d') AS mx FROM " . $this->table() . $scope);

        $values = [];
        $geo    = [];
        $min    = null;
        $max    = null;
        foreach ($rows as $row) {
            if ($row['q'] === 'flat') {
                $values[$row['k']][(string) $row['val']] = (int) $row['n'];
            } elseif ($row['q'] === 'geo') {
                // Several raw blanks may share one "Non renseigné" label.
                $key       = SnapshotFilterOptions::label((string) $row['r']) . "\0" . SnapshotFilterOptions::label((string) $row['d']) . "\0" . SnapshotFilterOptions::label((string) $row['a']);
                $geo[$key] = ($geo[$key] ?? 0) + (int) $row['n'];
            } else {
                $min = $row['mn'] ?? null;
                $max = $row['mx'] ?? null;
            }
        }

        return SnapshotFilterOptions::build($values, $geo, $min, $max);
    }

    public function page(FilterCriteria $criteria, string $search, ?string $sort, string $dir, int $offset, int $limit): array
    {
        $sort = in_array($sort, QueryBuilder::SORTABLE, true) ? $sort : 'CONTRACT';
        if (! isset($this->columns[$sort])) {
            $sort = 'CONTRACT'; // an optional column this version does not carry (BillingValue)
        }
        $desc = strtolower($dir) === 'desc';

        $select = [];
        foreach (QueryBuilder::ALL_COLUMNS as $column) {
            if (! isset($this->columns[$column])) {
                $select[] = "'' AS \"{$column}\""; // not carried by this snapshot (XCOORD / YCOORD)
            } elseif (in_array($column, SnapshotSort::DATE_COLUMNS, true)) {
                $select[] = "strftime(\"{$column}\", '%Y-%m-%d') AS \"{$column}\"";
            } else {
                $select[] = "\"{$column}\"";
            }
        }

        $rows = $this->run('SELECT ' . implode(', ', $select) . ' FROM ' . $this->table() . $this->where($criteria, $search)
            . ' ORDER BY ' . $this->orderBy($sort, $desc)
            . ' LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset));

        return array_map(static function (array $r): array {
            $row = [];
            foreach (QueryBuilder::ALL_COLUMNS as $column) {
                $value        = $r[$column] ?? null;
                $row[$column] = $value === null ? null : (string) $value;
            }

            return $row;
        }, $rows);
    }

    /** ORDER BY of SnapshotSort::compare(), tie broken by CONTRACT ascending. */
    private function orderBy(string $sort, bool $desc): string
    {
        $dir   = $desc ? 'DESC NULLS FIRST' : 'ASC NULLS LAST';
        // CONTRACT distinct numbers (verified at build): __contract_n alone is a total order.
        $byContract = static fn (string $d): array => ["__contract_n {$d}", "CONTRACT {$d}"];
        $exprs = match ($sort) {
            'CONTRACT' => $this->contractUniqueNumeric ? ["__contract_n {$dir}"] : $byContract($dir),
            'COD_CLI'  => ["__cod_cli_n {$dir}", "COD_CLI {$dir}"],
            // Signed whole FCFA; blank / unreadable = NULL (SnapshotSort::compare, BillingValue::amount).
            BillingValue::AMOUNT_COLUMN => ["CASE WHEN regexp_full_match(trim(\"{$sort}\"), '-?[0-9]{1,15}') THEN TRY_CAST(trim(\"{$sort}\") AS BIGINT) END {$dir}"],
            default    => ["\"{$sort}\" {$dir}"],
        };
        if ($sort !== 'CONTRACT') {
            $exprs = array_merge($exprs, $this->contractUniqueNumeric ? ['__contract_n ASC'] : $byContract('ASC NULLS LAST'));
        }

        return implode(', ', $exprs);
    }

    /** WHERE of RowMatcher (+ SnapshotSort's search) — never empty: STATUS is always restricted. */
    private function where(FilterCriteria $c, string $search = ''): string
    {
        $conds = [];
        foreach (RowMatcher::LIST_FILTERS as $column => $property) {
            $values = $property === 'statuses' ? $c->effectiveStatuses() : $c->{$property};
            if ($values !== []) {
                $conds[] = "\"{$column}\" IN (" . $this->list($values) . ')';
            }
        }
        if ($c->hasContact !== null) {
            $conds[] = QueryBuilder::contactCondition($c->hasContact);
        }
        if ($c->failureSubcategories !== []) {
            $conds[] = FailureSubcategories::COLUMN . ' IN (' . $this->list($c->failureSubcategories) . ')';
        }
        if ($c->values !== []) {
            // RowMatcher twin: a version without the column matches no row.
            $conds[] = isset($this->columns[BillingValue::SEGMENT_COLUMN])
                ? 'trim(' . BillingValue::SEGMENT_COLUMN . ') IN (' . $this->list($c->values) . ')'
                : 'FALSE';
        }
        if ($c->dateFrom !== null) {
            $conds[] = 'DATE_AB >= DATE ' . DuckDb::literal($c->dateFrom->format('Y-m-d'));
        }
        if ($c->dateTo !== null) {
            $conds[] = 'DATE_AB <= DATE ' . DuckDb::literal($c->dateTo->format('Y-m-d'));
        }

        $needle = SnapshotSort::searchNeedle($search);
        if ($needle !== null) {
            $q      = DuckDb::literal($needle);
            $any    = [];
            foreach (SnapshotSort::SEARCH_UPPER as $column) {
                $any[] = "contains(upper(\"{$column}\"), {$q})";
            }
            foreach (SnapshotSort::SEARCH_PLAIN as $column) {
                $any[] = "contains(\"{$column}\", {$q})";
            }
            $conds[] = '(' . implode(' OR ', $any) . ')';
        }

        return ' WHERE ' . implode(' AND ', $conds);
    }

    /** @param list<string> $values */
    private function list(array $values): string
    {
        return $values === [] ? 'NULL' : implode(', ', array_map(static fn ($v): string => DuckDb::literal((string) $v), $values));
    }

    /** @return list<array<string, mixed>> */
    private function run(string $sql): array
    {
        return $this->duckdb->query($this->database, $sql);
    }
}
