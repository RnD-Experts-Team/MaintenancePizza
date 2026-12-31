<?php

namespace App\Console\Commands;

use App\Models\Part;
use App\Models\PartCategory;
use App\Models\StockBalance;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\NoteService;
use App\Services\StockService;
use App\Support\NameKey;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Load the warehouse's own parts list: every part with its number, names, what
 * it is used for, photos, count and shelf.
 *
 *   php artisan maintenance:import-warehouse /path/to/plan --user=12 --location="Warehouse" --dry-run
 *
 * The folder holds plan.json ({parts: [{code, name, name_ar, category,
 * category_ar, condition, model, description, quantity, shelf, notes[], photos[]}]}) and a
 * photos folder. All or nothing. Running it again adds nothing: a part whose
 * number is already here is left alone. A part already here under the same name
 * gets the details it lacks, and its count only if it has no stock at the
 * location yet.
 */
class ImportWarehouse extends Command
{
    private const BODY = 'Counted in from the warehouse parts list';

    protected $signature = 'maintenance:import-warehouse
        {folder : The folder with plan.json and photos}
        {--user= : Id of the user everything is recorded as created by}
        {--location= : Name of the storage location (made if there is none)}
        {--dry-run : Do everything, report, then roll it all back}';

    protected $description = 'Load the warehouse parts list: parts, photos, counts and shelves';

    /** @var list<string> files written this run, removed if it is rolled back */
    private array $written = [];

    public function handle(StockService $stock, AttachmentService $attachments, NoteService $notes): int
    {
        $folder = rtrim((string) $this->argument('folder'), '/\\');
        $plan = is_file("{$folder}/plan.json") ? json_decode((string) file_get_contents("{$folder}/plan.json"), true) : null;
        if (! is_array($plan['parts'] ?? null)) {
            $this->error("No readable plan.json in {$folder}.");

            return self::FAILURE;
        }

        $user = User::query()->find((int) $this->option('user'));
        $locationName = trim((string) $this->option('location'));
        if ($user === null || $locationName === '') {
            $this->error('--user must name an existing user, and --location the storage location.');

            return self::FAILURE;
        }

        $missing = collect($plan['parts'])->flatMap(fn (array $p) => $p['photos'])->reject(fn (string $f) => is_file("{$folder}/photos/{$f}"));
        if ($missing->isNotEmpty()) {
            $this->error("{$missing->count()} photo(s) are not in the photos folder, the first: {$missing->first()}.");

            return self::FAILURE;
        }

        Auth::setUser($user);
        $count = ['parts added' => 0, 'parts matched by name' => 0, 'already imported' => 0, 'counts recorded' => 0, 'pieces counted' => '0.00', 'photos' => 0];

        DB::beginTransaction();
        try {
            $location = StorageLocation::query()->firstWhere('name', $locationName);
            if ($location === null) {
                $location = new StorageLocation(['name' => $locationName]);
                $location->created_by = $user->id;
                $location->save();
            }

            foreach ($plan['parts'] as $row) {
                if (Part::withTrashed()->where('code', $row['code'])->exists()) {
                    $count['already imported']++;

                    continue;
                }

                $part = $this->part($row, $user, $count);

                foreach ($row['notes'] as $note) {
                    $notes->store($part, $note, null, []);
                }

                $files = array_map(fn (string $f) => new UploadedFile("{$folder}/photos/{$f}", $f, 'image/jpeg', null, true), $row['photos']);
                foreach ($attachments->store($part, $files) as $attachment) {
                    $this->written[] = $attachment->path;
                    $count['photos']++;
                }

                if (bccomp((string) $row['quantity'], '0', 2) > 0) {
                    if (StockBalance::query()->where('part_id', $part->id)->where('storage_location_id', $location->id)->exists()) {
                        $this->warn("#{$row['code']} {$part->name}: already has stock here, so its count of {$row['quantity']} was left out.");
                    } else {
                        $stock->recordOpening($part->id, $location->id, (string) $row['quantity'], $this->shelf($location, $row['shelf'], $user), self::BODY);
                        $count['counts recorded']++;
                        $count['pieces counted'] = bcadd($count['pieces counted'], (string) $row['quantity'], 2);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->undo();

            throw $e;
        }

        $this->table(['What', 'How many'], collect($count)->map(fn ($n, $what) => [$what, $n])->values()->all());

        if ($this->option('dry-run')) {
            $this->undo();
            $this->info('DRY RUN: nothing was kept.');
        } else {
            DB::commit();
            $this->info('Saved.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int|string>  $count
     */
    private function part(array $row, User $user, array &$count): Part
    {
        $details = [
            'name_ar' => $row['name_ar'],
            'code' => $row['code'],
            'part_category_id' => $this->category($row, $user)?->id,
            'condition' => $row['condition'],
            'model' => $row['model'],
            'description' => $row['description'],
        ];

        $part = Part::query()->firstWhere('name_key', NameKey::of($row['name']));
        if ($part !== null) {
            $part->fill(array_filter($details, fn ($value, $field) => $part->{$field} === null, ARRAY_FILTER_USE_BOTH))->save();
            $count['parts matched by name']++;

            return $part;
        }

        $part = new Part(['name' => $row['name']] + $details);
        $part->created_by = $user->id;
        $part->save();
        $count['parts added']++;

        return $part;
    }

    /** @param  array<string, mixed>  $row */
    private function category(array $row, User $user): ?PartCategory
    {
        if ($row['category'] === null) {
            return null;
        }

        $category = PartCategory::query()->firstWhere('name_key', NameKey::of($row['category']));
        if ($category === null) {
            $category = new PartCategory(['name' => $row['category'], 'name_ar' => $row['category_ar']]);
            $category->created_by = $user->id;
            $category->save();
        }

        return $category;
    }

    /** @return list<int> the id of "Shelf 5B" at the location, made if it is not there */
    private function shelf(StorageLocation $location, ?string $shelf, User $user): array
    {
        if ($shelf === null) {
            return [];
        }

        $level = $location->placeLevels()->firstWhere('name', 'Shelf')
            ?? $location->placeLevels()->forceCreate(['name' => 'Shelf', 'sort_order' => 0, 'created_by' => $user->id]);
        $value = $level->placeValues()->firstWhere('value', $shelf)
            ?? $level->placeValues()->forceCreate(['value' => $shelf, 'sort_order' => 0, 'created_by' => $user->id]);

        return [$value->id];
    }

    private function undo(): void
    {
        DB::rollBack();
        Storage::disk('public')->delete($this->written);
    }
}
