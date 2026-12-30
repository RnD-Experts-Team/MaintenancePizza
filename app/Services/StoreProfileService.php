<?php

namespace App\Services;

use App\Enums\IssueStatus;
use App\Models\Attachment;
use App\Models\EquipmentStay;
use App\Models\EquipmentTypeField;
use App\Models\EquipmentUnit;
use App\Models\Store;
use App\Models\StoreProvider;
use App\Models\TicketIssue;
use App\Models\Utility;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reading a store's profile (docs/MAINTENANCE.md §8).
 *
 * Nothing is stored about which issue hit which machine: a unit's issues are
 * the ticket issues at the store whose catalog issue is linked to its type,
 * reported while the unit was there. Everything is read for THE STORE IN THE
 * URL only, so a store never shows another store's tickets or money.
 *
 * The number of queries does not grow with the number of units: the units are
 * loaded once with their relations, the store's ticket issues once, and the
 * two are matched here.
 */
class StoreProfileService
{
    public function __construct(
        private CatalogService $catalog,
        private IssueAnalyticsService $analytics,
        private AttachmentService $attachments,
    ) {}

    /** @return array<string, mixed> */
    public function profile(Store $store): array
    {
        $units = $this->units($store);
        $rows = $this->ticketIssues($store);
        $covered = $this->covered($units, $rows, $store);
        $counted = $rows->where('status', '!=', IssueStatus::Cancelled->value);
        $coveredIds = array_flip($covered->flatten()->unique()->all());

        [$here, $past] = $units->partition(fn (EquipmentUnit $u) => $this->staysAt($u, $store)->contains(fn (EquipmentStay $s) => $s->to_date === null));
        $present = fn (Collection $list) => $list->map(fn (EquipmentUnit $u) => $this->row($u, $store, $covered[$u->id], $rows))->values()->all();

        return [
            ...$this->store($store),
            'providers' => $this->providers($store),
            'equipment' => $present($here),
            'past_equipment' => $present($past),
            'other_issues' => $counted
                ->reject(fn (object $r) => isset($coveredIds[$r->id]))
                ->groupBy('issue_id')
                ->map(fn (Collection $g) => [
                    'issue_id' => (int) $g->first()->issue_id,
                    'title' => $g->first()->title,
                    'count' => $g->count(),
                    // Newest first, as read.
                    'last_reported_at' => Carbon::parse($g->first()->created_at),
                ])
                ->sortBy([['count', 'desc'], ['title', 'asc']])
                ->values()
                ->all(),
            'issues_total' => $counted->count(),
        ];
    }

    /** @return array{store_number: string, address: string|null, photo_url: string|null} */
    public function store(Store $store): array
    {
        return [
            'store_number' => $store->store_number,
            'address' => $store->address,
            'photo_url' => $store->photo()->first()?->url,
        ];
    }

    /**
     * A store has one photo: a new one takes the place of the last.
     *
     * @param  array{address?: string|null}  $data
     */
    public function updateStore(Store $store, array $data, ?UploadedFile $photo, bool $removePhoto): void
    {
        DB::transaction(function () use ($store, $data, $photo, $removePhoto) {
            $store->update($data);
            if ($photo !== null || $removePhoto) {
                $store->attachments()->where('photo_type', Store::PHOTO_TYPE)->delete();
            }
            if ($photo !== null) {
                $this->attachments->store($store, [$photo], photoType: Store::PHOTO_TYPE);
            }
        });
    }

    /**
     * One unit as this store sees it (it is, or was, here).
     *
     * @return array<string, mixed>
     */
    public function unit(Store $store, EquipmentUnit $unit): array
    {
        $units = $this->units($store);
        /** @var EquipmentUnit $unit */
        $unit = $units->firstWhere('id', $unit->id);
        abort_if($unit === null, 404);

        $rows = $this->ticketIssues($store);
        $covered = $this->covered($units, $rows, $store);
        $mine = $covered[$unit->id];

        return $this->row($unit, $store, $mine, $rows) + [
            'notes' => $unit->notes,
            'details' => $this->details($unit),
            'photos' => $unit->attachments->map(fn (Attachment $a) => $this->presentPhoto($a))->values()->all(),
            'stays' => $unit->stays->map(fn (EquipmentStay $s) => [
                'store_number' => $s->store->store_number,
                'from_date' => $s->from_date?->toDateString(),
                'to_date' => $s->to_date?->toDateString(),
            ])->values()->all(),
            'linked_issues' => $unit->type->issues->map(fn ($i) => ['id' => $i->id, 'title' => $i->title])->values()->all(),
            // The other units that list at least one of the same ticket issues.
            'shared_with' => $units
                ->filter(fn (EquipmentUnit $u) => $u->id !== $unit->id && $covered[$u->id]->intersect($mine)->isNotEmpty())
                ->map(fn (EquipmentUnit $u) => ['id' => $u->id, 'name' => $u->name])
                ->values()
                ->all(),
        ];
    }

