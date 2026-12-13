<?php

namespace Wilr\SilverStripe\Algolia\Service;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\PaginatedList;
use SilverStripe\ORM\DataObject;
use Throwable;

/**
 * Wraps the Algolia SDK to return Silverstripe ORM records
 */
class AlgoliaQuerier
{
    /**
     * Key used to store the Algolia hit on each returned record. Read it with
     * {@see \Wilr\SilverStripe\Algolia\Extensions\AlgoliaObjectExtension::getAlgoliaHit()}.
     */
    public const HIT_DATA_KEY = '__algoliaHit';

    /**
     * Highlight tags requested from Algolia when the search parameters don't
     * set their own. These are Algolia's defaults; sending them explicitly
     * means snippets can be escaped safely whatever the index settings say.
     */
    public const DEFAULT_HIGHLIGHT_PRE_TAG = '<em>';

    public const DEFAULT_HIGHLIGHT_POST_TAG = '</em>';

    /**
     * Raw Algolia SDK response payload from the previous query, when available.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $lastResult = null;

    /**
     * @param array<string, mixed> $searchParameters
     * @param array<string, mixed> $ORMFilters Filters applied to ORM results before assembling the PaginatedList.
     *
     * @return PaginatedList<ArrayList<DataObject>|ArrayList<object>, DataObject>
     */
    public function fetchResults(
        ?string $selectedIndex = null,
        string $query = '',
        array $searchParameters = [],
        array $ORMFilters = [],
    ): PaginatedList {
        $service = Injector::inst()->get(AlgoliaService::class);
        $results = false;

        if (!$selectedIndex) {
            $picked = array_key_first($service->indexes);
            if ($picked === null) {
                return PaginatedList::create(ArrayList::create());
            }
            $selectedIndex = (string) $picked;
        }

        $searchParameters += [
            'highlightPreTag' => self::DEFAULT_HIGHLIGHT_PRE_TAG,
            'highlightPostTag' => self::DEFAULT_HIGHLIGHT_POST_TAG,
        ];

        try {
            $selectedIndexEnvironment = $service->environmentizeIndex($selectedIndex);
            $index = $service->getSearchClient()->initIndex($selectedIndexEnvironment);
            $results = $index->search($query, $searchParameters);
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error($e);
        }

        $records = ArrayList::create();
        $totalItems = 0;

        if ($results && isset($results['hits'])) {
            $totalItems = isset($results['nbHits']) ? $results['nbHits'] : 0;
            $firstPosition = (int) ($results['page'] ?? 0) * (int) ($results['hitsPerPage'] ?? 0) + 1;

            foreach (array_values($results['hits']) as $hitIndex => $hit) {
                $className = isset($hit['objectClassName']) ? $hit['objectClassName'] : null;
                $id = isset($hit['objectSilverstripeID']) ? $hit['objectSilverstripeID'] : null;

                if (!$id || !$className) {
                    $totalItems--;
                    continue;
                }

                try {
                    $record = $className::get()->byId($id);

                    if ($record && $record->canView()) {
                        $record->setDynamicData(self::HIT_DATA_KEY, [
                            'hit' => $hit,
                            'queryID' => $results['queryID'] ?? null,
                            // 1-based position in the whole result set, as
                            // expected by Algolia Insights click events
                            'position' => $firstPosition + $hitIndex,
                            'highlightPreTag' => (string) $searchParameters['highlightPreTag'],
                            'highlightPostTag' => (string) $searchParameters['highlightPostTag'],
                        ]);

                        $records->push($record);
                    } else {
                        $totalItems--;
                    }
                } catch (Throwable $e) {
                    Injector::inst()->get(LoggerInterface::class)->notice($e);
                }
            }
        }

        $this->lastResult = is_array($results) ? $results : null;

        if (!empty($ORMFilters)) {
            $records = $records->filter($ORMFilters);
        }

        $output = PaginatedList::create($records);

        if ($results) {
            $output = $output->setCurrentPage($results['page'] + 1)
                ->setTotalItems($totalItems)
                ->setLimitItems(false)
                ->setPageStart($results['page'] * $results['hitsPerPage'])
                ->setPageLength($results['hitsPerPage']);
        }

        return $output;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastResult(): ?array
    {
        return $this->lastResult;
    }
}
