<?php

namespace App\Exceptions;

use App\Models\Appointment;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The patient already has an open (not completed or cancelled) visit on that day. */
class DuplicateVisitException extends RuntimeException
{
    public function __construct(public readonly Appointment $existing)
    {
        parent::__construct(sprintf(
            'This patient is already in the queue for %s (token #%d). Open that visit instead of adding another.',
            $existing->appointment_date?->toDateString() ?? 'that day',
            (int) $existing->slot_token,
        ));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'visit_already_open',
            'message' => $this->getMessage(),
            'data' => [
                'appointment_id' => $this->existing->id,
                'slot_token' => $this->existing->slot_token,
                'appointment_date' => $this->existing->appointment_date?->toDateString(),
                'status' => $this->existing->status instanceof \BackedEnum ? $this->existing->status->value : $this->existing->status,
            ],
        ], 409);
    }
}