    /**
     * Every extra field of its type, with what this unit has in it.
     *
     * @return array<int, array{field_id: int, name: string, value: string|null}>
     */
    private function details(EquipmentUnit $unit): array
    {
        $values = $unit->fieldValues->pluck('pivot.value', 'id');

        return $unit->type->fields->map(fn (EquipmentTypeField $f) => ['field_id' => $f->id, 'name' => $f->name, 'value' => $values[$f->id] ?? null])->values()->all();
    }

    /** The unit's ticket issues at this store, newest first. */
    public function issues(Store $store, EquipmentUnit $unit, bool $openOnly, int $perPage): LengthAwarePaginator
    {
        return TicketIssue::query()
            ->whereIn('id', $this->issueIds($store, $unit))
            ->when($openOnly, fn ($q) => $q->whereNotIn('status', array_map(fn (IssueStatus $s) => $s->value, IssueStatus::terminal())))
            ->with([
                'issue' => fn ($q) => $q->withTrashed(),
                'technicians' => fn ($q) => $q->withTrashed()->select('technicians.id', 'technicians.name'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(function (TicketIssue $i) {
                $priority = $i->assigned_priority ?? $i->priority;

                return [
                    'ticket_issue_id' => $i->id,
                    'ticket_id' => $i->ticket_id,
                    'title' => $i->displayTitle(),
                    'description' => Str::limit((string) $i->description, 160),
                    'status' => ['value' => $i->status->value, 'label' => $i->status->label()],
                    'priority' => ['value' => $priority->value, 'label' => $priority->label()],
                    'reported_at' => $i->created_at,
                    'closed_at' => $i->closed_at,
                    'work_performed' => $i->work_performed,
                    'technicians' => $i->technicians->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->values()->all(),
                ];
            });
    }

    /**
     * What the unit's ticket issues at this store cost, cancelled ones included
     * (money spent is spent). Its own read, so the others never carry money.
     *
     * @return array{total: string, by_issue: array<int, array{ticket_issue_id: int, total: string}>}
     */
    public function costs(Store $store, EquipmentUnit $unit): array
    {
        $ids = $this->issueIds($store, $unit);
        $totals = $this->analytics->totalsFor($ids);
        $money = fn (float $v) => number_format($v, 2, '.', '');

        return [
            'total' => $money(array_sum($totals)),
            'by_issue' => array_map(fn (int $id) => ['ticket_issue_id' => $id, 'total' => $money($totals[$id] ?? 0.0)], $ids),
        ];
    }

    /** @return array<string, mixed> */
    public function presentPhoto(Attachment $photo): array
    {
        return [
            'id' => $photo->id,
            'url' => $photo->url,
            'original_name' => $photo->original_name,
            'photo_type' => $photo->photo_type,
            'created_at' => $photo->created_at,
        ];
    }

    /** @return array<int, array<string, mixed>> every utility, in order */
    public function providers(Store $store): array
    {
        $chosen = StoreProvider::query()->where('store_id', $store->id)->with('provider')->get()
            ->keyBy(fn (StoreProvider $p) => $p->utility);

        return Utility::query()->orderBy('sort_order')->orderBy('id')->get()->map(function (Utility $utility) use ($chosen) {
            $provider = $chosen->get($utility->code)?->provider;

            return [
                'utility' => $utility->code,
                'label' => $utility->name,
                'provider' => $provider === null ? null : $this->catalog->presentNamed($provider),
            ];
        })->all();
    }

    // --------------------------------------------------------------- Matching

    /** @return array<int, int> the unit's ticket issues at this store, newest first */
    private function issueIds(Store $store, EquipmentUnit $unit): array
    {
        abort_unless($unit->stays()->where('store_id', $store->id)->exists(), 404);
        $unit->load(['type.issues', 'stays']);

        return $this->covered(collect([$unit]), $this->ticketIssues($store, $unit->type->issues->pluck('id')->all()), $store)[$unit->id]->all();
    }

    /**
     * Every unit that is or was at the store, in the order the types are listed.
     *
     * @return Collection<int, EquipmentUnit>
     */
    private function units(Store $store): Collection
    {
        return EquipmentUnit::query()
            ->whereHas('stays', fn ($q) => $q->where('store_id', $store->id))
            ->with(['type.group', 'type.issues', 'stays.store', 'attachments'])
            ->get()
            ->sortBy(fn (EquipmentUnit $u) => [$u->type->group->sort_order, $u->type->group->id, $u->type->sort_order, $u->type->id, mb_strtolower($u->name), $u->id])
            ->values();
    }

    /**
     * The store's ticket issues that have a catalog issue (only those can be
     * linked to equipment), newest first. Deleted tickets never count.
     *
     * @param  array<int, int>|null  $issueIds  catalog issues; null = all
     * @return Collection<int, object>
     */
    private function ticketIssues(Store $store, ?array $issueIds = null): Collection
    {
        return DB::table('ticket_issues as ti')
            ->join('tickets as tk', 'tk.id', '=', 'ti.ticket_id')
            ->join('issues as i', 'i.id', '=', 'ti.issue_id')
            ->where('tk.store_id', $store->id)
            ->whereNull('tk.deleted_at')
            ->when($issueIds !== null, fn ($q) => $q->whereIn('ti.issue_id', $issueIds))
            ->orderByDesc('ti.created_at')
            ->orderByDesc('ti.id')
            ->get(['ti.id', 'ti.ticket_id', 'ti.issue_id', 'ti.status', 'ti.created_at', 'i.title']);
    }

    /**
     * Which ticket issues each unit lists here: its type is linked to the
     * catalog issue and the unit was at the store that day.
     *
     * @param  Collection<int, EquipmentUnit>  $units
     * @param  Collection<int, object>  $rows
     * @return Collection<int, Collection<int, int>> unit id => ticket issue ids, in the rows' order
     */
    private function covered(Collection $units, Collection $rows, Store $store): Collection
    {
        $byIssue = $rows->groupBy('issue_id');

        return $units->mapWithKeys(function (EquipmentUnit $unit) use ($byIssue, $rows, $store) {
            $stays = $this->staysAt($unit, $store);
            $matched = [];
            foreach ($unit->type->issues as $issue) {
                foreach ($byIssue->get($issue->id, []) as $row) {
                    $day = substr((string) $row->created_at, 0, 10);
                    if ($stays->contains(fn (EquipmentStay $s) => $s->covers($day))) {
                        $matched[$row->id] = true;
                    }
                }
            }

            return [$unit->id => $rows->pluck('id')->filter(fn ($id) => isset($matched[$id]))->map(fn ($id) => (int) $id)->values()];
        });
    }

    /** @return Collection<int, EquipmentStay> */
    private function staysAt(EquipmentUnit $unit, Store $store): Collection
    {
        return $unit->stays->where('store_id', $store->id)->values();
    }

    // -------------------------------------------------------------- Presenter

    /**
     * The unit row. `stay` is the open stay here, else the latest one that
     * ended; `moved_to` is where it went from there.
     *
     * @param  Collection<int, int>  $mine  the ticket issues it lists here, newest first
     * @param  Collection<int, object>  $rows
     * @return array<string, mixed>
     */
    private function row(EquipmentUnit $unit, Store $store, Collection $mine, Collection $rows): array
    {
        $byId = $rows->keyBy('id');
        $counted = $mine->map(fn (int $id) => $byId[$id])->where('status', '!=', IssueStatus::Cancelled->value)->values();
        $last = $counted->first();

        $stays = $this->staysAt($unit, $store);
        $stay = $stays->first(fn (EquipmentStay $s) => $s->to_date === null) ?? $stays->last();
        $next = $stay->to_date === null ? null : $unit->stays->first(fn (EquipmentStay $s) => $s->id > $stay->id);

        $photo = $unit->attachments->firstWhere('photo_type', 'full_view') ?? $unit->attachments->first();

        return [
            'id' => $unit->id,
            'name' => $unit->name,
            'type' => $this->catalog->presentNamed($unit->type),
            'group' => $this->catalog->presentNamed($unit->type->group),
            'manufacturer' => $unit->manufacturer,
            'model_number' => $unit->model_number,
            'serial_number' => $unit->serial_number,
            'location_in_store' => $unit->location_in_store,
            'status' => ['value' => $unit->status->value, 'label' => $unit->status->label()],
            'installed_on' => $unit->installed_on?->toDateString(),
            'warranty_until' => $unit->warranty_until?->toDateString(),
            'photo_url' => $photo?->url,
            'issues_count' => $counted->count(),
            'open_issues_count' => $counted->where('status', '!=', IssueStatus::Closed->value)->count(),
            'last_issue' => $last === null ? null : [
                'ticket_id' => (int) $last->ticket_id,
                'title' => $last->title,
                'reported_at' => Carbon::parse($last->created_at),
            ],
            'stay' => [
                'from_date' => $stay->from_date?->toDateString(),
                'to_date' => $stay->to_date?->toDateString(),
                'moved_to' => $next?->store->store_number,
            ],
        ];
    }
}
