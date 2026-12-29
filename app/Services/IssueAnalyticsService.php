<?php

namespace App\Services;

use App\Enums\Impact;
use App\Enums\IssueStatus;
use App\Enums\PaymentLineType;
use App\Enums\Priority;
use App\Enums\Resolution;
use App\Enums\StockMovementType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/maintenance-analytics/issues (docs/MAINTENANCE.md §6): the issues
 * REPORTED in a range of days and everything they have cost so far.
 *
 * Finances answers "what did we pay in this period"; this answers "the
 * problems that came up in this period: how many, where, how fast they were
 * fixed, and what they cost" -- so a cost paid next month still belongs to
 * the issue reported this month.
 *
 * Cost of a ticket issue, the same rules as the ticket's own `costs`:
 *   - payment lines linked to it, a line shared evenly between the issues it
 *     names (never counted twice); mistaken payments left out, refunds
 *     (negative lines) net it;
 *   - inspection fees no live payment line covers yet (never both);
 *   - parts used from storage on it, at the line's cost or the part's
 *     average cost (mistaken movements and their undo left out).
 *
 * Filters: stores (the ticket's store; storage / other-place tickets drop
 * out), issue_ids (catalog issues). Issues of deleted tickets never count.
 * The rows are read once and summed in PHP (thousands at most), which keeps
 * day counts and medians the same on every database.
 */
class IssueAnalyticsService
{
    /** Up to this many days the trend is by ISO week; longer, by month (as finances). */
    public const WEEKLY_UP_TO_DAYS = 92;

    /** The parts list keeps this many rows. */
    public const TOP_PARTS = 25;

    private const LINE_TYPES = [
        PaymentLineType::Hourly->value => 'labor',
        PaymentLineType::Inspection->value => 'inspection',
        PaymentLineType::Parts->value => 'parts',
        PaymentLineType::Gas->value => 'gas',
        PaymentLineType::Fixed->value => 'fixed',
        PaymentLineType::Other->value => 'other',
    ];

    private const COST_KEYS = ['labor', 'inspection', 'parts', 'gas', 'fixed', 'other', 'stock_used'];

