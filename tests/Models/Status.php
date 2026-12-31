<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests\Models;

enum Status: string
{
    case Active = 'active';
    case Hidden = 'hidden';
}
