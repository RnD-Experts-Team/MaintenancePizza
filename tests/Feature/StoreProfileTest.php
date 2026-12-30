<?php

namespace Tests\Feature;

use App\Models\EquipmentType;
use App\Models\Issue;
use App\Models\Store;
use App\Models\Ticket;
use App\Models\TicketIssue;
use App\Models\UtilityProvider;
use App\Support\StoreProfileSeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The store profile (docs/MAINTENANCE.md §8): providers, equipment, and the
 * history each unit gets from the catalog issues linked to its type.
 */
class StoreProfileTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Store $store;

    private Store $other;

    private Issue $freezer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 12:00:00');
        $this->fakeAuthServer();
        $this->store = Store::factory()->create(['id' => 1, 'store_number' => '03795-00001']);
        $this->other = Store::factory()->create(['id' => 2, 'store_number' => '03795-00002']);
        $this->freezer = $this->issue('Freezer');
        // Run again now that the issue exists, as production has its issues
        // before the migration runs.
        (new StoreProfileSeed())->run();
    }

    private function issue(string $title): Issue
    {
        return Issue::query()->create(['title' => $title]);
    }

    private function report(Issue $issue, string $at, ?Store $store = null, string $status = 'new'): TicketIssue
    {
        $ticket = Ticket::factory()->create(['store_id' => ($store ?? $this->store)->id]);
        $row = TicketIssue::factory()->create(['ticket_id' => $ticket->id, 'issue_id' => $issue->id, 'other_title' => null, 'status' => $status]);
        DB::table('ticket_issues')->where('id', $row->id)->update(['created_at' => "{$at} 09:00:00"]);

        return $row;
    }

    private function type(string $name): EquipmentType
    {
        return EquipmentType::query()->where('name', $name)->firstOrFail();
    }

    private function url(string $path = '', ?Store $store = null): string
    {
        return '/api/stores/'.($store ?? $this->store)->store_number.$path;
    }

    /** @param array<string, mixed> $data */
    private function unit(string $type = 'Walk-in Freezer', array $data = []): int
    {
        return $this->postJson($this->url('/equipment'), $data + ['equipment_type_id' => $this->type($type)->id, 'name' => $type], $this->headers())
            ->assertCreated()->json('data.id');
    }

    /** @return array<string, mixed> */
    private function profile(?Store $store = null): array
    {
        return $this->getJson($this->url('/profile', $store), $this->headers())->assertOk()->json();
    }

    /** @return array<int, int> */
    private function issueIds(int $unit, ?Store $store = null, string $query = ''): array
    {
        return $this->getJson($this->url("/equipment/{$unit}/issues{$query}", $store), $this->headers())
            ->assertOk()->json('data.*.ticket_issue_id');
    }

    public function test_the_seed_holds_the_catalog_and_links_issues_by_title_only_once(): void
    {
        $spaced = $this->issue('  hvac /   ac ');
        $deleted = $this->issue('Sink');
        $deleted->delete();
        (new StoreProfileSeed())->run();

        $counts = fn () => [
            DB::table('utility_providers')->count(),
            DB::table('equipment_groups')->count(),
            DB::table('equipment_types')->count(),
            DB::table('equipment_type_issue')->count(),
            DB::table('store_providers')->count(),
            DB::table('equipment_units')->count(),
        ];
        // Freezer: 2 types; HVAC / AC: 3; Sink: 3.
        $this->assertSame([11, 8, 55, 8, 0, 0], $counts());
        (new StoreProfileSeed())->run();
        $this->assertSame([11, 8, 55, 8, 0, 0], $counts());

        $this->assertSame([$spaced->id], $this->type('Thermostat')->issues->pluck('id')->all());
        $this->assertSame([$deleted->id], $this->type('Mop Sink')->issues->pluck('id')->all());
        $this->assertSame('EQ055', $this->type('Other Equipment')->code);

        $response = $this->getJson('/api/equipment-types', $this->headers())->assertOk();
        $this->assertCount(55, $response->json('data'));
        $this->assertCount(8, $response->json('groups'));
        $response->assertJsonPath('data.0.name', 'VCM')->assertJsonPath('data.0.group.name', 'Food Preparation')
            ->assertJsonPath('data.54.code', 'EQ055')->assertJsonPath('data.0.units_count', 0);
    }

    public function test_the_equipment_type_catalog_is_edited(): void
    {
        $id = $this->postJson('/api/equipment-types', ['name' => 'Slush Machine', 'group_name' => 'Drinks', 'issue_ids' => [$this->freezer->id]], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.group.name', 'Drinks')
            ->assertJsonPath('data.issues.0.title', 'Freezer')
            ->json('data.id');

        $this->postJson('/api/equipment-types', ['name' => ' slush  MACHINE', 'group_name' => 'Drinks'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/equipment-types', ['name' => 'Juicer'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('group_id');
        $this->patchJson("/api/equipment-types/{$id}", ['issue_ids' => []], $this->headers())
            ->assertOk()->assertJsonPath('data.issues', [])->assertJsonPath('data.name', 'Slush Machine');

        $unit = $this->unit('Slush Machine');
        $this->deleteJson("/api/equipment-types/{$id}", [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->deleteJson($this->url("/equipment/{$unit}"), [], $this->headers())->assertNoContent();
        $this->deleteJson("/api/equipment-types/{$id}", [], $this->headers())->assertNoContent();

        // The name is still its own: adding it again brings it back.
        $this->postJson('/api/equipment-types', ['name' => 'Slush Machine', 'group_name' => 'drinks'], $this->headers())
            ->assertCreated()->assertJsonPath('data.id', $id);
    }

    public function test_a_store_has_an_address_and_one_photo(): void
    {
        Storage::fake('public');
        $this->assertNull($this->profile()['address']);
        $this->assertNull($this->profile()['photo_url']);
        $save = fn (array $body) => $this->post($this->url('/profile'), $body, $this->headers());

        $first = $save(['address' => '12 Main St, Dayton, OH', 'photo' => UploadedFile::fake()->image('front.jpg')])
            ->assertOk()->assertJsonPath('data.address', '12 Main St, Dayton, OH')->json('data.photo_url');
        $this->assertNotNull($first);
        // Only what is sent changes; a new photo takes the old one's place.
        $second = $save(['photo' => UploadedFile::fake()->image('new.jpg')])
            ->assertOk()->assertJsonPath('data.address', '12 Main St, Dayton, OH')->json('data.photo_url');
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $this->profile()['photo_url']);
        $this->assertSame(1, $this->store->attachments()->count());
        $this->assertNull($this->profile($this->other)['photo_url']);

        $save(['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])->assertJsonValidationErrors('photo');
        $save(['address' => '', 'remove_photo' => '1'])->assertOk()->assertJsonPath('data.address', null)->assertJsonPath('data.photo_url', null);
    }

    public function test_utilities_are_added_renamed_deleted_and_brought_back(): void
    {
        $this->patchJson('/api/utilities/power', ['name' => 'Electricity'], $this->headers())
            ->assertOk()->assertJsonPath('data', ['utility' => 'power', 'label' => 'Electricity']);
        $this->patchJson('/api/utilities/power', ['name' => ' water '], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/utilities', ['name' => 'WATER'], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/utilities', ['name' => 'Pest Control'], $this->headers())
            ->assertCreated()->assertJsonPath('data', ['utility' => 'pest_control', 'label' => 'Pest Control']);
        // Nothing to make a code from, and a code that is taken.
        $this->postJson('/api/utilities', ['name' => '!!!'], $this->headers())->assertCreated()->assertJsonPath('data.utility', 'utility_7');
        $this->postJson('/api/utilities', ['name' => 'Pest-control'], $this->headers())->assertCreated()->assertJsonPath('data.utility', 'utility_8');

        $orkin = $this->postJson('/api/utility-providers', ['utility' => 'pest_control', 'name' => 'Orkin'], $this->headers())->assertCreated()->json('data.id');
        $this->putJson($this->url('/providers/pest_control'), ['utility_provider_id' => $orkin], $this->headers())
            ->assertOk()->assertJsonPath('data.label', 'Pest Control')->assertJsonPath('data.provider.name', 'Orkin');
        $row = collect($this->getJson('/api/utilities', $this->headers())->assertOk()->json())->firstWhere('utility', 'pest_control');
        $this->assertSame([['id' => $orkin, 'name' => 'Orkin', 'stores_count' => 1]], $row['providers']);

        $this->deleteJson('/api/utilities/pest_control', [], $this->headers())->assertNoContent();
        $this->assertNotContains('pest_control', array_column($this->profile()['providers'], 'utility'));
        $this->putJson($this->url('/providers/pest_control'), ['utility_provider_id' => $orkin], $this->headers())->assertNotFound();
        $this->postJson('/api/utility-providers', ['utility' => 'pest_control', 'name' => 'Terminix'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('utility');

        $this->postJson('/api/utilities', ['name' => 'pest control'], $this->headers())->assertCreated()->assertJsonPath('data.utility', 'pest_control');
        $this->assertSame('Orkin', collect($this->profile()['providers'])->firstWhere('utility', 'pest_control')['provider']['name']);
    }

    public function test_equipment_groups_are_renamed_and_deleted_only_when_empty(): void
    {
        $slush = $this->postJson('/api/equipment-types', ['name' => 'Slush Machine', 'group_name' => 'Drinks'], $this->headers())->assertCreated();
        $type = $slush->json('data.id');
        $group = $slush->json('data.group.id');

        $this->patchJson("/api/equipment-groups/{$group}", ['name' => 'Beverages'], $this->headers())->assertOk()->assertJsonPath('data.name', 'Beverages');
        $this->patchJson("/api/equipment-groups/{$group}", ['name' => 'refrigeration'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->deleteJson("/api/equipment-groups/{$group}", [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('group');

        $this->deleteJson("/api/equipment-types/{$type}", [], $this->headers())->assertNoContent();
        $this->deleteJson("/api/equipment-groups/{$group}", [], $this->headers())->assertNoContent();
        $this->assertNotContains($group, $this->getJson('/api/equipment-types', $this->headers())->assertOk()->json('groups.*.id'));
        $this->postJson('/api/equipment-types', ['name' => 'Juicer', 'group_id' => $group], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('group_id');

        // Both names are still their own: the type and its group come back.
        $this->postJson('/api/equipment-types', ['name' => 'Slush Machine', 'group_name' => 'beverages'], $this->headers())
            ->assertCreated()->assertJsonPath('data.id', $type)->assertJsonPath('data.group.id', $group);
    }

    public function test_a_store_provider_is_set_and_cleared_and_stays_after_the_provider_is_deleted(): void
    {
        $spectrum = UtilityProvider::query()->where('name', 'Spectrum')->firstOrFail();
        $duke = UtilityProvider::query()->where('name', 'Duke Energy')->firstOrFail();

        $this->putJson($this->url('/providers/internet'), ['utility_provider_id' => $spectrum->id], $this->headers())
            ->assertOk()->assertJsonPath('data.provider.name', 'Spectrum');
        $this->putJson($this->url('/providers/internet'), ['utility_provider_id' => $duke->id], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('utility_provider_id');
        $this->putJson($this->url('/providers/internet'), [], $this->headers())->assertUnprocessable();
        $this->putJson($this->url('/providers/phone'), ['utility_provider_id' => null], $this->headers())->assertNotFound();

        $this->deleteJson("/api/utility-providers/{$spectrum->id}", [], $this->headers())->assertNoContent();
        $providers = $this->profile()['providers'];
        $this->assertSame(['internet', 'water', 'gas', 'power', 'waste'], array_column($providers, 'utility'));
        $this->assertSame(['id' => $spectrum->id, 'name' => 'Spectrum'], $providers[0]['provider']);
        $this->assertNull($providers[1]['provider']);
        // Sending back what it already has is fine; no other store can take it.
        $this->putJson($this->url('/providers/internet'), ['utility_provider_id' => $spectrum->id], $this->headers())->assertOk();
        $this->putJson($this->url('/providers/internet', $this->other), ['utility_provider_id' => $spectrum->id], $this->headers())->assertUnprocessable();

        $this->putJson($this->url('/providers/internet'), ['utility_provider_id' => null], $this->headers())
            ->assertOk()->assertJsonPath('data.provider', null);

        $this->getJson('/api/utility-providers?utility=internet', $this->headers())->assertOk()->assertJsonCount(2);
        $this->postJson('/api/utility-providers', ['utility' => 'internet', 'name' => 'at&t'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/utility-providers', ['utility' => 'power', 'name' => 'at&t'], $this->headers())->assertCreated();
        $this->postJson('/api/utility-providers', ['utility' => 'internet', 'name' => 'spectrum'], $this->headers())
            ->assertCreated()->assertJsonPath('data.id', $spectrum->id);
    }

    public function test_a_new_unit_keeps_its_serial_as_typed_and_takes_the_old_tickets_at_once(): void
    {
        $old = $this->report($this->freezer, '2025-03-01');
        $unit = $this->unit(data: ['serial_number' => '000123', 'model_number' => '007', 'name' => 'Back freezer']);

        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())
            ->assertOk()
            ->assertJsonPath('serial_number', '000123')
            ->assertJsonPath('model_number', '007')
            ->assertJsonPath('status.value', 'active')
            ->assertJsonPath('issues_count', 1)
            ->assertJsonPath('open_issues_count', 1)
            ->assertJsonPath('last_issue.ticket_id', $old->ticket_id)
            ->assertJsonPath('stay.from_date', null)
            ->assertJsonPath('stays.0.store_number', '03795-00001')
            ->assertJsonPath('linked_issues.0.title', 'Freezer');
        $this->assertSame([$old->id], $this->issueIds($unit));
    }

    public function test_two_units_share_a_ticket_and_the_store_counts_it_once(): void
    {
        $row = $this->report($this->freezer, '2026-05-05');
        $sink = $this->issue('Leakage');
        $this->report($sink, '2026-04-01');
        $this->report($sink, '2026-06-01');
        $walkIn = $this->unit('Walk-in Freezer');
        $upright = $this->unit('Upright Freezer');

        $this->getJson($this->url("/equipment/{$walkIn}"), $this->headers())
            ->assertJsonPath('shared_with', [['id' => $upright, 'name' => 'Upright Freezer']]);
        $this->assertSame([$row->id], $this->issueIds($walkIn));
        $this->assertSame([$row->id], $this->issueIds($upright));

        $profile = $this->profile();
        $this->assertSame([1, 1], array_column($profile['equipment'], 'issues_count'));
        $this->assertSame(3, $profile['issues_total']);
        $this->assertCount(1, $profile['other_issues']);
        $this->assertSame(['issue_id' => $sink->id, 'title' => 'Leakage', 'count' => 2], array_slice($profile['other_issues'][0], 0, 3));
        $this->assertStringStartsWith('2026-06-01', $profile['other_issues'][0]['last_reported_at']);
    }

    public function test_replacing_splits_the_history_by_date(): void
    {
        $before = $this->report($this->freezer, '2026-02-01');
        $after = $this->report($this->freezer, '2026-08-01');
        $old = $this->unit(data: ['name' => 'Old']);

        $this->postJson($this->url("/equipment/{$old}/replace"), ['date' => '2027-01-01'], $this->headers())->assertJsonValidationErrors('date');
        $this->postJson($this->url("/equipment/{$old}/replace"), ['date' => '2026-06-01'], $this->headers())
            ->assertOk()->assertJsonPath('data.status.value', 'replaced')->assertJsonPath('data.stay.to_date', '2026-06-01');
        $this->postJson($this->url("/equipment/{$old}/replace"), ['date' => '2026-06-02'], $this->headers())->assertJsonValidationErrors('status');
        // Marked replaced by mistake: another status puts it back, then it is replaced again.
        $this->patchJson($this->url("/equipment/{$old}"), ['status' => 'active'], $this->headers())
            ->assertOk()->assertJsonPath('data.status.value', 'active')->assertJsonPath('data.stay.to_date', null)->assertJsonPath('data.issues_count', 2);
        $this->postJson($this->url("/equipment/{$old}/replace"), ['date' => '2026-06-01'], $this->headers())->assertOk();
        $this->patchJson($this->url("/equipment/{$old}"), ['status' => 'replaced', 'notes' => 'Scrapped'], $this->headers())->assertOk();
        $new = $this->unit(data: ['name' => 'New', 'installed_on' => '2026-06-02']);

        $this->assertSame([$before->id], $this->issueIds($old));
        $this->assertSame([$after->id], $this->issueIds($new));
        $profile = $this->profile();
        $this->assertSame([$new], array_column($profile['equipment'], 'id'));
        $this->assertSame([$old], array_column($profile['past_equipment'], 'id'));
        $this->assertSame([], $profile['other_issues']);

        // The installation date carries the first stay with it; what falls
        // outside every stay goes back to the store's other issues.
        $this->patchJson($this->url("/equipment/{$new}"), ['installed_on' => '2026-09-01'], $this->headers())
            ->assertOk()->assertJsonPath('data.stay.from_date', '2026-09-01')->assertJsonPath('data.issues_count', 0);
        $this->assertSame(1, $this->profile()['other_issues'][0]['count']);
        $this->patchJson($this->url("/equipment/{$old}"), ['installed_on' => '2026-07-01'], $this->headers())->assertJsonValidationErrors('installed_on');
    }

    public function test_a_moved_unit_keeps_its_history_at_both_stores(): void
    {
        $atFirst = $this->report($this->freezer, '2026-03-01');
        $atSecond = $this->report($this->freezer, '2026-09-01', $this->other);
        $this->report($this->freezer, '2026-04-01', $this->other);
        $unit = $this->unit(data: ['installed_on' => '2026-01-01']);
        $move = fn (array $body) => $this->postJson($this->url("/equipment/{$unit}/move"), $body, $this->headers());

        $move(['store' => '03795-00001', 'date' => '2026-06-01'])->assertJsonValidationErrors('store');
        $move(['store' => 'nowhere', 'date' => '2026-06-01'])->assertJsonValidationErrors('store');
        $move(['store' => '03795-00002', 'date' => '2025-12-31'])->assertJsonValidationErrors('date');
        $move(['store' => '03795-00002', 'date' => '2026-06-01'])
            ->assertOk()->assertJsonPath('data.stay.moved_to', '03795-00002');

        $this->assertSame([$atFirst->id], $this->issueIds($unit));
        $this->assertSame([$atSecond->id], $this->issueIds($unit, $this->other));
        $this->assertSame([$unit], array_column($this->profile()['past_equipment'], 'id'));
        $this->assertSame([], $this->profile()['equipment']);
        $this->assertSame([$unit], array_column($this->profile($this->other)['equipment'], 'id'));

        // Only the store it is at changes it.
        $this->patchJson($this->url("/equipment/{$unit}"), ['name' => 'x'], $this->headers())->assertNotFound();
        $move(['store' => '03795-00002', 'date' => '2026-07-01'])->assertNotFound();
        $this->deleteJson($this->url("/equipment/{$unit}"), [], $this->headers())->assertNotFound();
        $this->patchJson($this->url("/equipment/{$unit}", $this->other), ['name' => 'Moved'], $this->headers())->assertOk();
    }

    public function test_deleted_tickets_are_left_out_and_cancelled_issues_are_listed_but_not_counted(): void
    {
        $gone = $this->report($this->freezer, '2026-02-01');
        $gone->ticket->delete();
        $cancelled = $this->report($this->freezer, '2026-03-01', status: 'cancelled');
        $closed = $this->report($this->freezer, '2026-04-01', status: 'closed');
        $open = $this->report($this->freezer, '2026-05-01');
        $unit = $this->unit();

        $this->assertSame([$open->id, $closed->id, $cancelled->id], $this->issueIds($unit));
        $this->assertSame([$open->id], $this->issueIds($unit, query: '?open_only=1'));
        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())
            ->assertJsonPath('issues_count', 2)->assertJsonPath('open_issues_count', 1);
        $this->assertSame(2, $this->profile()['issues_total']);
        $this->getJson($this->url("/equipment/{$unit}/issues?per_page=1&page=2"), $this->headers())
            ->assertJsonPath('data.0.ticket_issue_id', $closed->id)->assertJsonPath('total', 3);
    }

    public function test_costs_match_the_tickets_cost(): void
    {
        $row = $this->report($this->freezer, '2026-05-05');
        $unit = $this->unit();
        $payment = DB::table('payments')->insertGetId(['total' => 120.5, 'paid_at' => '2026-05-06', 'created_at' => now(), 'updated_at' => now()]);
        $line = DB::table('payment_lines')->insertGetId(['payment_id' => $payment, 'type' => 'fixed', 'amount' => 120.5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_line_ticket_issue')->insert(['payment_line_id' => $line, 'ticket_issue_id' => $row->id]);

        $this->getJson($this->url("/equipment/{$unit}/costs"), $this->headers())
            ->assertOk()
            ->assertExactJson(['total' => '120.50', 'by_issue' => [['ticket_issue_id' => $row->id, 'total' => '120.50']]]);
        $this->getJson($this->url("/tickets/{$row->ticket_id}/issues/{$row->id}"), $this->headers())
            ->assertOk()->assertJsonPath('data.costs.total_actual', '120.50');
        $this->assertStringNotContainsString('120.5', $this->getJson($this->url("/equipment/{$unit}"), $this->headers())->getContent());
    }

    public function test_photos_belong_to_their_unit_and_full_view_leads(): void
    {
        Storage::fake('public');
        $unit = $this->unit();
        $second = $this->unit('Upright Freezer');
        $upload = fn (string $type, UploadedFile $file) => $this->post($this->url("/equipment/{$unit}/photos"), ['photo_type' => $type, 'files' => [$file]], $this->headers());

        $tag = $upload('serial_tag', UploadedFile::fake()->image('tag.jpg'))->assertCreated()->json('data.0.id');
        $full = $upload('full_view', UploadedFile::fake()->image('full.jpg'))->assertCreated()->json('data.0');
        $upload('selfie', UploadedFile::fake()->image('a.jpg'))->assertJsonValidationErrors('photo_type');
        $upload('full_view', UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'))->assertJsonValidationErrors('files.0');

        $read = $this->getJson($this->url("/equipment/{$unit}"), $this->headers())->assertOk();
        $read->assertJsonPath('photo_url', $full['url'])->assertJsonCount(2, 'photos')->assertJsonPath('photos.0.photo_type', 'serial_tag');

        // A replaced file is still a photo of the same kind.
        $new = $this->post("/api/attachments/{$tag}/edit", ['file' => UploadedFile::fake()->image('tag2.jpg')], $this->headers())->assertOk()->json('data.id');
        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())
            ->assertJsonCount(2, 'photos')->assertJsonPath('photos.1.id', $new)->assertJsonPath('photos.1.photo_type', 'serial_tag');

        $this->deleteJson($this->url("/equipment/{$second}/photos/{$new}"), [], $this->headers())->assertNotFound();
        $this->deleteJson($this->url("/equipment/{$unit}/photos/{$new}"), [], $this->headers())->assertNoContent();
        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())->assertJsonCount(1, 'photos');
    }

    public function test_a_field_added_on_one_unit_is_on_every_unit_of_the_type_with_its_own_value(): void
    {
        $here = $this->unit('Walk-in Freezer', ['details' => [['name' => 'Voltage', 'value' => '208V']]]);
        $there = $this->postJson($this->url('/equipment', $this->other), ['equipment_type_id' => $this->type('Walk-in Freezer')->id, 'name' => 'Freezer B'], $this->headers())->json('data.id');
        $vcm = $this->unit('VCM');

        $field = $this->getJson($this->url("/equipment/{$here}"), $this->headers())->assertJsonPath('details.0.value', '208V')->json('details.0.field_id');
        $this->getJson($this->url("/equipment/{$there}", $this->other), $this->headers())
            ->assertJsonPath('details', [['field_id' => $field, 'name' => 'Voltage', 'value' => null]]);
        $this->getJson($this->url("/equipment/{$vcm}"), $this->headers())->assertJsonPath('details', []);

        // The same name again is the same field; a field not sent is left alone.
        $this->patchJson($this->url("/equipment/{$there}", $this->other), ['details' => [['name' => ' voltage ', 'value' => '120V'], ['name' => 'Refrigerant', 'value' => 'R-404A']]], $this->headers())
            ->assertOk()->assertJsonPath('data.details.0', ['field_id' => $field, 'name' => 'Voltage', 'value' => '120V'])->assertJsonCount(2, 'data.details');
        $this->patchJson($this->url("/equipment/{$here}"), ['name' => 'Freezer A'], $this->headers())->assertJsonPath('data.details.0.value', '208V');
        $this->patchJson($this->url("/equipment/{$here}"), ['details' => [['field_id' => $field, 'value' => null]]], $this->headers())->assertJsonPath('data.details.0.value', null);

        $this->patchJson($this->url("/equipment/{$vcm}"), ['details' => [['field_id' => $field, 'value' => 'x'], ['value' => 'y']]], $this->headers())
            ->assertJsonValidationErrors(['details.0.field_id', 'details.1.name']);
    }

    public function test_a_types_fields_are_renamed_removed_and_brought_back(): void
    {
        $type = $this->type('Walk-in Freezer')->id;
        $unit = $this->unit('Walk-in Freezer', ['details' => [['name' => 'Volts', 'value' => '208V'], ['name' => 'Gas', 'value' => 'R-404A']]]);
        $volts = $this->getJson($this->url("/equipment/{$unit}"), $this->headers())->json('details.0.field_id');

        $this->patchJson("/api/equipment-types/{$type}", ['fields' => [['id' => $volts, 'name' => 'Voltage'], ['name' => 'Size']]], $this->headers())
            ->assertOk()->assertJsonPath('data.fields.*.name', ['Voltage', 'Size']);
        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())
            ->assertJsonPath('details.*.name', ['Voltage', 'Size'])->assertJsonPath('details.0.value', '208V');

        $this->patchJson("/api/equipment-types/{$type}", ['fields' => [['id' => $volts, 'name' => 'Voltage'], ['name' => 'gas']]], $this->headers())->assertOk();
        $this->getJson($this->url("/equipment/{$unit}"), $this->headers())
            ->assertJsonPath('details.*.name', ['Voltage', 'Gas'])->assertJsonPath('details.1.value', 'R-404A');

        $this->patchJson("/api/equipment-types/{$type}", ['fields' => [['name' => 'Size'], ['name' => 'SIZE'], ['id' => 9999, 'name' => 'x']]], $this->headers())
            ->assertJsonValidationErrors(['fields.0.name', 'fields.2.id']);
        $this->patchJson("/api/equipment-types/{$type}", ['issue_ids' => []], $this->headers())->assertJsonCount(2, 'data.fields');
    }

    public function test_bad_input_is_refused_and_another_stores_unit_is_not_found(): void
    {
        $this->postJson($this->url('/equipment'), [], $this->headers())
            ->assertJsonValidationErrors(['equipment_type_id', 'name']);
        $this->postJson($this->url('/equipment'), [
            'equipment_type_id' => 9999, 'name' => 'x', 'status' => 'replaced', 'installed_on' => '2027-01-01', 'serial_number' => 12,
        ], $this->headers())->assertJsonValidationErrors(['equipment_type_id', 'status', 'installed_on', 'serial_number']);

        $unit = $this->unit();
        foreach (['', '/issues', '/costs'] as $read) {
            $this->getJson($this->url("/equipment/{$unit}{$read}", $this->other), $this->headers())->assertNotFound();
        }
        $this->postJson($this->url("/equipment/{$unit}/replace", $this->other), [], $this->headers())->assertNotFound();
        $this->patchJson($this->url("/equipment/{$unit}", $this->other), ['name' => ''], $this->headers())->assertNotFound();
    }

    public function test_the_profile_reads_in_the_same_number_of_queries_however_many_units(): void
    {
        $this->report($this->freezer, '2026-05-05');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->profile();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->unit();
        $one = $count();
        $this->unit('Upright Freezer');
        $this->unit('VCM');
        $this->unit('Safe');

        $this->assertSame($one, $count());
    }
}
