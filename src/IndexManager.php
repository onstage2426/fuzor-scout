<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Exceptions\QueryException;
use Fuzor\Index;
use Fuzor\SchemaConfig;

/**
 * The index files, and one open connection per file.
 *
 * It also makes writes and rebuilds safe together. A rebuild replaces the whole file, so a model
 * saved while one runs would be lost with the old file. Every write therefore holds a shared lock
 * and, while a rebuild runs, notes its keys in a journal; the rebuild takes the lock exclusively
 * for its last step, applies the noted keys to the new file and publishes it.
 *
 * Next to each index `{name}.db.definition` records the definition it was built with, as far as the
 * schema in the file does not: the documents fingerprint (a rebuild when it changes) and the
 * synonyms fingerprint (applied to the index when it changes).
 */
final class IndexManager
{
    /** @var array<string, Index> */
    private array $open = [];

    /** @var array<string, true> Indexes whose synonyms this process compared with its definition. */
    private array $synonymsChecked = [];

    public function __construct(private readonly string $directory)
    {
    }

    /** The file of an index; any name is allowed. */
    public function path(string $name): string
    {
        return $this->directory . '/' . rawurlencode($name) . '.db';
    }

    public function exists(string $name): bool
    {
        return Index::exists($this->path($name));
    }

    /** @return list<string> Names of the indexes in the directory. */
    public function names(): array
    {
        return array_map(
            static fn(string $file): string => rawurldecode(basename($file, '.db')),
            glob($this->directory . '/*.db') ?: [],
        );
    }

    /**
     * The index in its current version, created with $definition when there is none.
     *
     * An existing index keeps the schema it was built with, whatever $schema says, so a deploy that
     * changes a definition does not break searching before its rebuild has run. Its synonyms follow
     * the definition.
     */
    public function open(string $name, IndexDefinition $definition, SchemaConfig $schema): Index
    {
        $path = $this->path($name);
        clearstatcache(true, $path);

        if (!file_exists($path)) {
            $this->close($name);
            $this->makeDirectory();
            $this->locked($name, LOCK_EX, function () use ($name, $path, $definition, $schema): void {
                clearstatcache(true, $path);
                if (file_exists($path)) {
                    return;
                }
                // Published complete: another process opens the file without a lock as soon as it is there.
                $fill = static function (Index $new) use ($definition): void {
                    $new->setSynonyms($definition->equivalences, $definition->synonyms);
                };
                Index::rebuild($path, $fill, $schema)->close();
                $this->writeRecord($name, $definition);
            });
        }

        if (!isset($this->open[$name])) {
            $this->open[$name] = new Index($path, config: $definition->connectionConfig());
            unset($this->synonymsChecked[$name]);
        } elseif ($this->open[$name]->reopenIfChanged()) {
            unset($this->synonymsChecked[$name]);
        }
        if (!isset($this->synonymsChecked[$name])) {
            $this->followSynonyms($name, $this->open[$name], $definition);
        }

        return $this->open[$name];
    }

    /**
     * Run a write on the index.
     *
     * @param list<int|string>       $keys  Scout keys the write touches, for a rebuild that is running.
     * @param \Closure(Index): void $write
     */
    public function write(
        string $name,
        IndexDefinition $definition,
        SchemaConfig $schema,
        array $keys,
        \Closure $write,
    ): void {
        do {
            // Outside the lock: creating the index takes the lock itself.
            $this->open($name, $definition, $schema);
            $written = false;

            $run = function () use ($name, $definition, $schema, $keys, $write, &$written): void {
                clearstatcache(true, $this->path($name));
                if (!file_exists($this->path($name))) {
                    return; // deleted in between: create it again
                }
                if ($this->rebuildRuns($name)) {
                    $this->journal($name, $keys);
                }
                $write($this->open($name, $definition, $schema));
                $written = true;
            };
            $this->locked($name, LOCK_SH, $run);
        } while (!$written);
    }

