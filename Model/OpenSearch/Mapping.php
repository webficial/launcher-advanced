<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

/** Define catalog fields and weight exact names above phrases, prefixes and fuzzy matches. */
class Mapping
{
    /**
     * Index default names as exact, standard and edge prefix fields.
     *
     * @param string $type
     */
    public function definition(string $type): array
    {
        $name = [
            'type' => 'text',
            'fields' => [
                'exact' => ['type' => 'keyword', 'normalizer' => 'launcher_lowercase'],
                'prefix' => ['type' => 'text', 'analyzer' => 'launcher_prefix', 'search_analyzer' => 'standard'],
            ],
        ];
        $properties = [
            'entity_id' => ['type' => 'long'],
            'name' => $name,
        ];
        if ($type === 'product-name') {
            $properties['sku'] = ['type' => 'keyword', 'normalizer' => 'launcher_lowercase'];
            $properties['type_id'] = ['type' => 'keyword', 'index' => false, 'doc_values' => false];
        } else {
            $properties['path_names'] = $name;
            $properties['path'] = ['type' => 'keyword', 'index' => false, 'doc_values' => false];
        }
        return [
            'settings' => [
                'number_of_shards' => 1,
                'index.max_ngram_diff' => 18,
                'analysis' => [
                    'normalizer' => ['launcher_lowercase' => ['type' => 'custom', 'filter' => ['lowercase']]],
                    'filter' => ['launcher_edge' => ['type' => 'edge_ngram', 'min_gram' => 2, 'max_gram' => 20]],
                    'analyzer' => [
                        'launcher_prefix' => [
                            'type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'launcher_edge'],
                        ],
                    ],
                ],
            ],
            'mappings' => ['dynamic' => 'strict', 'properties' => $properties],
        ];
    }

    /**
     * Deliberately require all name words; typo matches rank below exact/phrase/prefix.
     *
     * @param string $type
     * @param string $query
     * @param bool $fuzzy
     */
    public function query(string $type, string $query, bool $fuzzy): array
    {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
        $fields = $type === 'category-name' ? ['name' => 1.0, 'path_names' => 0.5] : ['name' => 1.0];
        $clauses = [];
        foreach ($fields as $field => $weight) {
            $clauses[] = ['term' => [$field . '.exact' => ['value' => $lower, 'boost' => 30 * $weight]]];
            $clauses[] = ['match_phrase' => [$field => ['query' => $query, 'boost' => 12 * $weight]]];
            $clauses[] = ['match' => [$field => ['query' => $query, 'operator' => 'and', 'boost' => 6 * $weight]]];
            $clauses[] = ['match' => [$field . '.prefix' => [
                'query' => $query, 'operator' => 'and', 'boost' => 3 * $weight,
            ]]];
            if ($fuzzy && strlen($query) >= 4) {
                $clauses[] = ['match' => [$field => [
                    'query' => $query, 'operator' => 'and', 'fuzziness' => 'AUTO:4,7',
                    'prefix_length' => 1, 'max_expansions' => 15, 'boost' => 0.5 * $weight,
                ]]];
            }
        }
        if ($type === 'product-name') {
            $clauses[] = ['term' => ['sku' => ['value' => $lower, 'boost' => 50]]];
            $clauses[] = ['prefix' => ['sku' => ['value' => $lower, 'boost' => 4]]];
        }
        return [
            'size' => 20,
            'track_total_hits' => false,
            'timeout' => '350ms',
            'sort' => [['_score' => 'desc'], ['entity_id' => 'asc']],
            'query' => ['bool' => ['should' => $clauses, 'minimum_should_match' => 1]],
        ];
    }
}
