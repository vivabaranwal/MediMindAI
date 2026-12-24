<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxKb = intdiv((int) config('reports.max_bytes'), 1024);

        return [
            // The real type is decided from the bytes by ReportFileInspector; this is only a first gate.
            'file' => ['required', 'file', "max:{$maxKb}"],
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'encounter_id' => ['nullable', 'integer', 'exists:encounters,id'],
            'report_type' => ['required', 'string', 'in:blood_test,audiogram,ct_scan,xray,prescription,other'],
        ];
    }
}
