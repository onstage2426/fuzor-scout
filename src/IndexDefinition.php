<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Config;
use Fuzor\SchemaConfig;
use Fuzor\Stemmer;

/**
 * What a model's index looks like, returned by its fuzorIndex() method.
 *
 * The fields, $infix, $infixMinLength, $stripHtml, $stopWords and $stemmer shape the index file: after
 * changing one, run `php artisan fuzor:rebuild "App\Models\Product"` (or `fuzor:rebuild --if-changed`
 * in the deploy script, which sees the change). Until then searches go on against the old index.
 * $synonyms and $equivalences only apply to queries: the next search after a change applies them.
 * $config is a connection setting and applies at once.
 */
final readonly class IndexDefinition
{
    /** The document field holding the inner parts of the words of the $infix fields. */
    public const string INFIX_FIELD = '__infix';

    /** The document field holding the Scout key of models whose key is not an integer. */
    public const string KEY_FIELD = '__scout_key';

    /**
     * How the engine builds a document from a model. Raise it when that changes in a way an index
     * built before must be rebuilt for; `fuzor:rebuild --if-changed` then rebuilds every index.
     */
    private const int DOCUMENT_FORMAT = 1;

    /** Weight of a match inside a word against a match from its start, unless Config sets one. */
    private const float INFIX_BOOST = 0.1;

    /**
     * @param list<string>|null           $searchable     Fields matched by the query; null: every field that is
     *                                                    neither filterable nor sortable.
     * @param list<string>                $filterable     Fields for where(), filter(), facets() and distinct().
     * @param list<string>                $sortable       Fields for orderBy().
     * @param list<string>                $infix          Searchable fields that also match from the middle of a
     *                                                    word: "mark" finds "landmark". For names, domains and
     *                                                    codes; it makes the index larger, so not for long text.
     * @param int                         $infixMinLength Shortest inner part that is indexed, in characters.
     * @param list<string>                $stopWords
     * @param class-string<Stemmer>|null  $stemmer
     * @param list<list<string>>          $equivalences   Synonym groups of single words, as in Index::setSynonyms().
     * @param array<string, list<string>> $synonyms       One-way synonyms of single words, as in
     *                                                    Index::setSynonyms().
     * @param Config                      $config         Search settings: typos, limits, field boosts, caches.
     */
    public function __construct(
        public ?array $searchable = null,
        public array $filterable = [],
        public array $sortable = [],
        public array $infix = [],
        public int $infixMinLength = 3,
        public bool $stripHtml = false,
        public array $stopWords = [],
        public ?string $stemmer = null,
        public array $equivalences = [],
        public array $synonyms = [],
        public Config $config = new Config(),
    ) {
        if ($infixMinLength < 1) {
            throw new \InvalidArgumentException('infixMinLength must be >= 1.');
        }
        foreach ($infix as $field) {
            if (!$this->isSearchable($field)) {
                throw new \InvalidArgumentException("Infix field '{$field}' must be a searchable field.");
            }
        }
        $terms = [
            ...array_merge(...$equivalences),
            ...array_keys($synonyms),
            ...array_merge(...array_values($synonyms)),
        ];
        foreach ($terms as $term) {
            if (count(Infix::words((string) $term)) !== 1) {
                throw new \InvalidArgumentException(
                    "Synonym '{$term}' is not a single word; Fuzor matches synonyms word by word.",
                );
            }
        }
    }

    /** Whether the query matches $field. */
    public function isSearchable(string $field): bool
    {
        return $this->searchable === null
            ? !in_array($field, [...$this->filterable, ...$this->sortable], true)
            : in_array($field, $this->searchable, true);
    }

    /**
     * The schema of the index file, with the fields the engine adds.
     *
     * @param list<string> $filterable Filterable fields of the engine's own.
     * @param list<string> $sortable   Sortable fields of the engine's own.
     */
    public function schema(array $filterable = [], array $sortable = []): SchemaConfig
    {
        $searchable = $this->searchable;
        if ($searchable !== null && $this->infix !== []) {
            $searchable[] = self::INFIX_FIELD;
        }

        return new SchemaConfig(
            stemmer: $this->stemmer,
            filterableAttributes: array_values(array_unique([...$this->filterable, ...$filterable])),
            sortableAttributes: array_values(array_unique([...$this->sortable, ...$sortable])),
            searchableAttributes: $searchable,
            stripHtml: $this->stripHtml,
            stopWords: $this->stopWords,
        );
    }

    /** The connection settings: $config, with inner matches weighing less than whole words. */
    public function connectionConfig(): Config
    {
        if ($this->infix === [] || isset($this->config->fieldBoosts[self::INFIX_FIELD])) {
            return $this->config;
        }

        $settings = get_object_vars($this->config);
        $settings['fieldBoosts'] = [...$this->config->fieldBoosts, self::INFIX_FIELD => self::INFIX_BOOST];

        return new \ReflectionClass(Config::class)->newInstanceArgs($settings);
    }

    /**
     * What decides the documents beyond the schema: an index built with another one needs a rebuild.
     * The schema itself is compared by Fuzor.
     */
    public function documentsFingerprint(): string
    {
        return hash('xxh128', serialize([self::DOCUMENT_FORMAT, $this->infix, $this->infixMinLength]));
    }

    public function synonymsFingerprint(): string
    {
        return hash('xxh128', serialize([$this->equivalences, $this->synonyms]));
    }
}
