<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Read the existing index directly. Navigator requests never run the public query logging middleware. */
class IndexedPages
{
    public function search(string $query, int $page, int $perPage, array $domains = []): array
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim(str_replace('+', ' ', $query))), -1, PREG_SPLIT_NO_EMPTY);
        abort_if($words === false || count($words) > 20, 422, 'Use up to 20 search terms.');
        $match = ['word' => ['$in' => $words]];
        if ($domains) {
            // Match an entire host or a subdomain. Apply before counting, score normalization and paging.
            $hosts = implode('|', array_map(fn ($domain) => preg_quote($domain), $domains));
            $match['url'] = [
                '$regex' => '^https?://(?:[a-z0-9-]+\.)*(?:'.$hosts.')\.?(?::[0-9]+)?(?:[/?#]|$)',
                '$options' => 'i',
            ];
        }
        $mongo = DB::connection('mongodb');
        $counts = $mongo->table('words')->raw(fn ($collection) => $collection->aggregate([
            ['$match' => $match],
            ['$group' => ['_id' => '$url']],
            ['$count' => 'total'],
        ], ['maxTimeMS' => 2000])->toArray());
        $pipeline = $this->pipeline($match, $page, $perPage);
        $results = $mongo->table('words')->raw(fn ($collection) => $collection->aggregate($pipeline, [
            'allowDiskUse' => true, 'cursor' => ['batchSize' => $perPage], 'maxTimeMS' => 2000,
        ])->toArray());

        $urls = array_map(fn ($result) => $result['_id'], $results);
        $metadata = $mongo->table('metadata')->whereIn('_id', $urls)->get()->keyBy('id');
        foreach ($results as &$result) {
            $meta = $metadata->get($result['_id']);
            foreach (['description', 'last_crawled', 'summary_text', 'title'] as $field) {
                $result[$field] = $meta->{$field} ?? '';
            }
        }

        return [$results, $counts[0]['total'] ?? 0];
    }

    private function pipeline(array $match, int $page, int $perPage): array
    {
        $asDouble = static fn ($input) => ['$convert' => [
            'input' => $input, 'to' => 'double', 'onError' => 0.0, 'onNull' => 0.0,
        ]];
        $bounded = static fn ($field, $max) => ['$cond' => [
            ['$and' => [['$isNumber' => $field], ['$gte' => [$field, 0.0]], ['$lte' => [$field, $max]]]],
            $field, 0.0,
        ]];
        $maximum = static fn ($field) => [
            '$max' => $field, 'window' => ['documents' => ['unbounded', 'unbounded']],
        ];
        $normalized = static fn ($field, $max) => ['$cond' => [
            ['$gt' => [['$ifNull' => [$max, 0.0]], 0.0]], ['$divide' => [$field, $max]], 0.0,
        ]];

        return [
            ['$match' => $match],
            ['$group' => [
                '_id' => '$url',
                'cumWeight' => ['$sum' => '$weight'],
                'matchedWords' => ['$addToSet' => '$word'],
                'matchCount' => ['$sum' => 1],
            ]],
            ['$lookup' => [
                'from' => 'pagerank', 'localField' => '_id', 'foreignField' => '_id', 'as' => '_pagerankDocument',
            ]],
            ['$set' => [
                '_rawTfidf' => $asDouble('$cumWeight'),
                '_rawPageRank' => $asDouble(['$arrayElemAt' => ['$_pagerankDocument.rank', 0]]),
            ]],
            ['$set' => [
                'cumWeight' => $bounded('$_rawTfidf', PHP_FLOAT_MAX),
                'pagerank' => $bounded('$_rawPageRank', 1.0),
            ]],
            ['$setWindowFields' => ['output' => [
                '_maxTfidf' => $maximum('$cumWeight'), '_maxPageRank' => $maximum('$pagerank'),
            ]]],
            ['$set' => [
                'combinedScore' => ['$add' => [
                    ['$multiply' => [0.6, $normalized('$cumWeight', '$_maxTfidf')]],
                    ['$multiply' => [0.4, $normalized('$pagerank', '$_maxPageRank')]],
                ]],
            ]],
            ['$sort' => ['matchCount' => -1, 'combinedScore' => -1, '_id' => 1]],
            ['$skip' => ($page - 1) * $perPage],
            ['$limit' => $perPage],
            ['$unset' => ['_pagerankDocument', '_rawTfidf', '_rawPageRank', '_maxTfidf', '_maxPageRank']],
        ];
    }
}
