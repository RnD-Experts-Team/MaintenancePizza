<?php

namespace App\Http\Controllers;

use App\Enums\TripStatus;
use App\Http\Requests\MyTripIndexRequest;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripPresenter;
use App\Services\TripService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * The signed-in technician's trips (docs/MAINTENANCE.md §3 "Signed-in
 * technicians"). Opening one and everything he does on it is
 * PublicTripController, the same as through a trip link.
 */
class MyTripController extends Controller
{
    /**
     * `status=open` (the default) is the work ahead, soonest first; `closed`
     * is what is behind him, latest first. `technician` is null when the
     * office has not linked the account to one.
     */
    public function index(MyTripIndexRequest $request, TripService $trips, TripPresenter $presenter): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $technician = $trips->technicianOf($user);
        $status = TripStatus::from($request->validated('status') ?? TripStatus::Open->value);

        $page = Trip::query()
            ->with(TripPresenter::DETAIL_WITH)
            ->where('technician_id', $technician?->id)
            ->where('mistaken', false)
            ->where('status', $status->value)
            ->orderBy('planned_date', $status === TripStatus::Open ? 'asc' : 'desc')
            ->orderBy('id', $status === TripStatus::Open ? 'asc' : 'desc')
            ->paginate((int) ($request->validated('per_page') ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (Trip $t) => $presenter->presentPublic($t))->all(),
            'technician' => $technician ? ['id' => $technician->id, 'name' => $technician->name] : null,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
            ],
        ]);
    }
}
