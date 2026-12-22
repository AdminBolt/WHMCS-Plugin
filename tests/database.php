<?php

/**
 * A real in-memory SQLite database behind WHMCS\Database\Capsule, for tests
 * that need transactions and stored rows. SqliteDatabase has the part of the
 * WHMCS query builder that the addon uses. With WHMCS_TEST_ILLUMINATE set to
 * the vendor/autoload.php of an installation of illuminate/database, the same
 * tests run on the query builder WHMCS itself uses.
 */

class SqliteDatabase
{
    public PDO $pdo;

    /** @var int fail the n-th write from now on; 0 for never */
    public int $failAtWrite = 0;
    public int $writes = 0;

    /** Emulates a MySQL server whose tables have these engines, by table. */
    public ?array $mysqlEngines = null;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // As MySQL with emulated prepares: every number comes back as a string.
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    }

    public static function make(): self
    {
        $autoload = getenv('WHMCS_TEST_ILLUMINATE');

        return $autoload ? new IlluminateDatabase($autoload) : new self();
    }

    public function table(string $table): object
    {
        return new SqliteQuery($this, $table);
    }

    public function schema(): object
    {
        return new class($this) {
            public function __construct(private SqliteDatabase $database) {}

            public function hasTable(string $table): bool
            {
                $query = $this->database->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
                $query->execute([$table]);

                return (bool) $query->fetchColumn();
            }
        };
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();

        try
        {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        }
        catch(Throwable $e)
        {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getDriverName(): string
    {
        return $this->mysqlEngines === null ? 'sqlite' : 'mysql';
    }

    public function select(string $sql, array $bindings = []): array
    {
        return array_values(array_map(
            fn(string $table) => (object) ['table_label' => $table, 'engine_label' => $this->mysqlEngines[$table] ?? 'InnoDB'],
            $bindings
        ));
    }

    public function countWrite(): void
    {
        if(++$this->writes === $this->failAtWrite)
        {
            throw new RuntimeException('Injected database error');
        }
    }

    /** Every row of every table. */
    public function dump(): array
    {
        $dump = [];

        foreach($this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table)
        {
            $dump[$table] = $this->pdo->query("SELECT * FROM \"$table\" ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $dump;
    }
}

class SqliteQuery
{
    private array $wheres = [];
    private array $bindings = [];
    private string $order = '';

    public function __construct(private SqliteDatabase $database, private string $table) {}

    public function where(string $column, mixed $operator, mixed $value = null): static
    {
        if(func_num_args() === 2)
        {
            [$operator, $value] = ['=', $operator];
        }

        $this->wheres[] = "\"$column\" $operator ?";
        $this->bindings[] = $value;

        return $this;
    }

    public function whereIn(string $column, array $values): static
    {
        $this->wheres[] = $values ? "\"$column\" IN (" . implode(', ', array_fill(0, count($values), '?')) . ')' : '0 = 1';
        array_push($this->bindings, ...array_values($values));

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): static
    {
        $this->order = " ORDER BY \"$column\" $direction";

        return $this;
    }

    public function lockForUpdate(): static
    {
        if(!$this->database->pdo->inTransaction())
        {
            throw new LogicException('A lock outside a transaction does nothing');
        }

        return $this;
    }

    public function get(): array
    {
        return $this->execute("SELECT * FROM \"{$this->table}\"" . $this->condition() . $this->order)->fetchAll(PDO::FETCH_OBJ);
    }

    public function first(): ?object
    {
        return $this->get()[0] ?? null;
    }

    public function max(string $column): mixed
    {
        return $this->execute("SELECT MAX(\"$column\") FROM \"{$this->table}\"" . $this->condition())->fetchColumn();
    }

    public function insert(array $row): bool
    {
        $this->database->countWrite();
        $this->bindings = array_values($row);
        $this->execute("INSERT INTO \"{$this->table}\" (\"" . implode('", "', array_keys($row)) . '") VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');

        return true;
    }

    public function insertGetId(array $row): int
    {
        $this->insert($row);

        return (int) $this->database->pdo->lastInsertId();
    }

    public function update(array $row): int
    {
        $this->database->countWrite();
        array_unshift($this->bindings, ...array_values($row));

        return $this->execute("UPDATE \"{$this->table}\" SET " . implode(', ', array_map(fn(string $column) => "\"$column\" = ?", array_keys($row))) . $this->condition())->rowCount();
    }

    public function delete(): int
    {
        $this->database->countWrite();

        return $this->execute("DELETE FROM \"{$this->table}\"" . $this->condition())->rowCount();
    }

    private function condition(): string
    {
        return $this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : '';
    }

    private function execute(string $sql): PDOStatement
    {
        $statement = $this->database->pdo->prepare($sql);
        $statement->execute($this->bindings);

        return $statement;
    }
}

/** The same database behind illuminate/database. */
class IlluminateDatabase extends SqliteDatabase
{
    private object $connection;

    public function __construct(string $autoload)
    {
        require_once $autoload;

        $capsule = new \Illuminate\Database\Capsule\Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->connection = $capsule->getConnection();
        $this->pdo = $this->connection->getPdo();
        $this->connection->beforeExecuting(function (string $sql): void {
            if(!preg_match('/^select/i', $sql))
            {
                $this->countWrite();
            }
        });
    }

    public function table(string $table): object
    {
        return $this->connection->table($table);
    }

    public function schema(): object
    {
        return $this->connection->getSchemaBuilder();
    }

    public function transaction(callable $callback): mixed
    {
        return $this->connection->transaction(Closure::fromCallable($callback));
    }
}
