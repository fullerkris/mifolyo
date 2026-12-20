<?php

namespace Tests\Feature;

use App\Http\Controllers\QuerySearchController;
use App\Services\IndexedPages;
use App\Services\ResearchGraph;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use MongoDB\Client;
use MongoDB\Database;
use RuntimeException;
use Tests\TestCase;

class PageRankSearchTest extends TestCase
{
    private ?Client $mongoClient = null;

    private ?Database $mongoDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();

        $uri = getenv('QUERY_MONGO_INTEGRATION_URI');
        if (! $uri) {
            $this->markTestSkipped('QUERY_MONGO_INTEGRATION_URI is not configured');
        }

        $databaseName = 'mifolyo_query_ranking_'.bin2hex(random_bytes(8));
        $this->mongoClient = new Client($uri);
        $this->mongoDatabase = $this->mongoClient->selectDatabase($databaseName);

        config([
            'database.connections.mongodb.dsn' => $uri,
            'database.connections.mongodb.database' => $databaseName,
        ]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        if ($this->mongoDatabase !== null) {
            $this->mongoDatabase->drop();
        }
        DB::purge('mongodb');
        $this->mongoClient = null;
        $this->mongoDatabase = null;

        parent::tearDown();
    }

    public function test_indexed_map_edges_are_distinct_from_user_connections_and_only_join_saved_pages(): void
    {
        $this->mongoDatabase->selectCollection('outlinks')->insertOne([
            '_id' => 'https://example.test/a', 'links' => ['https://example.test/b', 'https://example.test/b#section', 'https://example.test/other'],
        ]);
        $graph = ResearchGraph::present(['nodes' => [
            'source:1' => ['source_id' => 1, 'page' => 1, 'url' => 'https://example.test/a#start', 'label' => 'First'],
            'source:2' => ['source_id' => 2, 'page' => 1, 'url' => 'https://example.test/b', 'label' => 'Second'],
        ], 'links' => [['id' => 7, 'origin' => 'source:1', 'target' => 'source:2', 'relation' => 'contradicts']]], null);
        $this->assertSame(['contradicts', 'indexed'], array_column($graph['links'], 'relation'));
        $this->assertSame(['source:2', 'source:2'], array_column($graph['links'], 'target'));
        $this->assertArrayNotHasKey('id', $graph['links'][1]);
    }

    public function test_private_domain_scope_limits_candidates_before_normalization_count_and_pagination(): void
    {
        $sites = ['https://EXAMPLE.test:8443/a', 'https://docs.example.test/b', 'http://other.test/c?query'];
        $outside = ['https://notexample.test/', 'https://example.test.wrong.test/', 'https://wrong.test/example.test',
            'https://example.test@wrong.test/', 'https://wrong.test/?host=example.test', 'ftp://example.test/d'];
        $words = [];
        foreach ([...$sites, ...$outside] as $index => $url) {
            $words[] = ['word' => 'private', 'url' => $url, 'weight' => $index < 3 ? 3 - $index : 100];
        }
        $this->mongoDatabase->selectCollection('words')->insertMany($words);
        $this->mongoDatabase->selectCollection('metadata')->insertOne($this->metadataDocument($sites[0], 'Scoped'));
        $search = app(IndexedPages::class);
        [$first, $total] = $search->search('Private', 1, 2, ['example.test', 'other.test']);
        [$last] = $search->search('Private', 2, 2, ['example.test', 'other.test']);
        $this->assertSame(3, $total);
        $this->assertSame($sites, array_column([...$first, ...$last], '_id'));
        $this->assertSame('Scoped', $first[0]['title']);
        $this->assertEqualsWithDelta(.6, $first[0]['combinedScore'], 1e-12);
    }

