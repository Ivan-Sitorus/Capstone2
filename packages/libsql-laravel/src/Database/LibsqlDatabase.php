<?php

declare(strict_types=1);

namespace Libsql\Laravel\Database;

use Libsql\Connection;
use Libsql\Database;

class LibsqlDatabase
{
    protected Connection $db;
    protected Database $conn;

    private string $connection_mode;

    private bool $in_transaction = false;

    private array $lastInsertIds = [];

    private int $mode = \PDO::FETCH_ASSOC;

    public function __construct(array $config)
    {
        $config = $this->createConfig($config);
        $connectionMode = $this->detectConnectionMode($config);

        $this->db = $this->buildConnection($connectionMode, $config);
        $this->in_transaction = false;
    }

    private function createConfig(array $config): array
    {
        return [
            'path' => $config['database'] ?? null,
            'url' => $config['url'] ?? null,
            'authToken' => $config['password'] ?? null,
            'encryptionKey' => $config['encryptionKey'] ?? null,
            'syncInterval' => $config['syncInterval'] ?? 0,
            'disable_read_your_writes' => $config['read_your_writes'] ?? true,
            'webpki' => $config['webpki'] ?? false,
        ];
    }

    private function buildConnection(string $mode, array $config): Connection
    {
        $db = match ($mode) {
            'local' => new Database(path: $config['path']),
            'remote' => new Database(url: $config['url'], authToken: $config['authToken']),
            'remote_replica' => new Database(
                path: $config['path'],
                url: $config['url'],
                authToken: $config['authToken'],
                syncInterval: $config['syncInterval'],
                readYourWrites: $config['disable_read_your_writes'],
                webpki: $config['webpki']
            ),
            default => new Database(':memory:')
        };

        return $db->connect();
    }

    private function detectConnectionMode(array $config): string
    {
        $database = $config['path'];
        $url = $config['url'];

        $mode = 'unknown';

        if ($database === ':memory:' || (empty($database) && empty($url))) {
            $mode = 'memory';
        } elseif (empty($database) && !empty($url)) {
            $mode = 'remote';
        } elseif (!empty($database) && empty($url)) {
            $mode = 'local';
        } elseif (!empty($database) && !empty($url)) {
            $mode = 'remote_replica';
        }

        $this->connection_mode = $mode;

        return $mode;
    }

    public function version(): string
    {
        return '3.45.1';
    }

    /**
     * Answer PDO attribute queries.
     *
     * LibsqlDatabase stands in for a PDO instance, so framework code that
     * probes the underlying connection (e.g. the database queue driver's
     * getLockForPopping(), which reads ATTR_DRIVER_NAME / ATTR_SERVER_VERSION)
     * calls getAttribute() on it. libSQL is SQLite-compatible, so we report the
     * sqlite driver and our SQLite version.
     *
     * @param  int  $attribute  One of the PDO::ATTR_* constants.
     * @return mixed
     */
    public function getAttribute(int $attribute)
    {
        return match ($attribute) {
            \PDO::ATTR_DRIVER_NAME => 'sqlite',
            \PDO::ATTR_SERVER_VERSION, \PDO::ATTR_CLIENT_VERSION => $this->version(),
            // Attributes we don't model report null ("unknown") rather than a
            // concrete value, so callers degrade gracefully instead of acting on
            // a value the engine never reported.
            default => null,
        };
    }

    public function inTransaction(): bool
    {
        return $this->in_transaction;
    }

    public function sync(): void
    {
        if ($this->connection_mode !== 'remote_replica') {
            throw new \Exception("[Libsql:{$this->connection_mode}] Sync is only available for Remote Replica Connection.", 1);
        }
        $this->conn->sync();
    }

    public function getConnectionMode(): string
    {
        return $this->connection_mode;
    }

    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        $this->mode = $mode;

