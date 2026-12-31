<?php

declare(strict_types=1);

namespace Fuzor\Scout;

/** A search used something the index file does not have yet, because its definition changed. */
final class OutdatedIndex extends \RuntimeException
{
}
