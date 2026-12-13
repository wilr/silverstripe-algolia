<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use SilverStripe\Dev\TestOnly;
use Wilr\SilverStripe\Algolia\Service\AlgoliaIndexer;

/**
 * Records deleteItem() calls rather than calling Algolia.
 */
class TestAlgoliaIndexer extends AlgoliaIndexer implements TestOnly
{
    /**
     * @var array<int, array{class: string, uuid: string}>
     */
    public array $deleted = [];

    public function deleteItem(string $itemClass, string $itemUUID): bool
    {
        $this->deleted[] = ['class' => $itemClass, 'uuid' => $itemUUID];

        return true;
    }

    /**
     * @return array<int, string>
     */
    public function deletedUuids(): array
    {
        return array_column($this->deleted, 'uuid');
    }
}
