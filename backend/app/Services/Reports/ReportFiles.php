<?php

namespace App\Services\Reports;

use App\Contracts\ReportFileStore;

/**
 * Picks the store for writing from REPORT_STORAGE, and for reading from the key itself, so files
 * written under one driver stay readable after switching to the other.
 */
class ReportFiles implements ReportFileStore
{
    public function __construct(
        private LocalReportFileStore $local,
        private DatabaseReportFileStore $database,
        private string $driver,
    ) {
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function put(string $contents, string $extension): string
    {
        return ($this->driver === 'database' ? $this->database : $this->local)->put($contents, $extension);
    }

    public function get(string $key): ?string
    {
        return $this->for($key)->get($key);
    }

    public function exists(string $key): bool
    {
        return $this->for($key)->exists($key);
    }

    public function delete(string $key): void
    {
        $this->for($key)->delete($key);
    }

    private function for(string $key): ReportFileStore
    {
        return str_starts_with($key, DatabaseReportFileStore::PREFIX) ? $this->database : $this->local;
    }
}
