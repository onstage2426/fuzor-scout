<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests\Models;

use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int    $id
 * @property string $title
 */
class Product extends Model
{
    use Searchable;
    use SoftDeletes;

    /** Stands in for a deploy that changes the definition. */
    public static ?IndexDefinition $definition = null;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['in_stock' => true, 'status' => 'active'];

    protected function casts(): array
    {
        return [
            'price'        => 'decimal:2',
            'in_stock'     => 'boolean',
            'status'       => Status::class,
            'tags'         => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function fuzorIndex(): IndexDefinition
    {
        return self::$definition ?? new IndexDefinition(
            searchable: ['title', 'body'],
            filterable: ['brand', 'price', 'in_stock', 'status', 'tags', 'published_at'],
            sortable: ['price', 'title', 'published_at'],
            equivalences: [['couch', 'sofa']],
        );
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return $this->only(['title', 'body', 'brand', 'price', 'in_stock', 'status', 'tags', 'published_at']);
    }

    public function shouldBeSearchable(): bool
    {
        return $this->title !== 'Draft';
    }
}