        return true;
    }

    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) {
            throw new \PDOException('Already in a transaction');
        }

        // Do not use libsql_connection_transaction(): the C API takes no
        // behaviour argument and the Rust implementation always starts a
        // DEFERRED transaction. DEFERRED does not take the write lock until the
        // first write, so a concurrent writer can slip in between BEGIN and the
        // first statement. BEGIN IMMEDIATE takes the write lock at BEGIN and
        // fails immediately when another connection already holds it.
        $this->db->executeBatch('BEGIN IMMEDIATE');

        $this->in_transaction = true;

        return true;
    }

    public function prepare(string $sql): LibsqlStatement
    {
        // Every statement runs on the base connection. BEGIN IMMEDIATE /
        // COMMIT / ROLLBACK are executed on this same connection, so there is
        // no separate transaction handle to route statements through.
        return new LibsqlStatement($this->db->prepare($sql), $sql);
    }

    public function exec(string $queryStatement): int
    {
        $statement = $this->prepare($queryStatement);
        $statement->execute();

        return $statement->rowCount();
    }

    public function query(string $sql, array $params = [])
    {
        $results = $this->db->query($sql, $params)->fetchArray();
        $rowValues = array_values($results);

        return match ($this->mode) {
            \PDO::FETCH_BOTH => array_merge($results, $rowValues),
            \PDO::FETCH_ASSOC, \PDO::FETCH_NAMED => $results,
            \PDO::FETCH_NUM => $rowValues,
            \PDO::FETCH_OBJ => $results,
            default => throw new \PDOException('Unsupported fetch mode.'),
        };
    }

    public function setLastInsertId(?string $name = null, ?int $value = null): void
    {
        if ($name === null) {
            $name = 'id';
        }

        $this->lastInsertIds[$name] = $value;
    }

    public function lastInsertId(?string $name = null): int|string
    {
        if ($name === null) {
            $name = 'id';
        }

        if (isset($this->lastInsertIds[$name])) {
            return (string) $this->lastInsertIds[$name];
        }

        // Inside a transaction the insert runs on the same connection as the
        // surrounding BEGIN, so the connection's own rowid is authoritative.
        // Query it explicitly to preserve the remote/replica behaviour of the
        // fork (connection_info can lag behind an uncommitted write there).
        if ($this->in_transaction) {
            $rows = $this->db->query('select last_insert_rowid() as id')->fetchArray();

            return (string) ($rows[0]['id'] ?? 0);
        }

        return (string) $this->db->lastInsertId();
    }

    public function escapeString($input)
    {
        if ($input === null) {
            return 'NULL';
        }

        return \SQLite3::escapeString($input);
    }

    public function quote($input)
    {
        if ($input === null) {
            return 'NULL';
        }

        return "'" . $this->escapeString($input) . "'";
    }

    public function commit(): bool
    {
        if (!$this->inTransaction()) {
            throw new \PDOException('No active transaction');
        }

        try {
            $this->db->executeBatch('COMMIT');
        } catch (\Libsql\LibsqlException $e) {
            // If SQLite already ended the transaction (for example an
            // ON CONFLICT ROLLBACK statement), keep the adapter flag in sync.
            // The error is still surfaced: a failed COMMIT means the caller's
            // writes may be gone, so pretending it succeeded would be worse.
            if (str_contains(strtolower($e->getMessage()), 'no transaction is active')) {
                $this->in_transaction = false;
            }

            throw $e;
        }

        $this->in_transaction = false;

        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->inTransaction()) {
            throw new \PDOException('No active transaction');
        }

        try {
            $this->db->executeBatch('ROLLBACK');
        } catch (\Libsql\LibsqlException $e) {
            // SQLite may already have rolled the transaction back on its own
            // (ON CONFLICT ROLLBACK, some fatal statement errors). That is the
            // state ROLLBACK asks for, so clear the flag and report success;
            // otherwise a subsequent transaction would be rejected with
            // "Already in a transaction" even though no transaction exists.
            // Any other ROLLBACK failure leaves the state uncertain, so let it
            // propagate.
            if (!str_contains(strtolower($e->getMessage()), 'no transaction is active')) {
                throw $e;
            }
        }

        $this->in_transaction = false;

        return true;
    }

}
