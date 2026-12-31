<?php

declare(strict_types=1);

namespace Fuzor\Scout\Console;

use Fuzor\Scout\FuzorEngine;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

final class RebuildCommand extends Command
{
    protected $signature = 'fuzor:rebuild
        {model* : Class names of the models, "App\Models\Product" or "Product"}
        {--if-changed : Only when the index is missing or its definition changed; for deploy scripts}
        {--wait : Wait for a rebuild that is already running instead of failing}
        {--chunk=500 : Models read from the database at a time}';

    protected $description = 'Rebuild the search index of a model from the database, while searches go on';

    public function handle(FuzorEngine $engine): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chunk === false) {
            $this->components->error('--chunk must be a whole number of 1 or more.');

            return self::FAILURE;
        }

        $models = [];
        foreach ((array) $this->argument('model') as $name) {
            $name  = is_scalar($name) ? (string) $name : '';
            $class = class_exists($name) ? $name : $this->laravel->getNamespace() . "Models\\{$name}";
            if (!is_subclass_of($class, Model::class) || !method_exists($class, 'searchableAs')) {
                $this->components->error("[{$name}] is not a searchable model.");

                return self::FAILURE;
            }
            $models[] = new $class();
        }

        foreach ($models as $model) {
            if ($this->option('if-changed') && !$engine->needsRebuild($model)) {
                $this->components->twoColumnDetail($model::class, 'up to date');
                continue;
            }
            $start    = microtime(true);
            $progress = fn(int $read) => $this->output->isVerbose() ? $this->line("  {$read} read") : null;
            $count    = $engine->rebuild(
                $model,
                $progress,
                $chunk,
                (bool) $this->option('wait'),
            );
            $this->components->twoColumnDetail(
                $model::class,
                sprintf('%s documents, %.1f s', number_format($count), microtime(true) - $start),
            );
        }

        return self::SUCCESS;
    }
}