    /**
     * @param  Carbon  $from  first day, included
     * @param  Carbon  $to  last day, included
     * @param  array<int, int>|null  $storeIds  null = every store
     * @param  array<int, int>|null  $issueIds  catalog issues; null = all
     * @return array<string, mixed>
     */
    public function report(Carbon $from, Carbon $to, ?array $storeIds, ?array $issueIds): array
    {
        $days = (int) $from->diffInDays($to) + 1;
        $trendBy = $days > self::WEEKLY_UP_TO_DAYS ? 'month' : 'week';
        $rows = $this->rows($from, $to, $storeIds, $issueIds);

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'trend_by' => $trendBy],
            'totals' => $this->totals($rows),
            'cost_by_type' => $this->money($this->costs($rows)),
            'by_issue' => $this->byIssue($rows),
            'by_store' => $this->byStore($rows),
            'matrix' => $this->matrix($rows),
            'trend' => $this->trend($rows, $from, $to, $trendBy),
            'by_status' => $this->countBy($rows, 'status', fn (string $v) => IssueStatus::tryFrom($v)?->label() ?? $v, array_map(fn ($c) => $c->value, IssueStatus::cases())),
            'by_priority' => $this->countBy($rows, 'priority', fn (string $v) => Priority::tryFrom($v)?->label() ?? $v, array_map(fn ($c) => $c->value, Priority::cases())),
            'by_impact' => $this->countBy($rows, 'impact', fn (string $v) => Impact::tryFrom($v)?->label() ?? $v, array_map(fn ($c) => $c->value, Impact::cases())),
            'by_resolution' => $this->countBy($rows->whereNotNull('resolution'), 'resolution', fn (string $v) => Resolution::tryFrom($v)?->label() ?? $v, array_map(fn ($c) => $c->value, Resolution::cases())),
            'parts' => $this->parts($from, $to, $storeIds, $issueIds),
        ];
    }

    // ----------------------------------------------------------------- Rows

    /** The ticket issues reported in the range (ids only), filtered. */
    private function population(Carbon $from, Carbon $to, ?array $storeIds, ?array $issueIds): Builder
    {
        return DB::table('ticket_issues as ti')
            ->join('tickets as tk', 'tk.id', '=', 'ti.ticket_id')
            ->whereNull('tk.deleted_at')
            ->where('ti.created_at', '>=', $from->toDateString())
            ->where('ti.created_at', '<', $to->copy()->addDay()->toDateString())
            ->when($storeIds !== null, fn (Builder $q) => $q->whereIn('tk.store_id', $storeIds))
            ->when($issueIds !== null, fn (Builder $q) => $q->whereIn('ti.issue_id', $issueIds));
    }

    /**
     * One row per ticket issue in the range, with what it cost.
     *
     * @return Collection<int, object>
     */
    private function rows(Carbon $from, Carbon $to, ?array $storeIds, ?array $issueIds): Collection
    {
        $query = $this->population($from, $to, $storeIds, $issueIds)
            ->leftJoin('issues as i', 'i.id', '=', 'ti.issue_id')
            ->leftJoin('stores as s', 's.id', '=', 'tk.store_id')
            ->leftJoin('storage_locations as sl', 'sl.id', '=', 'tk.storage_location_id')
            ->selectRaw('ti.id, ti.ticket_id, ti.issue_id, i.title, ti.other_title, tk.store_id, s.store_number, sl.name as storage_name, tk.other_store,
                ti.status, ti.priority, ti.impact, ti.resolution, ti.created_at, ti.closed_at');

        return $this->joinCosts($query)
            ->orderBy('ti.id')
            ->get()
            ->map(function (object $r) {
                $this->sumCost($r);
                $r->place = $r->store_number ?? $r->storage_name ?? $r->other_store ?? 'Other';
                $r->issue_key = $r->issue_id === null ? 'other' : (string) $r->issue_id;
                $r->label = $r->title ?? 'Other (typed in)';
                $r->days_to_close = $r->closed_at !== null && $r->status === IssueStatus::Closed->value
                    ? max(0.0, round(Carbon::parse($r->created_at)->floatDiffInDays(Carbon::parse($r->closed_at)), 1))
                    : null;

                return $r;
            });
    }

    /**
     * What each of these ticket issues has cost so far, by the same rules as
     * the report above (the equipment costs read uses it).
     *
     * @param  array<int, int>  $ticketIssueIds
     * @return array<int, float> ticket issue id => total
     */
    public function totalsFor(array $ticketIssueIds): array
    {
        $query = DB::table('ticket_issues as ti')->whereIn('ti.id', $ticketIssueIds)->select('ti.id');

        return $this->joinCosts($query)->get()
            ->mapWithKeys(function (object $r) {
                $this->sumCost($r);

                return [(int) $r->id => $r->total];
            })
            ->all();
    }

    /** Join what each ticket issue (alias ti) cost and select it, one column per kind. */
    private function joinCosts(Builder $query): Builder
    {
        $counts = DB::table('payment_line_ticket_issue')->groupBy('payment_line_id')->selectRaw('payment_line_id, COUNT(*) as n');
        $share = 'pl.amount * 1.0 / cnt.n';
        $byType = collect(self::LINE_TYPES)
            ->map(fn (string $key, string $type) => "COALESCE(SUM(CASE WHEN pl.type = '{$type}' THEN {$share} END), 0) as {$key}")
            ->implode(', ');
        $paid = DB::table('payment_line_ticket_issue as plti')
            ->join('payment_lines as pl', 'pl.id', '=', 'plti.payment_line_id')
            ->join('payments as p', 'p.id', '=', 'pl.payment_id')
            ->joinSub($counts, 'cnt', 'cnt.payment_line_id', '=', 'pl.id')
            ->where('p.mistaken', false)
            ->groupBy('plti.ticket_issue_id')
            ->selectRaw("plti.ticket_issue_id, {$byType}, COALESCE(SUM(CASE WHEN pl.type = 'parts' THEN COALESCE(pl.quantity, 0) * 1.0 / cnt.n END), 0) as parts_qty");

        // Fees no live payment line covers yet: the issue's inspection cost until paid.
        $fees = DB::table('issue_inspections as ins')
            ->where('ins.mistaken', false)
            ->whereNotNull('ins.inspection_fee')
            ->whereNotExists(fn (Builder $q) => $q->from('payment_lines as fl')
                ->join('payments as fp', 'fp.id', '=', 'fl.payment_id')
                ->whereColumn('fl.issue_inspection_id', 'ins.id')
                ->where('fp.mistaken', false))
            ->groupBy('ins.ticket_issue_id')
            ->selectRaw('ins.ticket_issue_id, SUM(ins.inspection_fee) as fees');

        $stock = $this->stockUsed()
            ->groupBy('m.ticket_issue_id')
            ->selectRaw('m.ticket_issue_id, SUM(l.quantity * COALESCE(l.unit_cost, a.cost, 0)) as value, SUM(l.quantity) as qty');

        $costCols = collect(self::LINE_TYPES)->map(fn (string $key) => "COALESCE(c.{$key}, 0) as {$key}")->implode(', ');

        return $query
            ->leftJoinSub($paid, 'c', 'c.ticket_issue_id', '=', 'ti.id')
            ->leftJoinSub($fees, 'f', 'f.ticket_issue_id', '=', 'ti.id')
            ->leftJoinSub($stock, 'su', 'su.ticket_issue_id', '=', 'ti.id')
            ->selectRaw("{$costCols}, COALESCE(f.fees, 0) as fees, COALESCE(c.parts_qty, 0) as parts_qty,
                COALESCE(su.value, 0) as stock_used, COALESCE(su.qty, 0) as stock_qty");
    }

    /** Turn the columns of joinCosts() into `cost` (per kind) and `total`. */
    private function sumCost(object $r): void
    {
        $r->inspection = (float) $r->inspection + (float) $r->fees;
        $r->cost = array_combine(self::COST_KEYS, array_map(fn (string $k) => (float) $r->{$k}, self::COST_KEYS));
        $r->total = array_sum($r->cost);
    }

    /** Used movements from storage on a ticket issue, with the part's average cost joined (alias a). */
    private function stockUsed(): Builder
    {
        $average = DB::table('stock_movement_lines as al')
            ->join('stock_movements as am', 'am.id', '=', 'al.stock_movement_id')
            ->where('al.direction', 1)
            ->whereNotNull('al.unit_cost')
            ->where('al.quantity', '>', 0)
            ->where('am.mistaken', false)
            ->where('am.type', '!=', StockMovementType::Undone->value)
            ->groupBy('al.part_id')
            ->selectRaw('al.part_id, SUM(al.quantity * al.unit_cost) * 1.0 / SUM(al.quantity) as cost');

        return DB::table('stock_movement_lines as l')
            ->join('stock_movements as m', 'm.id', '=', 'l.stock_movement_id')
            ->leftJoinSub($average, 'a', 'a.part_id', '=', 'l.part_id')
            ->where('m.type', StockMovementType::Used->value)
            ->where('m.mistaken', false)
            ->whereNotNull('m.ticket_issue_id');
    }

    // ------------------------------------------------------------ Summaries

    /** @return array<string, mixed> */
    private function totals(Collection $rows): array
    {
        $reported = $rows->count();
        $total = $rows->sum('total');
        $days = $rows->pluck('days_to_close')->filter(fn ($d) => $d !== null);

        return [
            'reported' => $reported,
            'tickets' => $rows->pluck('ticket_id')->unique()->count(),
            'stores' => $rows->whereNotNull('store_id')->pluck('store_id')->unique()->count(),
            'issue_types' => $rows->pluck('issue_key')->unique()->count(),
            ...$this->statusCounts($rows),
            'avg_days_to_close' => $days->isEmpty() ? null : round($days->avg(), 1),
            'median_days_to_close' => $this->median($days),
            'cost_total' => $this->amount($total),
            'cost_per_issue' => $reported === 0 ? null : $this->amount($total / $reported),
            'parts_value' => $this->amount($rows->sum(fn ($r) => $r->cost['parts'] + $r->cost['stock_used'])),
            'parts_quantity' => $this->quantity($rows->sum(fn ($r) => (float) $r->parts_qty + (float) $r->stock_qty)),
            // The same issue at the same store more than once in the range.
            'repeat_pairs' => $rows->whereNotNull('store_id')->groupBy(fn ($r) => $r->store_id.'|'.$r->issue_key)->filter(fn ($g) => $g->count() >= 2)->count(),
        ];
    }

    /** @return array{open: int, closed: int, cancelled: int} */
    private function statusCounts(Collection $rows): array
    {
        $closed = $rows->where('status', IssueStatus::Closed->value)->count();
        $cancelled = $rows->where('status', IssueStatus::Cancelled->value)->count();

        return ['open' => $rows->count() - $closed - $cancelled, 'closed' => $closed, 'cancelled' => $cancelled];
    }

    /** @return array<string, float> */
    private function costs(Collection $rows): array
    {
        $sums = array_fill_keys(self::COST_KEYS, 0.0);
        foreach ($rows as $r) {
            foreach (self::COST_KEYS as $k) {
                $sums[$k] += $r->cost[$k];
            }
        }
        $sums['total'] = array_sum($sums);

        return $sums;
    }

    /** @return list<array<string, mixed>> */
    private function byIssue(Collection $rows): array
    {
        return $rows->groupBy('issue_key')->map(function (Collection $g) {
            $first = $g->first();
            $days = $g->pluck('days_to_close')->filter(fn ($d) => $d !== null);
            $costs = $this->costs($g);
            $perStore = $g->whereNotNull('store_id')->countBy('place');

            return [
                'issue_id' => $first->issue_id === null ? null : (int) $first->issue_id,
                'title' => $first->label,
                'reported' => $g->count(),
                'tickets' => $g->pluck('ticket_id')->unique()->count(),
                'stores' => $g->whereNotNull('store_id')->pluck('store_id')->unique()->count(),
                ...$this->statusCounts($g),
                'avg_days_to_close' => $days->isEmpty() ? null : round($days->avg(), 1),
                'cost' => $this->money($costs),
                'cost_per_report' => $this->amount($costs['total'] / $g->count()),
                'parts_quantity' => $this->quantity($g->sum(fn ($r) => (float) $r->parts_qty + (float) $r->stock_qty)),
                'last_reported_at' => $g->max('created_at'),
                // Stores where it came up more than once in the range, worst first.
                'repeat_stores' => $perStore->filter(fn (int $n) => $n >= 2)->sortDesc()->map(fn (int $n, string $store) => ['store' => $store, 'count' => $n])->values()->all(),
            ];
        })->sortBy([['reported', 'desc'], ['title', 'asc']])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function byStore(Collection $rows): array
    {
        return $rows->groupBy('place')->map(function (Collection $g, string $place) {
            $days = $g->pluck('days_to_close')->filter(fn ($d) => $d !== null);
            $top = $g->groupBy('issue_key')->sortByDesc(fn (Collection $i) => $i->count())->first();

            return [
                'store_id' => $g->first()->store_id === null ? null : (int) $g->first()->store_id,
                'store' => $place,
                'reported' => $g->count(),
                ...$this->statusCounts($g),
                'avg_days_to_close' => $days->isEmpty() ? null : round($days->avg(), 1),
                'cost_total' => $this->amount($g->sum('total')),
                'parts_value' => $this->amount($g->sum(fn ($r) => $r->cost['parts'] + $r->cost['stock_used'])),
                'top_issue' => ['issue_id' => $top->first()->issue_id === null ? null : (int) $top->first()->issue_id, 'title' => $top->first()->label, 'count' => $top->count()],
            ];
        })->sortBy([['reported', 'desc'], ['store', 'asc']])->values()->all();
    }

    /** Store × issue: how often and what it cost, for every pair that came up. @return list<array<string, mixed>> */
    private function matrix(Collection $rows): array
    {
        return $rows->groupBy(fn ($r) => $r->place.'|'.$r->issue_key)->map(fn (Collection $g) => [
            'store' => $g->first()->place,
            'issue_id' => $g->first()->issue_id === null ? null : (int) $g->first()->issue_id,
            'title' => $g->first()->label,
            'count' => $g->count(),
            'cost' => $this->amount($g->sum('total')),
        ])->sortBy([['count', 'desc'], ['store', 'asc']])->values()->all();
    }

    /** Reported per week / month, and how many of them were closed in each. @return list<array<string, mixed>> */
    private function trend(Collection $rows, Carbon $from, Carbon $to, string $by): array
    {
        $period = fn (Carbon $at) => $by === 'month' ? $at->format('Y-m') : $at->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $buckets = [];
        for ($at = $from->copy(); $at->lte($to); $at = $by === 'month' ? $at->addMonthNoOverflow()->startOfMonth() : $at->addWeek()->startOfWeek(Carbon::MONDAY)) {
            $buckets[$period($at)] = ['period' => $period($at), 'reported' => 0, 'closed' => 0];
        }
        foreach ($rows as $r) {
            $key = $period(Carbon::parse($r->created_at));
            if (isset($buckets[$key])) {
                $buckets[$key]['reported']++;
            }
            if ($r->status === IssueStatus::Closed->value && $r->closed_at !== null) {
                $closedKey = $period(Carbon::parse($r->closed_at));
                if (isset($buckets[$closedKey])) {
                    $buckets[$closedKey]['closed']++;
                }
            }
        }

        return array_values($buckets);
    }

    /**
     * @param  callable(string): string  $label
     * @param  list<string>  $order
     * @return list<array{value: string|null, label: string, count: int}>
     */
    private function countBy(Collection $rows, string $field, callable $label, array $order): array
    {
        $counts = $rows->countBy(fn ($r) => $r->{$field} ?? '');

        return $counts->map(fn (int $n, string $v) => ['value' => $v === '' ? null : $v, 'label' => $v === '' ? 'Not set' : $label($v), 'count' => $n])
            ->sortBy(fn ($r) => [$r['value'] === null ? PHP_INT_MAX : (array_search($r['value'], $order, true) === false ? PHP_INT_MAX - 1 : array_search($r['value'], $order, true))])
            ->values()->all();
    }

    /**
     * Parts that went into these issues: bought for them on a payment, or
     * used from storage. Biggest value first.
     *
     * @return list<array<string, mixed>>
     */
    private function parts(Carbon $from, Carbon $to, ?array $storeIds, ?array $issueIds): array
    {
        $ids = $this->population($from, $to, $storeIds, $issueIds)->select('ti.id');
        $counts = DB::table('payment_line_ticket_issue')->groupBy('payment_line_id')->selectRaw('payment_line_id, COUNT(*) as n');

        $bought = DB::table('payment_line_ticket_issue as plti')
            ->join('payment_lines as pl', 'pl.id', '=', 'plti.payment_line_id')
            ->join('payments as p', 'p.id', '=', 'pl.payment_id')
            ->joinSub($counts, 'cnt', 'cnt.payment_line_id', '=', 'pl.id')
            ->join('ticket_issues as ti', 'ti.id', '=', 'plti.ticket_issue_id')
            ->where('p.mistaken', false)
            ->where('pl.type', PaymentLineType::Parts->value)
            ->whereNotNull('pl.part_id')
            ->whereIn('plti.ticket_issue_id', $ids)
            ->selectRaw('pl.part_id, ti.id as ticket_issue_id, ti.issue_id, COALESCE(pl.quantity, 0) * 1.0 / cnt.n as qty, pl.amount * 1.0 / cnt.n as value')
            ->get();

        $used = $this->stockUsed()
            ->join('ticket_issues as ti', 'ti.id', '=', 'm.ticket_issue_id')
            ->whereIn('m.ticket_issue_id', $ids)
            ->selectRaw('l.part_id, ti.id as ticket_issue_id, ti.issue_id, l.quantity as qty, l.quantity * COALESCE(l.unit_cost, a.cost, 0) as value')
            ->get();

        $all = $bought->concat($used);
        if ($all->isEmpty()) {
            return [];
        }
        $names = DB::table('parts')->whereIn('id', $all->pluck('part_id')->unique()->all())->pluck('name', 'id');
        $titles = DB::table('issues')->whereIn('id', $all->pluck('issue_id')->filter()->unique()->all())->pluck('title', 'id');

        return $all->groupBy('part_id')->map(function (Collection $g, $partId) use ($names, $titles) {
            $top = $g->groupBy(fn ($r) => $r->issue_id ?? 'other')->sortByDesc(fn (Collection $i) => $i->sum(fn ($r) => (float) $r->qty))->first();
            $topId = $top->first()->issue_id;

            return [
                'part_id' => (int) $partId,
                'name' => $names[$partId] ?? "Part #{$partId}",
                'quantity' => $this->quantity($g->sum(fn ($r) => (float) $r->qty)),
                'value' => $this->amount($g->sum(fn ($r) => (float) $r->value)),
                'ticket_issues' => $g->pluck('ticket_issue_id')->unique()->count(),
                'issue_types' => $g->pluck('issue_id')->map(fn ($id) => $id ?? 'other')->unique()->count(),
                'top_issue' => ['issue_id' => $topId === null ? null : (int) $topId, 'title' => $topId === null ? 'Other (typed in)' : ($titles[$topId] ?? null)],
            ];
        })->sortByDesc(fn (array $r) => (float) $r['value'])->take(self::TOP_PARTS)->values()->all();
    }

    // -------------------------------------------------------------- Helpers

    private function median(Collection $values): ?float
    {
        if ($values->isEmpty()) {
            return null;
        }
        $sorted = $values->sort()->values();
        $mid = intdiv($sorted->count(), 2);

        return round($sorted->count() % 2 ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2, 1);
    }

    /** @param array<string, float> $sums @return array<string, string> */
    private function money(array $sums): array
    {
        return array_map(fn (float $v) => $this->amount($v), $sums);
    }

    private function amount(float|int|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function quantity(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') ?: '0';
    }
}
