<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Scout\Console\RebuildCommand;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Scout\EngineManager;

final class FuzorScoutServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/fuzor.php', 'fuzor');

        $this->app->singleton(IndexManager::class, static fn(Application $app): IndexManager => new IndexManager(
            $app->make('config')->string('fuzor.path'),
        ));

        $this->app->singleton(FuzorEngine::class, static fn(Application $app): FuzorEngine => new FuzorEngine(
            $app->make(IndexManager::class),
            $app->make('config')->boolean('scout.soft_delete', false),
        ));
    }

    public function boot(): void
    {
        $this->callAfterResolving(EngineManager::class, function (EngineManager $manager): void {
            // Not static: the manager binds the closure to itself.
            $manager->extend('fuzor', fn(Application $app): FuzorEngine => $app->make(FuzorEngine::class));
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/fuzor.php' => config_path('fuzor.php')], 'fuzor-config');
            $this->commands([RebuildCommand::class]);
        }
    }
}
