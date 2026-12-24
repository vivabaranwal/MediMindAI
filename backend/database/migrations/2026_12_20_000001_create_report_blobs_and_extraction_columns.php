<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Report files kept in the database (REPORT_STORAGE=database): bytea on Postgres, capped at 10 MB in code.
        Schema::create('report_blobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('size');
            $table->binary('data');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('reports', function (Blueprint $table) {
            // Per-page extracted text (encrypted JSON) and OCR confidence, so the doctor can compare with the original.
            $table->text('extracted_text')->nullable();
            $table->decimal('ocr_confidence', 5, 1)->nullable();
            $table->boolean('low_confidence')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['extracted_text', 'ocr_confidence', 'low_confidence']);
        });
        Schema::dropIfExists('report_blobs');
    }
};
