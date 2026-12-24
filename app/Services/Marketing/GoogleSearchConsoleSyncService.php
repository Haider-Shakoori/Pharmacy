<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Throwable;

final class GoogleSearchConsoleSyncService
{
    private const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SEARCH_API = 'https://www.googleapis.com/webmasters/v3/sites/';

    private const SCOPES = 'https://www.googleapis.com/auth/webmasters.readonly';

    public function configured(): bool
    {
        $path = (string) config('pharmacy.gsc_credentials_path', '');

        return $path !== '' && is_file($path) && is_readable($path)
            && (string) config('pharmacy.gsc_site_url', '') !== '';
    }

    public function status(): array
    {
        $default = [
            'configured' => $this->configured(), 'site_url' => (string) config('pharmacy.gsc_site_url', ''),
            'last_success_at' => null, 'last_attempt_at' => null, 'last_error' => null,
            'history_backfilled_at' => null, 'latest_start' => null, 'latest_end' => null,
            'last_row_count' => null,
        ];
        try {
            $db = $this->db();
            if (! $db) {
                return $default;
            }
            $exists = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='search_console_sync_status'")->fetchColumn();
            if (! $exists) {
                return $default;
            }
            $row = $db->query('SELECT * FROM search_console_sync_status WHERE id=1')->fetch(PDO::FETCH_ASSOC);

            return $row ? array_merge($default, $row, ['configured' => $default['configured']]) : $default;
        } catch (Throwable) {
            return $default;
        }
    }

    public function sync(bool $backfill = false): array
    {
        $db = $this->db();
        if (! $db) {
            throw new RuntimeException('Existing private analytics database is unavailable.');
        }
        $this->tables($db);
        $this->writeStatus($db, ['last_attempt_at' => gmdate('Y-m-d H:i:s')]);
        if (! $this->configured()) {
            $this->fail($db, 'Search Console service-account credentials have not been configured.');
        }
        try {
            $token = $this->accessToken();
            $end = CarbonImmutable::now('UTC')->subDays(3)->startOfDay();
            $start = $end->subDays(27);
            $startDate = $start->toDateString();
            $endDate = $end->toDateString();
            $rows = $this->fetchWindow($token, $startDate, $endDate);
            $this->saveWindow($db, $startDate, $endDate, $rows);
            $this->writeStatus($db, [
                'last_success_at' => gmdate('Y-m-d H:i:s'), 'last_error' => null,
                'latest_start' => $startDate, 'latest_end' => $endDate,
                'last_row_count' => count($rows),
                'site_url' => (string) config('pharmacy.gsc_site_url'),
            ]);

            $status = $this->status();
            if ($backfill || empty($status['history_backfilled_at'])) {
                $cursor = $end->subMonthsNoOverflow(16)->startOfMonth();
                $periods = 0;
                while ($cursor->lessThanOrEqualTo($end)) {
                    $monthEnd = $cursor->endOfMonth()->greaterThan($end) ? $end : $cursor->endOfMonth();
                    $monthStart = $cursor->toDateString();
                    $monthEndDate = $monthEnd->toDateString();
                    if ($monthStart !== $startDate || $monthEndDate !== $endDate) {
                        $monthRows = $this->fetchWindow($token, $monthStart, $monthEndDate);
                        $this->saveWindow($db, $monthStart, $monthEndDate, $monthRows);
                        $periods++;
                    }
                    $cursor = $cursor->addMonth();
                }
                $this->writeStatus($db, ['history_backfilled_at' => gmdate('Y-m-d H:i:s')]);

                return ['recent_rows' => count($rows), 'backfilled_months' => $periods, 'period' => [$startDate, $endDate]];
            }

            return ['recent_rows' => count($rows), 'backfilled_months' => 0, 'period' => [$startDate, $endDate]];
        } catch (Throwable $e) {
            $this->writeStatus($db, ['last_error' => $this->safeError($e)]);
            throw new RuntimeException($this->safeError($e));
        }
    }

    private function db(): ?PDO
    {
        $path = (string) config('pharmacy.marketing_analytics_db_path');
        if ($path === '' || ! is_file($path) || ! is_readable($path) || ! is_writable($path)) {
            return null;
        }
        $db = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout=10000');

        return $db;
    }