    public function test_pagerank_scores_the_complete_candidate_set_before_pagination(): void
    {
        $primary = 'https://primary.test/';
        $promoted = 'https://promoted.test/';
        $words = [
            ['word' => 'alpha', 'url' => $primary, 'weight' => 0.1],
            ['word' => 'beta', 'url' => $primary, 'weight' => 0.1],
            ['word' => 'alpha', 'url' => $promoted, 'weight' => 0.9],
        ];
        $metadata = [
            $this->metadataDocument($primary, 'Primary'),
            $this->metadataDocument($promoted, 'Promoted'),
        ];
        for ($index = 0; $index < 20; $index++) {
            $url = sprintf('https://baseline-%02d.test/', $index);
            $words[] = ['word' => 'alpha', 'url' => $url, 'weight' => 1.0];
            $metadata[] = $this->metadataDocument($url, 'Baseline '.$index);
        }

        $this->mongoDatabase->selectCollection('words')->insertMany($words);
        $this->mongoDatabase->selectCollection('metadata')->insertMany($metadata);
        $this->mongoDatabase->selectCollection('pagerank')->insertOne([
            '_id' => $promoted,
            'rank' => 1.0,
        ]);

        $response = $this->getJson('/api/search_force?q=alpha%2Bbeta');

        $response
            ->assertOk()
            ->assertJsonPath('meta.total', 22)
            ->assertJsonCount(20, 'results')
            ->assertJsonPath('results.0._id', $primary)
            ->assertJsonPath('results.1._id', $promoted)
            ->assertJsonPath('results.1.title', 'Promoted');

        $promotedResult = $response->json('results.1');
        $this->assertEqualsWithDelta(1.0, $promotedResult['pagerank'], 1e-12);
        $this->assertEqualsWithDelta(0.94, $promotedResult['combinedScore'], 1e-12);
    }

    public function test_missing_zero_scores_have_deterministic_pagination(): void
    {
        $words = [];
        $metadata = [];
        $expectedURLs = [];
        for ($index = 0; $index < 21; $index++) {
            $url = sprintf('https://zero-%02d.test/', $index);
            $expectedURLs[] = $url;
            $words[] = ['word' => 'alpha', 'url' => $url, 'weight' => 0.0];
            $metadata[] = $this->metadataDocument($url, 'Zero '.$index);
        }
        $this->mongoDatabase->selectCollection('words')->insertMany($words);
        $this->mongoDatabase->selectCollection('metadata')->insertMany($metadata);

        $firstPage = $this->getJson('/api/search_force?q=alpha');
        $secondPage = $this->getJson('/api/search_force?q=alpha&page=2');

        $firstPage->assertOk()->assertJsonCount(20, 'results');
        $secondPage->assertOk()->assertJsonCount(1, 'results');
        $firstPageURLs = array_column($firstPage->json('results'), '_id');
        $secondPageURLs = array_column($secondPage->json('results'), '_id');
        $this->assertSame(array_slice($expectedURLs, 0, 20), $firstPageURLs);
        $this->assertSame(array_slice($expectedURLs, 20), $secondPageURLs);
        $this->assertSame([], array_intersect($firstPageURLs, $secondPageURLs));

        foreach (array_merge($firstPage->json('results'), $secondPage->json('results')) as $result) {
            $this->assertEqualsWithDelta(0.0, $result['pagerank'], 1e-12);
            $this->assertEqualsWithDelta(0.0, $result['combinedScore'], 1e-12);
        }
    }

    public function test_non_finite_scores_are_excluded_from_ranking(): void
    {
        $infiniteURL = 'https://infinite.test/';
        $nanURL = 'https://nan.test/';
        $this->mongoDatabase->selectCollection('words')->insertMany([
            ['word' => 'alpha', 'url' => $infiniteURL, 'weight' => INF],
            ['word' => 'alpha', 'url' => $nanURL, 'weight' => NAN],
        ]);
        $this->mongoDatabase->selectCollection('metadata')->insertMany([
            $this->metadataDocument($infiniteURL, 'Infinite'),
            $this->metadataDocument($nanURL, 'NaN'),
        ]);
        $this->mongoDatabase->selectCollection('pagerank')->insertMany([
            ['_id' => $infiniteURL, 'rank' => INF],
            ['_id' => $nanURL, 'rank' => NAN],
        ]);

        $response = $this->getJson('/api/search_force?q=alpha');

        $response->assertOk()->assertJsonCount(2, 'results');
        foreach ($response->json('results') as $result) {
            $this->assertEqualsWithDelta(0.0, $result['pagerank'], 1e-12);
            $this->assertEqualsWithDelta(0.0, $result['combinedScore'], 1e-12);
        }
    }

