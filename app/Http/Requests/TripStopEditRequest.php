<?php

namespace App\Http\Requests;

/**
 * `POST trips/{trip}/stops/{stop}/edit`: the stop as it should be (the same
 * body as adding one) and, optionally, why it was wrong.
 */
class TripStopEditRequest extends TripStopStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'reason' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
