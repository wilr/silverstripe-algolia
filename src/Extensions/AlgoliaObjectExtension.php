<?php

namespace Wilr\SilverStripe\Algolia\Extensions;

use Psr\Log\LoggerInterface;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use Ramsey\Uuid\Uuid;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\Services\QueuedJobService;
use Throwable;
use Wilr\Silverstripe\Algolia\Jobs\AlgoliaDeleteItemJob;
use Wilr\Silverstripe\Algolia\Jobs\AlgoliaIndexItemJob;
use Wilr\SilverStripe\Algolia\Service\AlgoliaIndexer;
use Wilr\SilverStripe\Algolia\Service\AlgoliaQuerier;

/**
 * @extends Extension<DataObject>
 */
class AlgoliaObjectExtension extends Extension
{
    use Configurable;

    /**
     * @config
     */
    private static bool $enable_indexer = true;

    /**
     * @config
     */
    private static bool $use_queued_indexing = false;

    /**
     * Whether to index pages which anonymous visitors can't view, such as
     * pages limited to logged-in users or specific groups.
     *
     * Algolia search-only API keys are public, so only enable this if every
     * search goes through {@see \Wilr\SilverStripe\Algolia\Service\AlgoliaQuerier}
     * (which drops records the current member can't view) or you restrict
     * results with secured API keys.
     *
     * @config
     */
    private static bool $index_restricted_pages = false;

    private static array $db = [
        'AlgoliaIndexed' => 'Datetime',
        'AlgoliaError' => 'Varchar(200)',
        'AlgoliaUUID' => 'Varchar(200)'
    ];

    /**
     * @return bool
     */
    public function indexEnabled(): bool
    {
        return $this->config()->get('enable_indexer') ? true : false;
    }



    public function updateCMSFields(FieldList $fields): void
    {
        $fields->removeByName('AlgoliaIndexed');
        $fields->removeByName('AlgoliaUUID');
        $fields->removeByName('AlgoliaError');
    }


    public function updateSettingsFields(FieldList $fields): void
    {
        if ($this->indexEnabled()) {
            $fields->addFieldsToTab(
                'Root.Search',
                [
                    ReadonlyField::create('AlgoliaIndexed', _t(__CLASS__ . '.LastIndexed', 'Last indexed in Algolia'))
                        ->setDescription($this->owner->AlgoliaError),
                    ReadonlyField::create('AlgoliaUUID', _t(__CLASS__ . '.UUID', 'Algolia UUID'))
                ]
            );
        }
    }

    /**
     * Returns whether this object should be indexed into Algolia.
     */
    public function canIndexInAlgolia(): bool
    {
        if ($this->owner->hasField('ShowInSearch') && !$this->owner->ShowInSearch) {
            return false;
        }

        if (!$this->config()->get('index_restricted_pages') && !$this->isPubliclyViewable()) {
            return false;
        }

        return true;
    }

    /**
     * Whether an anonymous visitor can view the published version of this
     * page. Only applies to pages: other objects commonly don't define
     * canView() for the public, so use canIndexInAlgolia() on them to exclude
     * private records.
     */
    public function isPubliclyViewable(): bool
    {
        $owner = $this->owner;

        if (!$owner instanceof SiteTree) {
            return true;
        }

        // Check as a logged out visitor, not whoever triggered the index
        // (e.g. a CMS user publishing the page).
        return (bool) Member::actAs(null, static fn () => $owner->canViewStage(Versioned::LIVE));
    }

    /**
     * The Algolia hit this record was loaded from, when it was returned by
     * {@see AlgoliaQuerier::fetchResults()}.
     *
     * @return array<string, mixed>|null
     */
    public function getAlgoliaHit(): ?array
    {
        $hit = $this->getAlgoliaHitData()['hit'] ?? null;

        return is_array($hit) ? $hit : null;
    }

