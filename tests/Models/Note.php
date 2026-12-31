<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

/**
 * Scout's own trait and no definition: the engine works with that too.
 *
 * @property int    $id
 * @property string $text
 */
class Note extends Model
{
    use Searchable;

    public $timestamps = false;

    protected $guarded = [];
}