    private function tables(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS search_console_queries (
            period_start TEXT NOT NULL, period_end TEXT NOT NULL, query TEXT NOT NULL,
            clicks INTEGER NOT NULL, impressions INTEGER NOT NULL, ctr REAL NOT NULL,
            position REAL NOT NULL, imported_at TEXT NOT NULL,
            PRIMARY KEY(period_start,period_end,query)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS search_console_sync_status (
            id INTEGER PRIMARY KEY CHECK(id = 1), site_url TEXT, last_attempt_at TEXT,
            last_success_at TEXT, last_error TEXT, history_backfilled_at TEXT,
            latest_start TEXT, latest_end TEXT, last_row_count INTEGER
        )');
        $db->exec('INSERT OR IGNORE INTO search_console_sync_status(id) VALUES(1)');
    }

    private function writeStatus(PDO $db, array $fields): void
    {
        $allowed = ['site_url', 'last_attempt_at', 'last_success_at', 'last_error',
            'history_backfilled_at', 'latest_start', 'latest_end', 'last_row_count'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        if (! $fields) {
            return;
        }
        $assign = implode(',', array_map(static fn ($key) => "$key=?", array_keys($fields)));
        $stmt = $db->prepare("UPDATE search_console_sync_status SET $assign WHERE id=1");
        $stmt->execute(array_values($fields));
    }

    private function fail(PDO $db, string $message): never
    {
        $this->writeStatus($db, ['last_error' => $message]);
        throw new RuntimeException($message);
    }

    private function accessToken(): string
    {
        $path = (string) config('pharmacy.gsc_credentials_path');
        $json = json_decode((string) @file_get_contents($path), true);
        if (! is_array($json) || ($json['type'] ?? '') !== 'service_account'
            || empty($json['client_email']) || empty($json['private_key'])) {
            throw new RuntimeException('Invalid Google service-account file.');
        }
        $issued = time();
        $encode = static fn (array $value): string => rtrim(strtr(base64_encode((string) json_encode($value, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $parts = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $json['client_email'], 'scope' => self::SCOPES,
            'aud' => self::GOOGLE_TOKEN_URL, 'iat' => $issued - 30, 'exp' => $issued + 3000,
        ]);
        if (! openssl_sign($parts, $signature, $json['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign Google service-account assertion.');
        }
        $jwt = $parts.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        $response = Http::asForm()->timeout(20)->post(self::GOOGLE_TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt,
        ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new RuntimeException('Google authentication failed (HTTP '.$response->status().').');
        }

        return $response->json('access_token');
    }

    private function fetchWindow(string $token, string $from, string $to): array
    {
        $url = self::SEARCH_API.rawurlencode((string) config('pharmacy.gsc_site_url')).'/searchAnalytics/query';
        $rows = [];
        // Search Console exposes leading queries, not every anonymised query.
        for ($offset = 0; $offset < 10000; $offset += 2500) {
            $response = Http::withToken($token)->acceptJson()->timeout(30)->post($url, [
                'startDate' => $from, 'endDate' => $to, 'dimensions' => ['query'],
                'type' => 'web', 'dataState' => 'final', 'rowLimit' => 2500, 'startRow' => $offset,
            ]);
            if (! $response->successful()) {
                throw new RuntimeException('Search Console request failed (HTTP '.$response->status().'). Confirm property and service-account access.');
            }
            $batch = $response->json('rows', []);
            if (! is_array($batch)) {
                throw new RuntimeException('Google returned an unexpected Search Console response.');
            }
            foreach ($batch as $row) {
                $query = trim((string) ($row['keys'][0] ?? ''));
                $clicks = (int) ($row['clicks'] ?? 0);
                $impressions = (int) ($row['impressions'] ?? 0);
                $ctr = (float) ($row['ctr'] ?? 0);
                $position = (float) ($row['position'] ?? 0);
                if ($query === '' || mb_strlen($query) > 250 || $clicks < 0
                    || $impressions < $clicks || $ctr < 0 || $ctr > 1
                    || $position < 0 || $position > 1000) {
                    continue;
                }
                $rows[] = [$from, $to, $query, $clicks, $impressions,
                    round($ctr * 100, 4), $position, gmdate('Y-m-d H:i:s')];
            }
            if (count($batch) < 2500) {
                break;
            }
        }

        return $rows;
    }

    private function saveWindow(PDO $db, string $from, string $to, array $rows): void
    {
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM search_console_queries WHERE period_start=? AND period_end=?')
                ->execute([$from, $to]);
            $insert = $db->prepare('INSERT OR REPLACE INTO search_console_queries
                (period_start,period_end,query,clicks,impressions,ctr,position,imported_at)
                VALUES(?,?,?,?,?,?,?,?)');
            foreach ($rows as $row) {
                $insert->execute($row);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private function safeError(Throwable $e): string
    {
        // Only expose our explicit messages, never raw HTTP/transport exceptions.
        if ($e::class === RuntimeException::class && preg_match('/^(Google authentication failed|Search Console request failed|Invalid Google service-account file|Unable to sign Google service-account assertion|Google returned an unexpected Search Console response)/', $e->getMessage())) {
            return mb_substr($e->getMessage(), 0, 240);
        }

        return 'Search Console sync failed. See private application logs.';
    }
}
