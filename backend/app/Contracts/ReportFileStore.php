<?php

namespace App\Contracts;

/**
 * Storage for uploaded report files. Keys are server-generated and random; the uploaded filename is
 * never used as a storage name.
 */
interface ReportFileStore
{
    /** Store the bytes and return the key to save on the report (reports.file_path). */
    public function put(string $contents, string $extension): string;

    public function get(string $key): ?string;

    public function exists(string $key): bool;

    public function delete(string $key): void;
}
