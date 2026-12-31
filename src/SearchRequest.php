<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Filter;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder as ScoutBuilder;

/**
 * A Scout builder read once into checked types: Scout keeps its conditions in untyped arrays.
 *
 * @internal
 */
final readonly class SearchRequest
{
    public SearchableModel $model;

    public string $query;

    /** The index searched: within() or the model's. */
    public string $index;

    /** @var list<array{field: string, operator: string, value: mixed}> */
    public array $wheres;

    /** @var array<string, array<mixed>> */
    public array $whereIns;

    /** @var array<string, array<mixed>> */
    public array $whereNotIns;

    /** @var list<array{column: string, direction: string}> */
    public array $orders;

    /** @var array<string, mixed> Scout's options(), then the Builder's own options. */
    public array $options;

    /** @var list<array<string, mixed>|Filter> */
    public array $filters;

    public ?int $limit;

    public bool $boolean;

    /** @param ScoutBuilder<covariant Model> $builder */
    public function __construct(public ScoutBuilder $builder)
    {
        if ($builder->hybridSearch !== null) {
            throw new \Laravel\Scout\Exceptions\NotSupportedException('Fuzor has no semantic search.');
        }
        $this->model = new SearchableModel($builder->model);
        $this->query = (string) $builder->query;
        $this->index = is_string($builder->index) && $builder->index !== ''
            ? $builder->index
            : $this->model->searchableAs();

        $wheres = [];
        foreach ($builder->wheres as $where) {
            if (!is_array($where) || !is_string($where['field'] ?? null) || !is_string($where['operator'] ?? null)) {
                throw new \InvalidArgumentException('A where() needs a field name and an operator.');
            }
            $wheres[] = [
                'field'    => $where['field'],
                'operator' => $where['operator'],
                'value'    => $where['value'] ?? null,
            ];
        }
        $this->wheres      = $wheres;
        $this->whereIns    = self::lists($builder->whereIns);
        $this->whereNotIns = self::lists($builder->whereNotIns);

        $orders = [];
        foreach ($builder->orders as $order) {
            if (!is_array($order) || !is_string($order['column'] ?? null) || !is_string($order['direction'] ?? null)) {
                throw new \InvalidArgumentException('An orderBy() needs a field name and a direction.');
            }
            $orders[] = ['column' => $order['column'], 'direction' => $order['direction']];
        }
        $this->orders = $orders;

        $options = [];
        foreach ($builder->options as $name => $value) {
            $options[(string) $name] = $value;
        }
        $own           = $builder instanceof Builder;
        $this->options = [...$options, ...($own ? $builder->fuzorOptions : [])];
        $this->filters = $own ? $builder->filters : [];
        $this->boolean = $own && $builder->boolean;
        $this->limit   = is_numeric($builder->limit) ? (int) $builder->limit : null;
    }

    /**
     * The option's value as a list of field names; [] when it is not set.
     *
     * @return list<string>
     */
    public function fieldsOption(string $name): array
    {
        $value = $this->options[$name] ?? [];

        return array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
    }

    /**
     * @param array<mixed> $lists
     * @return array<string, array<mixed>>
     */
    private static function lists(array $lists): array
    {
        $checked = [];
        foreach ($lists as $field => $values) {
            $checked[(string) $field] = is_array($values)
                ? $values
                : throw new \InvalidArgumentException("The values of whereIn('{$field}') must be a list.");
        }

        return $checked;
    }
}
