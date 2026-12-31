<?php

namespace App\Http\Controllers;

use App\Enums\StockMovementType;
use App\Http\Requests\EditStockMovementRequest;
use App\Http\Requests\StoreStockMovementRequest;
use App\Models\StockMovement;
use App\Models\Technician;
use App\Services\AttachmentService;
use App\Services\NoteService;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockMovementController extends Controller
{
    public function __construct(
        private StockService $stock,
        private NoteService $notes,
        private AttachmentService $attachments,
    ) {}

    public function index(Request $request)
    {
        return $this->stock->listMovements($request->only([
            'types',
            'part_ids',
            'storage_location_ids',
            'paid_by',
            'paid_by_technician_ids',
            'done_by_technician_ids',
            'ticket_issue_ids',
            'stock_count_id',
            'payment_id',
            'moved_from',
            'moved_to',
            'per_page',
            'sort',
            'dir',
        ]));
    }

    /** What every technician has with him now. */
    public function held(): JsonResponse
    {
        return response()->json(['data' => $this->stock->held()]);
    }

    /**
     * Record stock moving by hand: used (optionally on a ticket issue),
     * returned, moved, taken by a technician, brought back, opening stock, damaged or lost. Serial-tracked parts
     * name their pieces on each line (`serials[]`).
     *
     * One of our technicians, signed in, always records as himself and as of
     * now (StoreStockMovementRequest): the history can be trusted on who and when.
     */
    public function store(StoreStockMovementRequest $request): JsonResponse
    {
        $movement = DB::transaction(fn () => $this->write($request));

        return response()->json(['data' => $this->stock->presentMovement($this->load($movement))], 201);
    }

    /**
     * Edit a movement recorded by hand: the old one is marked mistaken (its
     * equal-and-opposite undo is written, exactly as for "mistaken") and the
     * new version is recorded in its place, naming the one it replaces and
     * who edited it. Its notes and files move to the new version. Same body
     * as create.
     */
    public function edit(EditStockMovementRequest $request, StockMovement $stockMovement): JsonResponse
    {
        if ($stockMovement->mistaken) {
            throw ValidationException::withMessages([
                'status' => 'This movement was already edited or marked as a mistake.',
            ]);
        }
        if (! in_array($stockMovement->type, StockMovementType::manual(), true)) {
            throw ValidationException::withMessages([
                'status' => match ($stockMovement->type) {
                    StockMovementType::Bought => 'These parts were bought on a payment: edit that payment instead.',
                    StockMovementType::StockCount => 'This is a stock count correction: count again instead.',
                    default => 'This movement cannot be edited.',
                },
            ]);
        }

        $revision = DB::transaction(function () use ($request, $stockMovement) {
            $this->stock->reverse($stockMovement);

            $revision = $this->write($request, [
                'revision_of_id' => $stockMovement->id,
                'edited_by' => $request->user()?->getKey(),
            ]);
            $stockMovement->moveNotesAndAttachmentsTo($revision);

            return $revision;
        });

        return response()->json([
            'data' => $this->stock->presentMovement($this->load($revision->refresh())),
            'replaced' => $this->stock->presentMovement($this->load($stockMovement->refresh())),
        ]);
    }

    /**
     * Record the movement in the request, with its files and notes.
     *
     * @param  array<string, mixed>  $extra  more header columns (an edit's revision fields)
     */
    private function write(StoreStockMovementRequest $request, array $extra = []): StockMovement
    {
        $data = $request->validated();
        $type = StockMovementType::from($data['type']);

        $movement = $this->stock->record(
            [
                'moved_at' => $data['moved_at'],
                'type' => $type,
                'storage_location_id' => $data['storage_location_id'] ?? null,
                'paid_by' => $data['paid_by'] ?? null,
                'paid_by_technician_id' => $data['paid_by_technician_id'] ?? null,
                'technician_id' => $data['technician_id'] ?? null,
                'ticket_issue_id' => $type === StockMovementType::Used ? ($data['ticket_issue_id'] ?? null) : null,
                'body' => $data['body'] ?? null,
                ...$extra,
            ],
            in_array($type, StockMovementType::withTechnician(), true)
                ? $this->stock->technicianLines($type, Technician::withTrashed()->findOrFail($data['technician_id']), $data['lines'])
                : array_map(fn (array $line) => $line + ['direction' => $type->defaultDirection()], $data['lines']),
        );

        $this->attachments->store($movement, (array) $request->file('files', []));

        foreach ($data['notes'] ?? [] as $i => $note) {
            $this->notes->store(
                $movement,
                $note['body'],
                $note['type'] ?? null,
                (array) $request->file("notes.{$i}.files", []),
            );
        }

        return $movement;
    }

    public function show(StockMovement $stockMovement): JsonResponse
    {
        return response()->json(['data' => $this->stock->presentMovement($this->load($stockMovement))]);
    }

    /**
     * Flag a movement as a mistake and write the equal-and-opposite correction.
     * The original stays exactly as recorded — the ledger is append-only.
     */
    public function mistaken(StockMovement $stockMovement): JsonResponse
    {
        // Parts bought on a payment are undone with the payment (edit it or
        // mark it mistaken), so the payment and the shelf never disagree.
        if ($stockMovement->type === StockMovementType::Bought && $stockMovement->payment_line_id !== null && ! $stockMovement->mistaken) {
            throw ValidationException::withMessages([
                'status' => 'These parts were bought on a payment: edit that payment or mark it mistaken instead.',
            ]);
        }

        $reversal = $this->stock->reverse($stockMovement);

        return response()->json([
            'data' => $this->stock->presentMovement($this->load($stockMovement->refresh())),
            'reversal' => $this->stock->presentMovement($this->load($reversal)),
        ]);
    }

    private function load(StockMovement $movement): StockMovement
    {
        return $movement->load(StockService::MOVEMENT_WITH);
    }
}
