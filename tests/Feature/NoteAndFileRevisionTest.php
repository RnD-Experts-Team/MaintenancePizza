<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Note;
use App\Models\Technician;
use App\Models\TicketIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Editing a note and replacing a file: the old version is kept, marked
 * mistaken, and left out of every list and count; the new one takes its
 * place, says who edited it and carries the earlier versions as history.
 */
class NoteAndFileRevisionTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 12:00:00');
        Storage::fake('public');
        $this->fakeAuthServer();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function trip(): array
    {
        $technician = Technician::factory()->create();

        return $this->postJson('/api/trips', ['technician_id' => $technician->id, 'planned_date' => '2026-11-10'], $this->headers())
            ->assertCreated()->json('data');
    }

    private function ticketUrl(TicketIssue $issue): string
    {
        return "/api/stores/{$issue->ticket->store->store_number}/tickets/{$issue->ticket_id}";
    }

    public function test_editing_a_note_keeps_the_old_version_as_history_and_lists_only_the_new_one(): void
    {
        $trip = $this->trip();
        $note = $this->postJson("/api/trips/{$trip['id']}/notes", ['body' => 'Gate code 1234'], $this->headers())->assertCreated()->json('data');

        Carbon::setTestNow('2026-11-10 13:00:00');
        $edited = $this->postJson("/api/notes/{$note['id']}/edit", ['body' => 'Gate code 4321'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.body', 'Gate code 4321')
            ->assertJsonPath('data.edited_by.name', 'Dana Whitfield')
            ->assertJsonPath('data.history.0.id', $note['id'])
            ->assertJsonPath('data.history.0.body', 'Gate code 1234')
            ->assertJsonPath('data.history.0.written_by.name', 'Dana Whitfield')
            ->json('data');
        $this->assertSame($note['created_at'], $edited['created_at']);

        $this->getJson("/api/trips/{$trip['id']}", $this->headers())->assertOk()
            ->assertJsonCount(1, 'data.notes')
            ->assertJsonPath('data.notes.0.id', $edited['id']);
        $this->assertTrue(Note::query()->withoutGlobalScope(Note::LIVE_SCOPE)->findOrFail($note['id'])->mistaken);

        // The old version can't be edited; the new one can, and history grows.
        $this->postJson("/api/notes/{$note['id']}/edit", ['body' => 'x'], $this->headers())->assertNotFound();
        $this->postJson("/api/notes/{$edited['id']}/edit", ['body' => 'Gate code 4321 (back gate)'], $this->headers())
            ->assertOk()->assertJsonCount(2, 'data.history');

        $this->postJson("/api/notes/{$edited['id']}/edit", ['body' => 'nope'], $this->headers())->assertNotFound();
    }

    public function test_an_unchanged_note_is_refused(): void
    {
        $trip = $this->trip();
        $note = $this->postJson("/api/trips/{$trip['id']}/notes", ['body' => 'Same'], $this->headers())->assertCreated()->json('data');

        $this->postJson("/api/notes/{$note['id']}/edit", ['body' => ' Same '], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_a_ticket_note_is_edited_through_its_ticket_and_its_files_follow_it(): void
    {
        $issue = TicketIssue::factory()->create();
        $note = $this->post("{$this->ticketUrl($issue)}/notes", [
            'body' => 'Compresor is loud',
            'files' => [UploadedFile::fake()->image('noise.jpg')],
        ], $this->headers())->assertCreated()->json('data');

        $edited = $this->postJson("{$this->ticketUrl($issue)}/notes/{$note['id']}/edit", ['body' => 'Compressor is loud'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.attachments.0.original_name', 'noise.jpg')
            ->json('data');

        $this->getJson("{$this->ticketUrl($issue)}/notes", $this->headers())->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $edited['id'])
            ->assertJsonPath('data.0.body', 'Compressor is loud');

        // A note on another ticket is not this ticket's to edit.
        $other = TicketIssue::factory()->create();
        $this->postJson("{$this->ticketUrl($other)}/notes/{$edited['id']}/edit", ['body' => 'x'], $this->headers())->assertNotFound();
    }

    public function test_a_private_note_is_edited_by_the_mos_only(): void
    {
        $issue = TicketIssue::factory()->create();
        $note = $this->postJson("{$this->ticketUrl($issue)}/notes", ['body' => 'Owner is unhappy', 'is_private' => true], $this->headers())
            ->assertCreated()->json('data');

        $this->postJson("{$this->ticketUrl($issue)}/notes/{$note['id']}/edit", ['body' => 'Owner is upset'], $this->headers())->assertForbidden();
        $this->postJson("/api/notes/{$note['id']}/edit", ['body' => 'Owner is upset'], $this->headers())
            ->assertOk()->assertJsonPath('data.is_private', true);
    }

    public function test_replacing_a_file_keeps_the_old_one_as_history_and_counts_only_the_new_one(): void
    {
        $trip = $this->trip();
        $old = $this->post("/api/trips/{$trip['id']}/attachments", ['files' => [UploadedFile::fake()->create('receipt-wrong.pdf', 10, 'application/pdf')]], $this->headers())
            ->assertCreated()->json('data.0');

        $new = $this->post("/api/attachments/{$old['id']}/edit", ['file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.original_name', 'receipt.pdf')
            ->assertJsonPath('data.edited_by.name', 'Dana Whitfield')
            ->assertJsonPath('data.history.0.id', $old['id'])
            ->assertJsonPath('data.history.0.original_name', 'receipt-wrong.pdf')
            ->json('data');

        $this->getJson("/api/trips/{$trip['id']}", $this->headers())->assertOk()
            ->assertJsonCount(1, 'data.attachments')
            ->assertJsonPath('data.attachments.0.id', $new['id']);
        $this->assertSame(1, Attachment::query()->count());
        $this->assertSame(2, Attachment::query()->withoutGlobalScope(Attachment::LIVE_SCOPE)->count());

        $this->post("/api/attachments/{$old['id']}/edit", ['file' => UploadedFile::fake()->create('x.pdf', 1)], $this->headers())->assertNotFound();
    }

    public function test_a_job_photo_stays_a_before_photo_when_replaced_on_its_ticket(): void
    {
        $issue = TicketIssue::factory()->create();
        $photo = $issue->attachments()->create(['path' => 'attachments/a.jpg', 'original_name' => 'Before - a.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);

        $this->post("{$this->ticketUrl($issue)}/attachments/{$photo->id}/edit", ['file' => UploadedFile::fake()->image('b.jpg')], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.original_name', 'Before - b.jpg')
            ->assertJsonPath('data.kind', 'before');
    }
}
