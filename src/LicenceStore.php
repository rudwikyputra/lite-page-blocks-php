<?php

declare(strict_types=1);

namespace LitePageBlocks;

/**
 * Database storage for the editor's licence activation screen (`httpLicenceStorage`).
 *
 * Stores a single `{domain, key}` pair in the `lpb_licence` table using PDO
 * (portable across SQLite, MySQL, MariaDB, and PostgreSQL).
 *
 * SECURITY: Always put the HTTP endpoint behind your admin authentication
 * and CSRF protection. Anyone who can call GET can read the licence key;
 * anyone who can call PUT or DELETE can overwrite or remove it.
 *
 * Laravel example (routes/web.php, inside your admin middleware group):
 *
 *   Route::match(['get', 'put', 'delete'], '/admin/lpb-licence', function (Request $request) {
 *       $store = new \LitePageBlocks\LicenceStore(DB::connection()->getPdo());
 *       $res = $store->handle($request->method(), $request->json()->all());
 *       return $res['body'] === null
 *           ? response('', $res['status'])
 *           : response()->json($res['body'], $res['status']);
 *   })->middleware(['auth', 'can:manage-pages']);
 *
 * Plain PHP example (after verifying the admin session and CSRF token):
 *
 *   $store = new \LitePageBlocks\LicenceStore($pdo);
 *   $raw = file_get_contents('php://input');
 *   $body = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
 *   $res = $store->handle($_SERVER['REQUEST_METHOD'], is_array($body) ? $body : null);
 *   http_response_code($res['status']);
 *   if ($res['body'] !== null) {
 *       header('Content-Type: application/json');
 *       echo json_encode($res['body'], JSON_UNESCAPED_SLASHES);
 *   }
 */
final class LicenceStore
{
    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS lpb_licence (
                id INTEGER PRIMARY KEY,
                domain VARCHAR(255) NOT NULL,
                licence_key VARCHAR(255) NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            )'
        );
    }

    /**
     * @return array{domain: string, key: string}|null
     */
    public function get(): ?array
    {
        $stmt = $this->pdo->query('SELECT domain, licence_key FROM lpb_licence WHERE id = 1');
        if ($stmt === false) {
            return null;
        }
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'domain' => (string) $row['domain'],
            'key' => (string) $row['licence_key'],
        ];
    }

    public function put(string $domain, string $key): void
    {
        $domain = trim($domain);
        $key = trim($key);
        if ($domain === '' || $key === '') {
            throw new \InvalidArgumentException('domain and key must be non-empty strings');
        }

        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');

        // MySQL reports 0 affected rows when the values are unchanged, so check for the row first.
        $exists = $this->pdo->query('SELECT COUNT(*) FROM lpb_licence WHERE id = 1')->fetchColumn() > 0;
        $sql = $exists
            ? 'UPDATE lpb_licence SET domain = :domain, licence_key = :key, updated_at = :updated_at WHERE id = 1'
            : 'INSERT INTO lpb_licence (id, domain, licence_key, updated_at) VALUES (1, :domain, :key, :updated_at)';
        $this->pdo->prepare($sql)->execute([':domain' => $domain, ':key' => $key, ':updated_at' => $now]);
    }

    public function clear(): void
    {
        $this->pdo->exec('DELETE FROM lpb_licence WHERE id = 1');
    }

    /**
     * Implements the `httpLicenceStorage` HTTP contract.
     *
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: mixed}
     */
    public function handle(string $method, ?array $body = null): array
    {
        $method = strtoupper($method);

        if ($method === 'GET') {
            $row = $this->get();
            if ($row === null) {
                return ['status' => 204, 'body' => null];
            }
            return ['status' => 200, 'body' => $row];
        }

        if ($method === 'PUT') {
            $domain = is_string($body['domain'] ?? null) ? trim($body['domain']) : '';
            $key = is_string($body['key'] ?? null) ? trim($body['key']) : '';
            if ($domain === '' || $key === '') {
                return ['status' => 400, 'body' => ['error' => 'domain and key are required']];
            }
            $this->put($domain, $key);
            return ['status' => 204, 'body' => null];
        }

        if ($method === 'DELETE') {
            $this->clear();
            return ['status' => 204, 'body' => null];
        }

        return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
    }
}
