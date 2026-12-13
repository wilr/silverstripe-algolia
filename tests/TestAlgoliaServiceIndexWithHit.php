<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use SilverStripe\Dev\TestOnly;

/**
 * Mock index that returns a configurable Algolia hit for {@see AlgoliaQuerier::fetchResults} tests.
 */
class TestAlgoliaServiceIndexWithHit extends TestAlgoliaServiceIndex implements TestOnly
{
    public static int $objectSilverstripeId = 0;

    /**
     * When set, returned from search() instead of the single default hit.
     *
     * @var array<string, mixed>|null
     */
    public static ?array $response = null;

    /**
     * @var array<string, mixed>
     */
    public static array $lastRequestOptions = [];

    public static function reset(): void
    {
        self::$objectSilverstripeId = 0;
        self::$response = null;
        self::$lastRequestOptions = [];
    }

    /**
     * @param array<string, mixed> $requestOptions
     * @return array<string, mixed>
     */
    public function search($query, $requestOptions = [])
    {
        self::$lastRequestOptions = $requestOptions;

        if (self::$response !== null) {
            return self::$response;
        }

        $id = self::$objectSilverstripeId;

        return [
            'hits' => [
                [
                    'objectClassName' => AlgoliaTestObject::class,
                    'objectSilverstripeID' => $id,
                ],
            ],
            'page' => 0,
            'nbHits' => 1,
            'hitsPerPage' => 10,
        ];
    }
}
