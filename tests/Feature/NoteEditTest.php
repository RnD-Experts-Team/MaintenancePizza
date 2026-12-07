<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\Store;
use App\Models\Ticket;
use App\Models\TicketIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * "Press edit and get the same dialog back" -- editing an update already on a
 * ticket, and keeping what it replaced.
 *
 * The edit takes the three things the "Add update" dialog asks for (the text,
 * who can see it, its photos) plus the photos to take off. Every edit stores
 * the version it replaced, so the Activity feed can mark the entry edited and
 * show what it used to say.
 */
class NoteEditTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Store $store;

    private Ticket $ticket;

    private TicketIssue $oven;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->fakeAuthServer();

        $this->store = Store::factory()->create();
        $this->ticket = Ticket::factory()->for($this->store)->create();
        $this->oven = TicketIssue::factory()->for($this->ticket)->create([
            'issue_id' => Issue::factory()->create(['title' => 'Oven'])->id,
            'other_title' => null,
        ]);
    }

    private function ticketUrl(string $path = ''): string
    {
        return "/api/stores/{$this->store->store_number}/tickets/{$this->ticket->id}{$path}";
    }

    /**
     * The "Add update" dialog: a note on the issue, with a photo.
     *
     * @return array<string, mixed>
     */
    private function addUpdate(string $body = 'Burner looks cracked', bool $private = false): array
    {
        return $this->post($this->ticketUrl("/issues/{$this->oven->id}/notes"), [
            'body' => $body,
            'is_private' => $private ? '1' : '0',
            'files' => [UploadedFile::fake()->image('before.jpg')],
        ], $this->headers())->assertCreated()->json('data');
    }

    public function test_a_fresh_update_says_it_was_never_edited(): void
    {
        $note = $this->addUpdate();

        $this->assertNull($note['edited_at']);
        $this->assertSame([], $note['revisions']);
    }

    public function test_editing_changes_the_text_and_keeps_what_it_replaced(): void
    {
        $note = $this->addUpdate('Burner looks cracked');

        $edited = $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), [
            'body' => 'Burner is cracked, ordered a new one',
        ], $this->headers())->assertOk()->json('data');

        $this->assertSame('Burner is cracked, ordered a new one', $edited['body']);
        $this->assertNotNull($edited['edited_at']);

        $this->assertCount(1, $edited['revisions']);
        $this->assertSame('Burner looks cracked', $edited['revisions'][0]['body']);
        $this->assertSame($this->authUser->id, $edited['revisions'][0]['edited_by']['id']);
        $this->assertSame('before.jpg', $edited['revisions'][0]['attachments'][0]['original_name']);
    }

    public function test_the_versions_come_back_newest_first(): void
    {
        $note = $this->addUpdate('first');

        foreach (['second', 'third'] as $body) {
            $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), ['body' => $body], $this->headers())->assertOk();
        }

        $read = $this->getJson($this->ticketUrl('/notes'), $this->headers())->assertOk()->json('data.0');

        $this->assertSame('third', $read['body']);
        $this->assertSame(['second', 'first'], array_column($read['revisions'], 'body'));
    }

    public function test_photos_are_added_and_taken_off_and_the_old_version_still_shows_the_removed_one(): void
    {
        $note = $this->addUpdate();
        $before = $note['attachments'][0];

        // Multipart cannot ride on a real PATCH, so the dashboard spoofs the
        // method -- exactly as it does for every other upload.
        $edited = $this->post($this->ticketUrl("/notes/{$note['id']}"), [
            '_method' => 'PATCH',
            'body' => 'Replaced the burner',
            'files' => [UploadedFile::fake()->image('after.jpg')],
            'remove_attachment_ids' => [$before['id']],
        ], $this->headers())->assertOk()->json('data');

        $this->assertSame(['after.jpg'], array_column($edited['attachments'], 'original_name'));

        // The version it replaced still names the photo that was taken off,
        // because attachments are soft-deleted, not destroyed.
        $this->assertSame(['before.jpg'], array_column($edited['revisions'][0]['attachments'], 'original_name'));
        $this->assertDatabaseHas('attachments', ['id' => $before['id']]);
        $this->assertNotEmpty($before['path']);
        Storage::disk('public')->assertExists($before['path']);
    }

    public function test_a_photo_that_is_not_on_the_note_is_refused(): void
    {
        $note = $this->addUpdate();
        $other = $this->addUpdate('another update');

        $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), [
            'body' => 'still cracked',
            'remove_attachment_ids' => [$other['attachments'][0]['id']],
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors('remove_attachment_ids');

        // Nothing was written: no revision, no edit mark.
        $read = $this->getJson($this->ticketUrl('/notes'), $this->headers())->assertOk()->json('data');
        $mine = collect($read)->firstWhere('id', $note['id']);
        $this->assertNull($mine['edited_at']);
        $this->assertSame([], $mine['revisions']);
    }

    public function test_an_update_cannot_be_emptied(): void
    {
        $note = $this->addUpdate();

        $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), ['body' => ''], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');
    }

    public function test_who_can_see_it_changes_with_the_edit_and_is_left_alone_when_not_sent(): void
    {
        $note = $this->addUpdate('Vendor quoted $900', true);

        // Not sent: it stays private, and the lock keeps saying who hid it.
        $sameLock = $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), ['body' => 'Vendor quoted $950'], $this->headers())
            ->assertOk()->json('data');
        $this->assertTrue($sameLock['is_private']);
        $this->assertSame($note['locked_at'], $sameLock['locked_at']);

        // Sent: the note opens up to the store.
        $opened = $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), [
            'body' => 'Vendor quoted $950', 'is_private' => false,
        ], $this->headers())->assertOk()->json('data');
        $this->assertFalse($opened['is_private']);
        $this->assertCount(1, $this->getJson($this->ticketUrl('/notes'), $this->headers())->json('data'));
    }

    public function test_the_activity_feed_marks_the_entry_edited_and_leaves_it_where_it_was(): void
    {
        $note = $this->addUpdate('Burner looks cracked');

        $url = $this->ticketUrl("/issues/{$this->oven->id}");
        $before = collect($this->getJson($url, $this->headers())->assertOk()->json('data.timeline'))
            ->firstWhere('kind', 'note');
        $this->assertFalse($before['edited']);

        $this->travel(1)->hours();
        $this->patchJson($this->ticketUrl("/notes/{$note['id']}"), ['body' => 'Burner is cracked'], $this->headers())->assertOk();

        $after = collect($this->getJson($url, $this->headers())->assertOk()->json('data.timeline'))
            ->firstWhere('kind', 'note');

        $this->assertTrue($after['edited']);
        $this->assertSame('Note: Burner is cracked', $after['text']);
        // An edit corrects what was said; it does not move the entry.
        $this->assertSame($before['at'], $after['at']);
    }

    public function test_only_a_note_on_this_ticket_can_be_edited_here(): void
    {
        $elsewhere = Ticket::factory()->for($this->store)->create();
        $foreign = $elsewhere->notes()->create(['body' => 'other ticket']);

        $this->patchJson($this->ticketUrl("/notes/{$foreign->id}"), ['body' => 'nope'], $this->headers())
            ->assertNotFound();

        // ...and the ticket must be the store's in the URL.
        $mine = $this->addUpdate();
        $otherStore = Store::factory()->create();
        $this->patchJson(
            "/api/stores/{$otherStore->store_number}/tickets/{$this->ticket->id}/notes/{$mine['id']}",
            ['body' => 'nope'],
            $this->headers(),
        )->assertNotFound();
    }

    public function test_a_ticket_at_no_store_is_edited_through_the_storeless_route(): void
    {
        $offsite = Ticket::factory()->create(['store_id' => null, 'other_store' => 'Warehouse']);
        $note = $offsite->notes()->create(['body' => 'dropped the oven off']);

        $this->patchJson("/api/tickets/{$offsite->id}/notes/{$note->id}", [
            'body' => 'dropped the oven off at the warehouse',
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.body', 'dropped the oven off at the warehouse')
            ->assertJsonPath('data.revisions.0.body', 'dropped the oven off');
    }
}