    public function test_html_search_renders_indexed_sources_and_the_second_page(): void
    {
        $words = [];
        $metadata = [];
        for ($index = 1; $index <= 21; $index++) {
            $url = sprintf('https://source-%02d.test/article?a=1&b=two', $index);
            $words[] = ['word' => 'alpha', 'url' => $url, 'weight' => 1.0];
            $metadata[] = $this->metadataDocument($url, 'Indexed source '.$index);
        }
        $this->mongoDatabase->selectCollection('words')->insertMany($words);
        $this->mongoDatabase->selectCollection('metadata')->insertMany($metadata);

        $this->get('/search/exact?q=alpha')->assertOk()
            ->assertSee('Indexed source 1')->assertSee('Indexed source 20')->assertDontSee('Indexed source 21')
            ->assertSee('data-discuss-url="https://source-01.test/article?a=1&amp;b=two"', false)
            ->assertSee('q=alpha&amp;page=2', false);
        $this->get('/search/exact?q=alpha&page=2')->assertOk()
            ->assertSee('Indexed source 21')->assertDontSee('Indexed source 20')
            ->assertSee('aria-current="page" aria-label="Page 2"', false);
    }

    public function test_indexed_metadata_is_presented_as_relevant_escaped_text_while_json_stays_raw(): void
    {
        $source = 'https://example.test/caf%C3%A9?x=1&y=two';
        $summary = str_repeat('An introductory paragraph. ', 30).'Useful café context from the stored page. '.str_repeat('More background. ', 20);
        $this->mongoDatabase->words->insertOne(['word' => 'café', 'url' => $source, 'weight' => 1]);
        $this->mongoDatabase->metadata->insertOne([
            '_id' => $source, 'title' => 'CAFÉ <img src=x onerror=bad()>',
            'summary_text' => $summary, 'description' => 'A generic description.',
        ]);
        $this->get('/search/exact?q=caf%C3%A9%20C%2B%2B')->assertOk()
            ->assertSee('Results for “café C++”')
            ->assertSee('<mark class="mf-result-match">CAFÉ</mark>', false)
            ->assertSee('<mark class="mf-result-match">café</mark>', false)
            ->assertSee('context from the stored page.')->assertSee('&lt;img src=x', false)
            ->assertDontSee('<img src=x', false)->assertSee('data-discuss-url="'.e($source).'"', false);
        $this->getJson('/api/search_force?q=caf%C3%A9')->assertOk()
            ->assertJsonPath('results.0.summary_text', $summary)
            ->assertJsonPath('results.0.title', 'CAFÉ <img src=x onerror=bad()>');
    }

    public function test_image_association_results_keep_source_url_as_public_id(): void
    {
        $source = 'https://cdn.example.test/shared.jpg';
        $pageA = 'https://page-a.test/';
        $pageB = 'https://page-b.test/';
        $associationA = hash('sha256', $pageA."\0".$source);
        $associationB = hash('sha256', $pageB."\0".$source);
        $this->mongoDatabase->selectCollection('word_images')->insertMany([
            ['word' => 'shared', 'association_id' => $associationA, 'page_url' => $pageA, 'weight' => 30],
            ['word' => 'shared', 'association_id' => $associationB, 'page_url' => $pageB, 'weight' => 20],
        ]);
        $this->mongoDatabase->selectCollection('images')->insertMany([
            ['_id' => $associationA, 'source_url' => $source, 'page_url' => $pageA, 'alt' => 'A', 'filename' => 'shared.jpg'],
            ['_id' => $associationB, 'source_url' => $source, 'page_url' => $pageB, 'alt' => 'B', 'filename' => 'shared.jpg'],
        ]);
        $this->mongoDatabase->selectCollection('metadata')->insertMany([
            $this->metadataDocument($pageA, 'Page A'),
            $this->metadataDocument($pageB, 'Page B'),
        ]);

        [$results, $total] = $this->app->make(QuerySearchController::class)
            ->getTopImages('shared', 1, 20);

        $this->assertSame(2, $total);
        $this->assertCount(2, $results);
        $this->assertSame([$source, $source], array_column($results, '_id'));
        $this->assertEqualsCanonicalizing([$pageA, $pageB], array_column($results, 'page_url'));
        $this->assertArrayNotHasKey('association_id', $results[0]);
    }

