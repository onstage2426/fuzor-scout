<?php

/** A process that writes to an index, and rebuilds it now and then: php writer.php <directory> <worker>. See testConcurrentProcesses(). */

declare(strict_types=1);

use Fuzor\Index;
use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\IndexManager;

require __DIR__ . '/../../vendor/autoload.php';

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$directory = $arguments[1] ?? null;
$worker    = $arguments[2] ?? null;
if (!is_string($directory) || !is_numeric($worker)) {
    exit(2);
}
$definition = new IndexDefinition(searchable: ['t']);
$manager    = new IndexManager($directory);

for ($i = 1; $i <= 60; $i++) {
    $id = (int) $worker * 1000 + $i;
    touch("{$directory}/source/{$id}"); // the database row, then the index
    $manager->write('c', $definition, $definition->schema(), [$id], static function (Index $index) use ($id): void {
        $index->upsert([['id' => $id, 't' => "word{$id}"]]);
    });
    if ($i % 20 === 0) {
        $rows = static fn(array $ids): array => array_map(
            static fn(string $id): array => ['id' => (int) $id, 't' => "word{$id}"],
            array_values(array_filter($ids, is_string(...))),
        );
        $manager->rebuild(
            'c',
            $definition,
            $definition->schema(),
            static fn(Index $new) => $new->insert($rows(array_diff(scandir("{$directory}/source"), ['.', '..']))),
            static fn(Index $new, array $keys) => $new->upsert($rows($keys)),
            wait: true,
        );
    }
    usleep(2000);
}