    /**
     * Build a new version of the index and publish it.
     *
     * @param \Closure(Index): void                   $fill   Inserts every document.
     * @param \Closure(Index, list<int|string>): void $replay Applies the current state of these keys.
     * @param bool                                    $wait   Wait for a rebuild that is running, then
     *                                                        do another: it may have read older data.
     * @throws RebuildInProgress
     */
    public function rebuild(
        string $name,
        IndexDefinition $definition,
        SchemaConfig $schema,
        \Closure $fill,
        \Closure $replay,
        bool $wait = false,
    ): void {
        $this->makeDirectory();
        $path    = $this->path($name);
        $journal = $path . '.journal';
        $running = self::handle($path . '.rebuild');
        $lock    = self::handle($path . '.lock');
        try {
            if ($wait) {
                self::lock($running, LOCK_EX, $path);
            }
            // Under the lock, where no write is looking whether a rebuild runs. Writes that started
            // before this one noted nothing: they are finished now, before the source is read.
            self::lock($lock, LOCK_EX, $path);
            if (!flock($running, LOCK_EX | LOCK_NB)) {
                throw new RebuildInProgress("Index [{$name}] is already being rebuilt.");
            }
            @unlink($journal); // of a rebuild that was killed
            flock($lock, LOCK_UN);

            $build = static function (Index $new) use ($definition, $fill, $replay, $lock, $path, $journal): void {
                $new->setSynonyms($definition->equivalences, $definition->synonyms);
                $fill($new);

                // Kept until the new file is published: a write in between would go to the old one.
                self::lock($lock, LOCK_EX, $path);
                $keys = self::readJournal($journal);
                if ($keys !== []) {
                    $replay($new, $keys);
                }
            };
            Index::rebuild($path, $build, $schema)->close();
            $this->writeRecord($name, $definition);
            @unlink($journal);
        } finally {
            flock($running, LOCK_UN);
            flock($lock, LOCK_UN);
            fclose($running);
            fclose($lock);
        }

        $this->close($name);
    }

    /**
     * Whether the index file was built with another schema, another version of its stemmer, or
     * another definition of its documents (an index without a record counts as such).
     */
    public function isOutdated(string $name, SchemaConfig $schema, IndexDefinition $definition): bool
    {
        return $this->hasOtherSchema($name, $schema)
            || ($this->readRecord($name)['documents'] ?? null) !== $definition->documentsFingerprint();
    }

    /** Whether the index file was built with another schema, or with another version of its stemmer. */
    public function hasOtherSchema(string $name, SchemaConfig $schema): bool
    {
        try {
            $index    = new Index($this->path($name), readonly: true, schema: $schema);
            $outdated = $index->stemmerChanged;
            $index->close();

            return $outdated;
        } catch (QueryException) {
            return true;
        }
    }

    /** Delete every document. */
    public function clear(string $name): void
    {
        $this->exclusively($name, static fn(string $path) => new Index($path)->clear());
    }

    /** Delete the index. Its .lock and .rebuild files stay: another process may be waiting on them. */
    public function delete(string $name): void
    {
        $this->close($name);
        $this->exclusively($name, static function (string $path): void {
            Index::remove($path);
            @unlink($path . '.definition');
            @unlink($path . '.journal');
        });
    }

    /** Close the connection; the next use opens the index again. */
    public function close(string $name): void
    {
        if (isset($this->open[$name])) {
            $this->open[$name]->close();
            unset($this->open[$name]);
        }
        unset($this->synonymsChecked[$name]);
    }

    public function isRebuilding(string $name): bool
    {
        if (!is_dir($this->directory)) {
            return false;
        }
        $running = false;
        $this->locked($name, LOCK_SH, function () use ($name, &$running): void {
            $running = $this->rebuildRuns($name);
        });

        return $running;
    }