    /**
     * The Algolia query ID for the search that returned this record. Only set
     * when searching with `clickAnalytics` enabled.
     */
    public function getAlgoliaQueryID(): ?string
    {
        $queryId = $this->getAlgoliaHitData()['queryID'] ?? null;

        return is_string($queryId) ? $queryId : null;
    }

    /**
     * The 1-based position of this record in the search results, across all
     * pages, as expected by Algolia Insights click events.
     */
    public function getAlgoliaPosition(): ?int
    {
        $position = $this->getAlgoliaHitData()['position'] ?? null;

        return is_int($position) ? $position : null;
    }

    /**
     * Algolia's snippet of an attribute for this search, such as
     * `$AlgoliaSnippet('objectForTemplate')`. The attribute must be listed in
     * `attributesToSnippet`. Content is escaped and only the highlight tags are
     * kept. Falls back to the escaped attribute value when there is no
     * snippet, and null when the record didn't come from a search.
     */
    public function AlgoliaSnippet(string $attribute): ?DBHTMLText
    {
        return $this->renderAlgoliaHitAttribute('_snippetResult', $attribute);
    }

    /**
     * Algolia's highlighted value of an attribute for this search, such as
     * `$AlgoliaHighlight('objectTitle')`. Escaped in the same way as
     * {@see AlgoliaSnippet()}.
     */
    public function AlgoliaHighlight(string $attribute): ?DBHTMLText
    {
        return $this->renderAlgoliaHitAttribute('_highlightResult', $attribute);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAlgoliaHitData(): array
    {
        $data = $this->owner->getDynamicData(AlgoliaQuerier::HIT_DATA_KEY);

        return is_array($data) ? $data : [];
    }

    private function renderAlgoliaHitAttribute(string $resultKey, string $attribute): ?DBHTMLText
    {
        $data = $this->getAlgoliaHitData();
        $hit = $this->getAlgoliaHit();

        if ($hit === null) {
            return null;
        }

        $html = null;

        if (isset($hit[$resultKey][$attribute])) {
            $html = self::formatAlgoliaHighlightResult(
                $hit[$resultKey][$attribute],
                (string) ($data['highlightPreTag'] ?? AlgoliaQuerier::DEFAULT_HIGHLIGHT_PRE_TAG),
                (string) ($data['highlightPostTag'] ?? AlgoliaQuerier::DEFAULT_HIGHLIGHT_POST_TAG)
            );
        }

        if ($html === null && isset($hit[$attribute]) && is_scalar($hit[$attribute])) {
            $html = Convert::raw2xml((string) $hit[$attribute]);
        }

        if ($html === null) {
            return null;
        }

        /** @var DBHTMLText $field */
        $field = DBField::create_field('HTMLFragment', $html);

        return $field;
    }

    /**
     * Escape a `_snippetResult` / `_highlightResult` entry, keeping only the
     * highlight tags the search asked for. Algolia doesn't escape the
     * attribute text, so outputting the value as-is would render any markup
     * in the indexed content.
     */
    private static function formatAlgoliaHighlightResult(mixed $result, string $preTag, string $postTag): ?string
    {
        if (!is_array($result)) {
            return null;
        }

        if (array_key_exists('value', $result)) {
            if (!is_scalar($result['value'])) {
                return null;
            }

            return str_replace(
                [Convert::raw2xml($preTag), Convert::raw2xml($postTag)],
                [$preTag, $postTag],
                Convert::raw2xml((string) $result['value'])
            );
        }

        // Array attributes return a list of results
        if (array_is_list($result)) {
            $parts = [];

            foreach ($result as $item) {
                $part = self::formatAlgoliaHighlightResult($item, $preTag, $postTag);

                if ($part !== null && $part !== '') {
                    $parts[] = $part;
                }
            }

            return $parts ? implode(', ', $parts) : null;
        }

        return null;
    }

    /**
     * When publishing the page, push this data to Algolia Indexer. The data
     * which is sent to Algolia is the rendered template from the front end.
     */
    public function onAfterPublish(): void
    {
        if (self::shouldBlockIndexingForAlgolia($this->owner)) {
            $this->removeFromAlgolia();
        } else {
            // check to see if the classname changed, if it has then it might
            // need to be removed from other indexes before being re-added
            if ($this->owner->isChanged('ClassName')) {
                $this->removeFromAlgolia();
            }

            $this->indexInAlgolia();
        }
    }

    public function markAsRemovedFromAlgoliaIndex(): DataObject
    {
        $this->touchAlgoliaIndexedDate(true);

        return $this->owner;
    }

    /**
     * Update the AlgoliaIndexed date for this object.
     */
    public function touchAlgoliaIndexedDate(bool $isDeleted = false): DataObject
    {
        $conn = DB::get_conn();
        $newValue = $isDeleted || $conn === null ? 'null' : $conn->now();

        $this->updateAlgoliaFields([
            'AlgoliaIndexed' => $newValue,
            'AlgoliaUUID' => "'" . $this->owner->AlgoliaUUID . "'",
        ]);

        return $this->owner;
    }

    /**
     * Update search metadata without triggering draft state etc
     *
     * @param array<string, string> $fields
     */
    private function updateAlgoliaFields(array $fields): void
    {
        $schema = DataObject::getSchema();
        $table = $schema->tableForField($this->owner->ClassName, 'AlgoliaIndexed');

        if ($table && count($fields)) {
            $sets = [];

            foreach ($fields as $field => $value) {
                $sets[] = "$field = $value";
            }

            $set = implode(', ', $sets);
            $query = sprintf('UPDATE %s SET %s WHERE ID = %s', $table, $set, $this->owner->ID);

            DB::query($query);

            if ($this->owner->hasExtension(Versioned::class) && $this->owner->hasStages()) {
                DB::query(
                    sprintf(
                        'UPDATE %s_Live SET %s WHERE ID = %s',
                        $table,
                        $set,
                        $this->owner->ID
                    )
                );
            }
        }
    }

    /**
     * Index this record into Algolia or queue if configured to do so
     *
     * @return bool
     */
    public function indexInAlgolia(): bool
    {
        if ($this->indexEnabled() && self::shouldBlockIndexingForAlgolia($this->owner)) {
            return false;
        }

        if ($this->config()->get('use_queued_indexing')) {
            $indexJob = new AlgoliaIndexItemJob($this->owner->ClassName, $this->owner->ID);
            QueuedJobService::singleton()->queueJob($indexJob);

            return true;
        } else {
            return $this->doImmediateIndexInAlgolia();
        }
    }

    /**
     * Index this record into Algolia
     *
     * @return bool
     */
    public function doImmediateIndexInAlgolia(): bool
    {
        if ($this->indexEnabled() && self::shouldBlockIndexingForAlgolia($this->owner)) {
            return false;
        }


        $schema = DataObject::getSchema();
        $table = $schema->tableForField($this->owner->ClassName, 'AlgoliaError');
        $indexer = Injector::inst()->get(AlgoliaIndexer::class);

        try {
            if ($indexer->indexItem($this->owner)) {
                $this->touchAlgoliaIndexedDate();

                DB::query(
                    sprintf(
                        'UPDATE %s SET AlgoliaError = \'\' WHERE ID = %s',
                        $table,
                        $this->owner->ID
                    )
                );

                return true;
            } else {
                return false;
            }
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error($e);

            DB::query(
                sprintf(
                    'UPDATE %s SET AlgoliaError = \'%s\' WHERE ID = %s',
                    $table,
                    Convert::raw2sql($e->getMessage()),
                    $this->owner->ID
                )
            );

            $this->owner->AlgoliaError = $e->getMessage();
        }

        return false;
    }

    /**
     * When unpublishing this item, remove from Algolia
     */
    public function onAfterUnpublish(): void
    {
        if ($this->indexEnabled()) {
            $this->removeFromAlgolia();
        }
    }

    /**
     * Remove this item from Algolia
     *
     * @return boolean
     */
    public function removeFromAlgolia(): bool
    {
        if (!$this->owner->AlgoliaUUID) {
            // Not in the index, so skipping
            return false;
        }

        $indexer = Injector::inst()->get(AlgoliaIndexer::class);

        if ($this->config()->get('use_queued_indexing')) {
            $indexDeleteJob = new AlgoliaDeleteItemJob($this->owner->getClassName(), $this->owner->AlgoliaUUID);
            QueuedJobService::singleton()->queueJob($indexDeleteJob);

            $this->markAsRemovedFromAlgoliaIndex();
        } else {
            try {
                $indexer->deleteItem($this->owner->getClassName(), $this->owner->AlgoliaUUID);

                $this->markAsRemovedFromAlgoliaIndex();
            } catch (Throwable $e) {
                Injector::inst()->get(LoggerInterface::class)->error($e);

                return false;
            }
        }
        return true;
    }

    public function onBeforeWrite(): void
    {
        if (!$this->owner->AlgoliaUUID) {
            $this->assignAlgoliaUUID(false);
        }
    }

    public function assignAlgoliaUUID(bool $writeImmediately = true): void
    {
        $uuid = Uuid::uuid4();
        $value = $uuid->toString();

        $this->owner->AlgoliaUUID = $value;

        if ($writeImmediately) {
            $this->updateAlgoliaFields(['AlgoliaUUID' => "'$value'"]);
        }
    }

    /**
     * Before deleting this record ensure that it is removed from Algolia.
     */
    public function onBeforeDelete(): void
    {
        if ($this->indexEnabled()) {
            $this->removeFromAlgolia();
        }
    }

    /**
     * Ensure each record has unique UUID
     */
    public function onBeforeDuplicate(): void
    {
        $this->assignAlgoliaUUID(false);
        $this->owner->AlgoliaIndexed = null;
        $this->owner->AlgoliaError = null;
    }

    /**
     * @return array<string, \Algolia\AlgoliaSearch\SearchIndex>
     */
    public function getAlgoliaIndexes(): array
    {
        $indexer = Injector::inst()->get(AlgoliaIndexer::class);

        return $indexer->getService()->initIndexes($this->owner);
    }

    /**
     * True when aggregated extension hooks for {@see canIndexInAlgolia()} veto indexing for this owner.
     */
    public static function shouldBlockIndexingForAlgolia(DataObject $owner): bool
    {
        $flags = $owner->invokeWithExtensions('canIndexInAlgolia');

        if ($flags === []) {
            return false;
        }

        return min($flags) === false;
    }

    /**
     * Runs {@see assignAlgoliaUUID()} with a correctly scoped extension instance (for code paths where the
     * owner is typed as generic {@see DataObject}).
     */
    public static function runAssignAlgoliaUuid(DataObject $owner, bool $writeImmediately = true): void
    {
        $extension = Injector::inst()->create(static::class);
        $extension->withOwner($owner, static function () use ($extension, $writeImmediately): void {
            $extension->assignAlgoliaUUID($writeImmediately);
        });
    }

    /**
     * Runs {@see doImmediateIndexInAlgolia()} with a correctly scoped extension instance.
     */
    public static function runDoImmediateIndexInAlgolia(DataObject $owner): bool
    {
        $extension = Injector::inst()->create(static::class);

        return $extension->withOwner($owner, static fn (): bool => $extension->doImmediateIndexInAlgolia());
    }

    /**
     * Runs {@see removeFromAlgolia()} with a correctly scoped extension instance.
     */
    public static function runRemoveFromAlgolia(DataObject $owner): bool
    {
        $extension = Injector::inst()->create(static::class);

        return $extension->withOwner($owner, static fn (): bool => $extension->removeFromAlgolia());
    }

    public static function runTouchAlgoliaIndexedDate(DataObject $owner): void
    {
        $extension = Injector::inst()->create(static::class);
        $extension->withOwner($owner, static function () use ($extension): void {
            $extension->touchAlgoliaIndexedDate();
        });
    }
}
