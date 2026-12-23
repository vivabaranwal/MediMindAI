<?php

namespace App\Services\Reports;

use App\Contracts\ReportFileStore;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The application's Storage disk (development, docker compose with a volume). */
class LocalReportFileStore implements ReportFileStore
{
    public function put(string $contents, string $extension): string
    {
        $key = 'reports/' . Str::random(40) . '.' . $extension;
        Storage::put($key, $contents);

        return $key;
    }

    public function get(string $key): ?string
    {
        return Storage::exists($key) ? Storage::get($key) : null;
    }

    public function exists(string $key): bool
    {
        return Storage::exists($key);
    }

    public function delete(string $key): void
    {
        Storage::delete($key);
    }
}
