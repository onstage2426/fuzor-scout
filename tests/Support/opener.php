<?php

/** A process that opens an index, creating it when there is none: php opener.php <directory> <name> <start time>. */

declare(strict_types=1);

use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\IndexManager;

require __DIR__ . '/../../vendor/autoload.php';

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$directory = $arguments[1] ?? null;
$name      = $arguments[2] ?? null;
$start     = $arguments[3] ?? null;
if (!is_string($directory) || !is_string($name) || !is_numeric($start)) {
    exit(2);
}
// A half-made index can also show as a warning only. Not for deprecations: old dependencies have some.
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    return (error_reporting() & $level) === 0 // silenced with @
        ? false
        : throw new ErrorException($message, 0, $level, $file, $line);
}, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$definition = new IndexDefinition(searchable: ['t'], equivalences: [['sofa', 'couch']]);
$manager    = new IndexManager($directory);
class_exists(Fuzor\Index::class);

while (microtime(true) < (float) $start) {
    usleep(200);
}
usleep(random_int(0, 4000));
$index = $manager->open($name, $definition, $definition->schema());
if ($index->getSynonyms() !== ['couch' => ['sofa'], 'sofa' => ['couch']]) {
    fwrite(STDERR, 'The index was opened without its synonyms.');
    exit(1);
}
