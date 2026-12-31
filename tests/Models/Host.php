<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests\Models;

use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\Searchable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A UUID key, and names that are searched from the middle.
 *
 * @property string $id
 * @property string $name
 */
class Host extends Model
{
    use HasUuids;
    use Searchable;

    public $timestamps = false;

    protected $guarded = [];

    public function fuzorIndex(): IndexDefinition
    {
        return new IndexDefinition(searchable: ['name'], sortable: ['name'], infix: ['name']);
    }
}