    /**
     * Give the index the synonyms of $definition when its record says it has others. Under the shared
     * lock, as a write: a rebuild publishing meanwhile applies its own definition's synonyms.
     */
    private function followSynonyms(string $name, Index $index, IndexDefinition $definition): void
    {
        $fingerprint = $definition->synonymsFingerprint();
        if (($this->readRecord($name)['synonyms'] ?? null) !== $fingerprint) {
            $this->locked($name, LOCK_SH, function () use ($name, $index, $definition, $fingerprint): void {
                $record = $this->readRecord($name);
                if (($record['synonyms'] ?? null) === $fingerprint) {
                    return;
                }
                $index->setSynonyms($definition->equivalences, $definition->synonyms);
                $this->saveRecord($name, ['synonyms' => $fingerprint] + $record);
            });
        }
        $this->synonymsChecked[$name] = true;
    }

    private function writeRecord(string $name, IndexDefinition $definition): void
    {
        $this->saveRecord($name, [
            'documents' => $definition->documentsFingerprint(),
            'synonyms'  => $definition->synonymsFingerprint(),
        ]);
    }

    /** @param array<string, string> $record */
    private function saveRecord(string $name, array $record): void
    {
        $file = $this->path($name) . '.definition';
        $temp = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temp, json_encode($record, JSON_THROW_ON_ERROR)) === false || !rename($temp, $file)) {
            @unlink($temp);
            throw new \RuntimeException("Cannot write {$file}.");
        }
    }

    /** @return array<string, string> */
    private function readRecord(string $name): array
    {
        $file = $this->path($name) . '.definition';
        clearstatcache(true, $file);
        $json   = is_file($file) ? file_get_contents($file) : false;
        $record = is_string($json) ? json_decode($json, true) : null;

        $strings = [];
        foreach (is_array($record) ? $record : [] as $key => $value) {
            if (is_string($value)) {
                $strings[(string) $key] = $value;
            }
        }

        return $strings;
    }

    /** Only while holding the lock: this takes the rebuild's own lock for a moment. */
    private function rebuildRuns(string $name): bool
    {
        $file = $this->path($name) . '.rebuild';
        if (!is_file($file)) {
            return false;
        }
        $handle = self::handle($file);
        $free   = flock($handle, LOCK_SH | LOCK_NB);
        fclose($handle);

        return !$free;
    }

    /** @param \Closure(string): mixed $change Given the path of the index, when there is one. */
    private function exclusively(string $name, \Closure $change): void
    {
        if (!$this->exists($name)) {
            return;
        }
        $this->locked($name, LOCK_EX, function () use ($name, $change): void {
            if ($this->rebuildRuns($name)) {
                throw new RebuildInProgress("Index [{$name}] is being rebuilt; try again afterwards.");
            }
            $change($this->path($name));
        });
    }

    /** @param list<int|string> $keys */
    private function journal(string $name, array $keys): void
    {
        $lines = array_map(static fn(int|string $key): string => json_encode($key, JSON_THROW_ON_ERROR) . "\n", $keys);
        if (file_put_contents($this->path($name) . '.journal', $lines, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write the journal of index [{$name}].");
        }
    }

    /** @return list<int|string> */
    private static function readJournal(string $file): array
    {
        $keys = [];
        foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) ?: [] : [] as $line) {
            $key = json_decode($line, flags: JSON_THROW_ON_ERROR);
            if (is_int($key) || is_string($key)) {
                $keys[$line] = $key;
            }
        }

        return array_values($keys);
    }

    private function makeDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Cannot create the index directory {$this->directory}.");
        }
    }

    /** @param LOCK_SH|LOCK_EX $mode */
    private function locked(string $name, int $mode, \Closure $callback): void
    {
        $handle = self::handle($this->path($name) . '.lock');
        try {
            self::lock($handle, $mode, $this->path($name));
            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Wait for a lock. A file system without locks (some network mounts) would let writes and
     * rebuilds lose each other's documents, so that is an error rather than going on unlocked.
     *
     * @param resource        $handle
     * @param LOCK_SH|LOCK_EX $mode
     */
    private static function lock($handle, int $mode, string $path): void
    {
        if (!flock($handle, $mode)) {
            throw new \RuntimeException("Cannot lock the index {$path}: keep the index directory on a local disk.");
        }
    }

    /** @return resource */
    private static function handle(string $file)
    {
        return fopen($file, 'c') ?: throw new \RuntimeException("Cannot open {$file}.");
    }
}
