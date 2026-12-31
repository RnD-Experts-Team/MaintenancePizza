<?php

namespace App\Http\Middleware;

use App\Enums\TripStatus;
use App\Models\User;
use App\Services\TripService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `trip.mine`: opens one of the signed-in technician's own trips
 * (`my/trips/{trip}/...`, docs/MAINTENANCE.md §3). Runs behind
 * auth.token.store, and does what `trip.token` does for a link: the trip goes
 * on the request and {trip} off the route.
 *
 *   not a technician, or somebody else's trip   404
 *   a change to a closed trip                   422 status (it still opens)
 */
class MyTripMiddleware
{
    public function __construct(private TripService $trips) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = Auth::user();

        $trip = $this->trips->technicianOf($user)?->trips()
            ->where('mistaken', false)
            ->whereKey((int) $request->route('trip'))
            ->first();

        if ($trip === null) {
            return response()->json(['message' => 'This trip is not one of yours.'], 404);
        }

        if ($trip->status === TripStatus::Closed && ! $request->isMethod('GET')) {
            throw ValidationException::withMessages(['status' => 'The office closed this trip.']);
        }

        if ($trip->status === TripStatus::Open) {
            $this->trips->markUsed($trip);
        }

        $request->attributes->set('trip', $trip);
        $request->route()?->forgetParameter('trip');

        return $next($request);
    }
}
