<?php

namespace App\Http\Requests;

use App\Enums\StockMovementType;
use App\Models\Part;
use App\Models\StockBalance;
use App\Models\StorageLocation;
use App\Models\Technician;
use App\Services\TripService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** One of our technicians, signed in, records as himself and as of now, whatever he sends. */
    protected function prepareForValidation(): void
    {
        if ($technician = $this->recordingTechnician()) {
            $this->merge(['technician_id' => $technician->id, 'moved_at' => now()->toDateTimeString()]);
        }
    }

    protected function recordingTechnician(): ?Technician
    {
        return app(TripService::class)->technicianOf($this->user());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'moved_at' => ['required', 'date'],
            // Only what a person records by hand. Bought comes from a parts
            // payment line, stock_count from applying a count, undone from
            // marking a movement mistaken.
            'type' => ['required', Rule::in(array_map(fn (StockMovementType $t) => $t->value, StockMovementType::manual()))],
            'storage_location_id' => ['nullable', 'integer', 'exists:storage_locations,id'],
            // Old history fields; who paid is recorded on the payment instead.
            'paid_by' => ['nullable', Rule::in(['us', 'technician'])],
            'paid_by_technician_id' => ['nullable', 'required_if:paid_by,technician', 'integer', 'exists:technicians,id'],
            // The ticket issue the parts were used on -- only on a `used` movement.
            'ticket_issue_id' => ['nullable', 'integer', 'exists:ticket_issues,id', Rule::prohibitedIf(fn () => $this->input('type') !== StockMovementType::Used->value)],
            // The technician who did it (took the parts, moved them, ...). Optional,
            // except when the parts go to or come from what he carries.
            'technician_id' => ['nullable', Rule::requiredIf(fn () => $this->isWithTechnician()), 'integer', 'exists:technicians,id'],
            'body' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.part_id' => ['required', 'integer', 'exists:parts,id'],
            'lines.*.storage_location_id' => ['required', 'integer', 'exists:storage_locations,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.direction' => ['nullable', 'integer', 'in:-1,1'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            // Serial-tracked parts name each piece: one serial per unit of quantity.
            'lines.*.serials' => ['nullable', 'array'],
            'lines.*.serials.*' => ['string', 'max:255'],
            'notes' => ['nullable', 'array'],
            'notes.*.body' => ['required_with:notes.*', 'string'],
            'notes.*.type' => ['nullable', 'string'],
            'notes.*.files' => ['nullable', 'array'],
            'notes.*.files.*' => ['file', 'max:10240'],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:10240'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $type = StockMovementType::tryFrom((string) $this->input('type'));

            if (! $type) {
                return;
            }

            $this->checkCarried($validator, $type);

            foreach ((array) $this->input('lines', []) as $i => $line) {
                // A type that moves both ways (moved) needs each
                // line to say which way it goes; the rest take it from the type.
                if ($type->defaultDirection() === 0 && ! $this->isWithTechnician() && ! isset($line['direction'])) {
                    $validator->errors()->add(
                        "lines.{$i}.direction",
                        "A {$type->label()} movement must state a direction (-1 out, 1 in) on every line."
                    );

                    continue;
                }

                $this->checkAvailableStock($validator, $type, $i, $line);
                $this->checkSerials($validator, $i, $line);
            }
        });
    }

    private function isWithTechnician(): bool
    {
        return in_array(StockMovementType::tryFrom((string) $this->input('type')), StockMovementType::withTechnician(), true);
    }

    /**
     * What a technician carries only goes in and out by its own words: taken,
     * brought back, used, damaged or lost. A technician uses only his own.
     */
    private function checkCarried(Validator $validator, StockMovementType $type): void
    {
        $lines = (array) $this->input('lines', []);
        $carried = StorageLocation::withTrashed()->with('technician')->whereNotNull('technician_id')
            ->whereIn('id', array_filter(array_map(fn ($l) => (int) ($l['storage_location_id'] ?? 0), $lines)))->get()->keyBy('id');
        if ($carried->isEmpty()) {
            return;
        }

        $own = $this->recordingTechnician();
        foreach ($lines as $i => $line) {
            $location = $carried->get((int) ($line['storage_location_id'] ?? 0));
            if ($location === null) {
                continue;
            }
            if (! in_array($type, [StockMovementType::Used, StockMovementType::DamagedLost], true)) {
                $validator->errors()->add("lines.{$i}.storage_location_id", "That is what {$location->name} has with them: pick a storage location.");
            } elseif ($own !== null && $own->id !== $location->technician_id) {
                $validator->errors()->add("lines.{$i}.storage_location_id", "{$location->name} has that part, not you.");
            }
        }
    }

    /**
     * A serial-tracked part needs exactly one serial per piece; other parts
     * take none. Whether each unit is really where the line says is checked
     * by StockService when the movement is written.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkSerials(Validator $validator, int|string $index, array $line): void
    {
        if (empty($line['part_id'])) {
            return;
        }

        $part = Part::query()->find($line['part_id']);
        $serials = array_filter((array) ($line['serials'] ?? []), fn ($s) => is_string($s) && trim($s) !== '');

        if ($part === null) {
            return;
        }

        if (! $part->track_serials) {
            if ($serials !== []) {
                $validator->errors()->add("lines.{$index}.serials", "{$part->name} is not tracked by serial number.");
            }

            return;
        }

        if (count(array_unique(array_map('trim', $serials))) !== count($serials)) {
            $validator->errors()->add("lines.{$index}.serials", 'The same serial number is on this line twice.');

            return;
        }

        $quantity = (string) ($line['quantity'] ?? '0');
        if (! is_numeric($quantity) || bccomp($quantity, (string) count($serials), 2) !== 0) {
            $validator->errors()->add(
                "lines.{$index}.serials",
                "{$part->name} is tracked by serial number: give one serial for each piece ({$quantity} needed, ".count($serials).' given).'
            );
        }
    }

    /**
     * What the movement being edited took out of this part and location: it
     * is put back before the new version is written. Nothing on create.
     */
    protected function givenBackByEdit(int $partId, int $locationId): string
    {
        return '0';
    }

    /**
     * ADVISORY ONLY — this exists so the user gets a useful message before the
     * write is attempted. It is inherently TOCTOU-vulnerable (two concurrent
     * draws can both pass it), so it is NOT the guard. The authoritative check
     * lives in StockService::applyLine(), after the balance row is locked. Do
     * not delete that one as redundant.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkAvailableStock(Validator $validator, StockMovementType $type, int|string $index, array $line): void
    {
        $direction = $type === StockMovementType::Taken || $type === StockMovementType::BroughtBack
            ? -1
            : (int) ($line['direction'] ?? $type->defaultDirection());

        if ($direction >= 0 || empty($line['part_id']) || empty($line['storage_location_id'])) {
            return;
        }

        // Brought back: what leaves is what the technician carries, not the shelf.
        $from = $type === StockMovementType::BroughtBack
            ? StorageLocation::withTrashed()->where('technician_id', (int) $this->input('technician_id'))->first()
            : StorageLocation::withTrashed()->find($line['storage_location_id']);
        $available = $from === null ? '0' : (string) (StockBalance::query()
            ->where('part_id', $line['part_id'])
            ->where('storage_location_id', $from->id)
            ->value('quantity') ?? '0');
        if ($from !== null) {
            $available = bcadd($available, $this->givenBackByEdit((int) $line['part_id'], $from->id), 2);
        }

        if (bccomp((string) ($line['quantity'] ?? '0'), $available, 2) > 0) {
            $validator->errors()->add(
                "lines.{$index}.quantity",
                $type === StockMovementType::BroughtBack || $from?->technician_id !== null
                    ? "They have only {$available} of this part with them."
                    : "Only {$available} of this part are at that location."
            );
        }
    }
}
