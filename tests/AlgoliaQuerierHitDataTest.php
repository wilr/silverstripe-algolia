<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\PaginatedList;
use SilverStripe\ORM\DataObjectSchema;
use SilverStripe\TemplateEngine\SSTemplateEngine;
use SilverStripe\View\ViewLayerData;
use Wilr\SilverStripe\Algolia\Extensions\AlgoliaObjectExtension;
use Wilr\SilverStripe\Algolia\Service\AlgoliaQuerier;
use Wilr\SilverStripe\Algolia\Service\AlgoliaService;

/**
 * Records returned by AlgoliaQuerier carry their Algolia hit, so templates
 * can show snippets and highlights (#66).
 */
class AlgoliaQuerierHitDataTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        AlgoliaTestObject::class,
    ];

    protected static $required_extensions = [
        AlgoliaTestObject::class => [
            AlgoliaObjectExtension::class,
        ],
    ];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        Injector::inst()->get(DataObjectSchema::class)->reset();
    }

    protected function setUp(): void
    {
        parent::setUp();

        TestAlgoliaServiceIndexWithHit::reset();
        Injector::inst()->registerService(new TestAlgoliaServiceSearchHit(), AlgoliaService::class);

        // AlgoliaTestObject is only viewable by admins
        $this->logInWithPermission('ADMIN');
    }

    protected function tearDown(): void
    {
        TestAlgoliaServiceIndexWithHit::reset();
        Injector::inst()->registerService(new TestAlgoliaService(), AlgoliaService::class);

        parent::tearDown();
    }

    public function testSnippetIsEscapedExceptForHighlightTags(): void
    {
        $record = $this->createRecord('Lifting');

        $result = $this->searchReturning([
            $this->hit($record, [
                '_snippetResult' => [
                    'objectForTemplate' => [
                        'value' => 'Use <script>alert(1)</script> to <em>lift</em> safely & well',
                        'matchLevel' => 'full',
                    ],
                ],
            ]),
        ])->first();

        $this->assertSame(
            'Use &lt;script&gt;alert(1)&lt;/script&gt; to <em>lift</em> safely &amp; well',
            $result->AlgoliaSnippet('objectForTemplate')->forTemplate()
        );
    }

    public function testHighlightIsEscapedExceptForHighlightTags(): void
    {
        $record = $this->createRecord('Fish & <b>Chips</b>');

        $result = $this->searchReturning([
            $this->hit($record, [
                '_highlightResult' => [
                    'objectTitle' => ['value' => '<em>Fish</em> & <b>Chips</b>', 'matchLevel' => 'partial'],
                ],
            ]),
        ])->first();

        $this->assertSame(
            '<em>Fish</em> &amp; &lt;b&gt;Chips&lt;/b&gt;',
            $result->AlgoliaHighlight('objectTitle')->forTemplate()
        );
    }

    public function testArrayAttributeResultsAreJoined(): void
    {
        $record = $this->createRecord('Tags');

        $result = $this->searchReturning([
            $this->hit($record, [
                '_highlightResult' => [
                    'Terms' => [
                        ['value' => '<em>Safety</em>', 'matchLevel' => 'full'],
                        ['value' => 'Health', 'matchLevel' => 'none'],
                    ],
                ],
            ]),
        ])->first();

        $this->assertSame('<em>Safety</em>, Health', $result->AlgoliaHighlight('Terms')->forTemplate());
    }

    public function testFallsBackToEscapedAttributeWithoutSnippet(): void
    {
        $record = $this->createRecord('Plain');

        $result = $this->searchReturning([
            $this->hit($record, ['objectTitle' => 'Plain <i>title</i>']),
        ])->first();

        $this->assertSame('Plain &lt;i&gt;title&lt;/i&gt;', $result->AlgoliaSnippet('objectTitle')->forTemplate());
        $this->assertNull($result->AlgoliaSnippet('notInTheHit'));
    }

    public function testHitDataStaysWithItsRecordWhenHitsAreDropped(): void
    {
        $first = $this->createRecord('First');
        $second = $this->createRecord('Second');

        $results = $this->searchReturning(
            [
                // No longer in the database, so dropped from the results
                ['objectClassName' => AlgoliaTestObject::class, 'objectSilverstripeID' => 999999],
                $this->hit($first, ['_snippetResult' => ['objectForTemplate' => ['value' => 'first <em>hit</em>']]]),
                $this->hit($second, ['_snippetResult' => ['objectForTemplate' => ['value' => 'second <em>hit</em>']]]),
            ],
            ['page' => 1, 'hitsPerPage' => 3, 'queryID' => 'abc123']
        );

        $records = $results->toArray();
        $this->assertCount(2, $records);

        $this->assertSame($first->ID, $records[0]->ID);
        $this->assertSame('first <em>hit</em>', $records[0]->AlgoliaSnippet('objectForTemplate')->forTemplate());
        $this->assertSame(5, $records[0]->getAlgoliaPosition());

        $this->assertSame($second->ID, $records[1]->ID);
        $this->assertSame('second <em>hit</em>', $records[1]->AlgoliaSnippet('objectForTemplate')->forTemplate());
        $this->assertSame(6, $records[1]->getAlgoliaPosition());

        $this->assertSame('abc123', $records[1]->getAlgoliaQueryID());
        $this->assertSame($second->ID, $records[1]->getAlgoliaHit()['objectSilverstripeID']);
    }

    public function testQueryIdIsNullWithoutClickAnalytics(): void
    {
        $record = $this->createRecord('No analytics');

        $result = $this->searchReturning([$this->hit($record)])->first();

        $this->assertNull($result->getAlgoliaQueryID());
        $this->assertSame(1, $result->getAlgoliaPosition());
    }

    public function testDefaultHighlightTagsAreRequested(): void
    {
        $this->searchReturning([]);

        $this->assertSame('<em>', TestAlgoliaServiceIndexWithHit::$lastRequestOptions['highlightPreTag']);
        $this->assertSame('</em>', TestAlgoliaServiceIndexWithHit::$lastRequestOptions['highlightPostTag']);
    }

    public function testCustomHighlightTagsAreRespected(): void
    {
        $record = $this->createRecord('Custom tags');

        TestAlgoliaServiceIndexWithHit::$response = $this->response([
            $this->hit($record, [
                '_snippetResult' => [
                    'objectForTemplate' => ['value' => 'An <em>emphasised</em> <mark class="hit">match</mark>'],
                ],
            ]),
        ]);

        $result = Injector::inst()->get(AlgoliaQuerier::class)->fetchResults('testIndex', 'match', [
            'highlightPreTag' => '<mark class="hit">',
            'highlightPostTag' => '</mark>',
        ])->first();

        $this->assertSame('<mark class="hit">', TestAlgoliaServiceIndexWithHit::$lastRequestOptions['highlightPreTag']);
        $this->assertSame(
            'An &lt;em&gt;emphasised&lt;/em&gt; <mark class="hit">match</mark>',
            $result->AlgoliaSnippet('objectForTemplate')->forTemplate()
        );
    }

    public function testSnippetRendersInTemplatesWithoutDoubleEscaping(): void
    {
        $record = $this->createRecord('Template');

        $result = $this->searchReturning([
            $this->hit($record, [
                '_snippetResult' => ['objectForTemplate' => ['value' => 'A & <em>B</em>']],
            ]),
        ])->first();

        $html = SSTemplateEngine::create()->renderString(
            '<p>$AlgoliaSnippet("objectForTemplate")</p>',
            ViewLayerData::create($result)
        );

        $this->assertSame('<p>A &amp; <em>B</em></p>', $html);
    }

    public function testRecordsNotFromASearchHaveNoHitData(): void
    {
        $record = $this->createRecord('Not searched');

        $this->assertNull($record->getAlgoliaHit());
        $this->assertNull($record->getAlgoliaPosition());
        $this->assertNull($record->AlgoliaSnippet('objectForTemplate'));
        $this->assertNull($record->AlgoliaHighlight('objectTitle'));
    }

    private function createRecord(string $title): AlgoliaTestObject
    {
        $record = AlgoliaTestObject::create(['Title' => $title, 'Active' => true]);
        $record->write();

        return $record;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function hit(AlgoliaTestObject $record, array $extra = []): array
    {
        return [
            'objectClassName' => AlgoliaTestObject::class,
            'objectSilverstripeID' => $record->ID,
        ] + $extra;
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function response(array $hits, array $extra = []): array
    {
        return $extra + [
            'hits' => $hits,
            'page' => 0,
            'nbHits' => count($hits),
            'hitsPerPage' => 10,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     * @param array<string, mixed> $extra
     * @return PaginatedList<ArrayList<AlgoliaTestObject>, AlgoliaTestObject>
     */
    private function searchReturning(array $hits, array $extra = []): PaginatedList
    {
        TestAlgoliaServiceIndexWithHit::$response = $this->response($hits, $extra);

        return Injector::inst()->get(AlgoliaQuerier::class)->fetchResults('testIndex', 'query');
    }
}
