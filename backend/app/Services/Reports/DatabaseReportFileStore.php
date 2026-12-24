<?php

namespace App\Services\Reports;

use App\Contracts\ReportFileStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;

/**
 * Report files in the report_blobs table (bytea on Postgres). Survives restarts of hosts whose disk is
 * ephemeral (Render free). Keys look like "db:<uuid>".
 *
 * Binary is bound as a LOB: PDO would otherwise send the bytes as text, which Postgres rejects as invalid
 * UTF-8. Postgres returns bytea as a stream, SQLite as a string; both are handled.
 */
class DatabaseReportFileStore implements ReportFileStore
{
    public const PREFIX = 'db:';

    public function __construct(private int $maxBytes)
    {
    }

    public function put(string $contents, string $extension): string
    {
        if (strlen($contents) > $this->maxBytes) {
            throw new InvalidArgumentException('The file is larger than the report size limit.');
        }

        $id = (string) Str::uuid();
        $pdo = DB::connection()->getPdo();
        $stmt = $pdo->prepare('insert into report_blobs (id, size, data, created_at) values (?, ?, ?, ?)');
        $stmt->bindValue(1, $id);
        $stmt->bindValue(2, strlen($contents), PDO::PARAM_INT);
        $stmt->bindValue(3, $contents, PDO::PARAM_LOB);
        $stmt->bindValue(4, now()->toDateTimeString());
        $stmt->execute();

        return self::PREFIX . $id;
    }

    public function get(string $key): ?string
    {
        $data = DB::table('report_blobs')->where('id', $this->id($key))->value('data');
        if ($data === null) {
            return null;
        }

        return is_resource($data) ? stream_get_contents($data) : (string) $data;
    }

    public function exists(string $key): bool
    {
        return DB::table('report_blobs')->where('id', $this->id($key))->exists();
    }

    public function delete(string $key): void
    {
        DB::table('report_blobs')->where('id', $this->id($key))->delete();
    }

    private function id(string $key): string
    {
        return str_starts_with($key, self::PREFIX) ? substr($key, strlen(self::PREFIX)) : $key;
    }
}
