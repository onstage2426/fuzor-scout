<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\FuzorScoutServiceProvider;
use Fuzor\Scout\Tests\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Laravel\Scout\ScoutServiceProvider;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected string $directory;

    protected function getPackageProviders($app): array
    {
        return [ScoutServiceProvider::class, FuzorScoutServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir() . '/fuzor-scout-' . bin2hex(random_bytes(4));
        $app['config']->set([
            'database.default' => 'testing',
            'scout.driver'     => 'fuzor',
            'fuzor.path'       => $this->directory,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('brand')->nullable();
            $table->decimal('price')->nullable();
            $table->boolean('in_stock')->default(true);
            $table->string('status')->default('active');
            $table->json('tags')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('hosts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
        });
        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->string('text');
        });
    }

    protected function tearDown(): void
    {
        Product::$definition = null;
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /** @param array<string, mixed> $parameters */
    protected function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        return $pending instanceof PendingCommand ? $pending : throw new \LogicException('Commands are mocked.');
    }

    /** @param array<string, mixed> $attributes */
    protected static function product(string $title, array $attributes = []): Product
    {
        return Product::create(['title' => $title, ...$attributes]);
    }

    protected static function shop(): void
    {
        self::product('Leather boots', ['brand' => 'Northpeak', 'price' => 129.50, 'tags' => ['sale', 'winter']]);
        self::product('Running shoes', ['brand' => 'Fellwalk', 'price' => 89, 'tags' => ['new']]);
        self::product('Rubber boots', ['brand' => 'Fellwalk', 'price' => 25, 'in_stock' => false, 'tags' => ['sale']]);
        self::product('Snow boots', ['brand' => 'Fellwalk', 'price' => 200, 'status' => 'hidden']);
    }
}