    public function test_search_rejects_invalid_or_excessive_input(): void
    {
        $this->getJson('/api/search_force?q[]=alpha')->assertUnprocessable();
        $this->getJson('/api/search_force?q=alpha&page=0')->assertUnprocessable();
        $this->getJson('/api/search_force?q=%FF')->assertUnprocessable();
        $this->getJson('/api/search_force?'.http_build_query([
            'q' => implode(' ', array_fill(0, 21, 'term')),
        ]))->assertUnprocessable();

        $this->getJson('/api/search_force?q=0')
            ->assertOk()
            ->assertJsonPath('query', '0');
        $this->getJson('/api/search_images?q[]=alpha')->assertUnprocessable();
        $this->get('/api/search_images?q=0')->assertOk();
    }

    public function test_image_pages_have_stable_pagination_exact_sources_and_malformed_metadata_fallbacks(): void
    {
        for ($number = 1; $number <= 25; $number++) {
            $id = sprintf('association-%02d', $number);
            $pageUrl = 'https://example.test/page/'.$number.'?b=2&a=1#details';
            $imageUrl = 'https://cdn.example.test/shared.jpg';
            $this->mongoDatabase->word_images->insertOne(['word' => 'café', 'association_id' => $id, 'weight' => 1]);
            $this->mongoDatabase->images->insertOne(['_id' => $id, 'source_url' => $imageUrl, 'page_url' => $pageUrl, 'alt' => ['invalid']]);
            $this->mongoDatabase->metadata->insertOne(['_id' => $pageUrl, 'title' => 'Image page '.$number, 'summary_text' => ['invalid']]);
        }
        $from = '/search/exact?q=caf%C3%A9&page=2';
        $response = $this->get('/images?'.http_build_query(['q' => "CAFÉ\tmore", 'from' => $from]));
        $response->assertOk()->assertViewHas('total', 25)->assertViewHas('results', fn ($results) => count($results) === 20)
            ->assertSee('href="https://example.test/page/1?b=2&amp;a=1#details"', false)
            ->assertSee('src="https://cdn.example.test/shared.jpg"', false)
            ->assertSee('from=%2Fsearch%2Fexact%3Fq%3Dcaf%25C3%25A9%26page%3D2', false);
        $this->get('/images?q=caf%C3%A9&page=2')->assertOk()->assertViewHas('results', function ($results) {
            $this->assertCount(5, $results);
            $this->assertSame('Image page 21', $results[0]['page_title']);

            return true;
        })->assertDontSee('rel="next"', false);
        $this->get('/images?q=caf%C3%A9&page=3')->assertOk()->assertSee('No images on this page')->assertSee('Back to first page');
        $this->get('/api/search_images?q=caf%C3%A9')->assertOk()->assertSee('Image page 1');
    }

    public function test_page_links_filter_invalid_edges_deduplicate_paginate_and_escape_graph_metadata(): void
    {
        $source = 'https://example.test/source?b=2&a=1#details';
        $links = array_map(fn ($n) => sprintf('https://example.test/link/%02d', $n), range(1, 25));
        $this->mongoDatabase->outlinks->insertOne(['_id' => $source, 'links' => array_merge(array_reverse($links), [$links[0], 'javascript:alert(1)', ['invalid'], null])]);
        $this->mongoDatabase->backlinks->insertOne(['_id' => $source, 'links' => [$links[0], 'https://other.test/incoming']]);
        $this->mongoDatabase->metadata->insertMany([
            ['_id' => $source, 'title' => '<script>bad()</script>'],
            ['_id' => $links[0], 'title' => '<img src=x onerror=bad()>'],
            ['_id' => $links[1], 'title' => ['invalid']],
        ]);
        $params = ['url' => $source, 'from' => '/search/exact?q=alpha&page=2'];
        $this->get('/page-links?'.http_build_query($params))->assertOk()
            ->assertViewHas('counts', ['outgoing' => 25, 'incoming' => 2])
            ->assertViewHas('connections', fn ($links) => count($links) === 20 && $links[0]['incoming'])
            ->assertViewHas('mapLinks', fn ($links) => count($links) === 21)
            ->assertSee('&lt;script&gt;bad()&lt;/script&gt;', false)->assertSee('&lt;img src=x onerror=bad()&gt;', false)
            ->assertDontSee('<img src=x', false)->assertDontSee('<script>bad()', false)->assertDontSee('javascript:', false)
            ->assertSee('Links both ways')->assertSee('Page title not indexed')->assertSee('href="'.e($source).'"', false);
        $this->get('/page-links?'.http_build_query($params + ['page' => 2]))->assertOk()
            ->assertViewHas('connections', fn ($links) => count($links) === 5 && str_ends_with($links[0]['url'], '/21'))
            ->assertDontSee('rel="next"', false);
        $this->get('/page-links?'.http_build_query($params + ['direction' => 'incoming']))->assertOk()
            ->assertViewHas('connections', fn ($links) => count($links) === 2)->assertSee('https://other.test/incoming');
        $this->get('/page-links?'.http_build_query($params + ['page' => 3]))->assertOk()->assertSee('No links on this page');
        $this->get('/api/page-connections?'.http_build_query($params))->assertOk()->assertSee('Page links');
    }

