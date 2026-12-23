<?php

namespace App\Models;

use App\Enums\ReportType;
use App\Casts\EncryptedJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'patient_id',
        'encounter_id',
        'report_type',
        'file_name',
        'file_path',
        'file_size',
        'mime_type',
        'uploaded_by',
        'ai_summary',
        'ai_findings',
        'ai_processed',
        'ai_processed_at',
        'llm_model_used',
        'uploaded_at',
        'status',
        'analysis_error',
        'extracted_text',
        'ocr_confidence',
        'low_confidence',
    ];

    /** Storage key and per-page text are internal; the text has its own endpoint. */
    protected $hidden = ['file_path', 'extracted_text'];

    protected $casts = [
        'file_name' => 'encrypted',
        'ai_summary' => 'encrypted',
        'ai_findings' => EncryptedJson::class,
        'ai_processed' => 'boolean',
        'extracted_text' => 'encrypted',
        'ocr_confidence' => 'float',
        'low_confidence' => 'boolean',
        'ai_processed_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'report_type' => ReportType::class,
    ];

    /** Per-page extracted text: [{page, ocr, confidence, text}]. */
    public function pageTexts(): array
    {
        return $this->extracted_text ? (json_decode($this->extracted_text, true) ?: []) : [];
    }

    /**
     * Get the patient who owns this report.
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * Get the encounter (if any) during which this report was uploaded/linked.
     */
    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    /**
     * Get the user who uploaded the report.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
