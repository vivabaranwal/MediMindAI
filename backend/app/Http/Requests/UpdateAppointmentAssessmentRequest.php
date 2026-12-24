<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAppointmentAssessmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'triage_level' => 'required|string|in:red,amber,green',
            // The reviewing senior doctor the junior chooses at handoff
            'doctor_id' => ['required', 'integer', Rule::exists('doctors', 'id')->where('level', 'senior')->where('is_active', true)],
            'chief_complaint' => 'required|string|max:2000',
            // Change these to allow nulls if the form isn't fully filled out
            'vitals.bp' => 'nullable|string|max:20',
            'vitals.hr' => 'nullable|numeric',
            // Clients send either 98.6 or "98.6 °F"; EncounterContextBuilder normalises on read.
            'vitals.temp' => ['nullable', 'regex:/^\s*-?\d+(\.\d+)?\s*(°?\s*[FfCc])?\s*$/'],
            'vitals.spo2' => 'nullable|numeric',
            
            'symptoms' => 'nullable|array|max:60',
            'symptoms.*.text' => 'nullable|string|max:1000',
            'symptoms.*.answer' => 'nullable|string|max:2000',
            // AI intake summary produced during the junior assessment (risk, red flags, notes)
            'summary' => 'nullable|array',
        ];
    }
}