    public function test_missing_or_malformed_link_documents_have_honest_empty_states(): void
    {
        $source = 'https://example.test/missing';
        $this->mongoDatabase->outlinks->insertOne(['_id' => $source, 'links' => 'bad shape']);
        $this->get('/page-links?'.http_build_query(['url' => $source]))->assertOk()
            ->assertSee('No outgoing links indexed')->assertSee('This does not mean the page has no links on the web.')
            ->assertDontSee('data-map-canvas', false)->assertDontSee('aria-label="Page link result pages"', false);
    }

    public function test_fuzzy_search_normalizes_and_matches_uppercase_accented_input(): void
    {
        $url = 'https://unicode.test/';
        $this->mongoDatabase->selectCollection('dictionary')->insertOne(['_id' => 'école']);
        $this->mongoDatabase->selectCollection('words')->insertOne([
            'word' => 'école',
            'url' => $url,
            'weight' => 1.0,
        ]);
        $this->mongoDatabase->selectCollection('metadata')->insertOne(
            $this->metadataDocument($url, 'Unicode'),
        );

        $this->getJson('/api/search?'.http_build_query(['q' => 'ÉCOLO']))
            ->assertOk()
            ->assertJsonPath('query', 'école')
            ->assertJsonPath('results.0._id', $url);
    }

    public function test_telemetry_write_failure_does_not_fail_search(): void
    {
        Redis::shouldReceive('incr')->once()->with('total_searches')->andThrow(new RuntimeException);
        Log::spy();

        $url = 'https://telemetry-failure.test/';
        $this->mongoDatabase->selectCollection('dictionary')->insertOne(['_id' => 'alpha']);
        $this->mongoDatabase->selectCollection('words')->insertOne([
            'word' => 'alpha',
            'url' => $url,
            'weight' => 1.0,
        ]);
        $this->mongoDatabase->selectCollection('metadata')->insertOne(
            $this->metadataDocument($url, 'Telemetry failure'),
        );

        $this->getJson('/api/search?q=alpha')
            ->assertOk()
            ->assertJsonPath('results.0._id', $url);
        Log::shouldHaveReceived('warning')->once()->with('Search telemetry unavailable.');
    }

    public function test_dictionary_returns_validated_pagination_metadata(): void
    {
        $this->mongoDatabase->selectCollection('dictionary')->insertMany([
            ['_id' => 'alpha'],
            ['_id' => 'beta'],
            ['_id' => 'delta'],
            ['_id' => 'epsilon'],
            ['_id' => 'gamma'],
        ]);

        $this->getJson('/api/dictionary?limit=2&page=2')
            ->assertOk()
            ->assertJsonPath('status', 'up')
            ->assertJsonPath('dictionary', ['delta', 'epsilon'])
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 3);

        $this->getJson('/api/dictionary?limit=0')->assertUnprocessable();
        $this->getJson('/api/dictionary?page=0')->assertUnprocessable();
    }

    private function metadataDocument(string $url, string $title): array
    {
        return [
            '_id' => $url,
            'title' => $title,
            'description' => '',
            'last_crawled' => '',
            'summary_text' => '',
        ];
    }
}
