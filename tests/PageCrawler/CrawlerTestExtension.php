<?php

namespace Wilr\SilverStripe\Algolia\Tests\PageCrawler;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use Wilr\SilverStripe\Algolia\Service\AlgoliaPageCrawler;

/**
 * @extends Extension<AlgoliaPageCrawler>
 */
class CrawlerTestExtension extends Extension implements TestOnly
{
    /**
     * @var array<int, string>
     */
    public static array $calls = [];

    /**
     * @var array<int, string>|null
     */
    public static ?array $themes = null;

    public static function reset(): void
    {
        static::$calls = [];
        static::$themes = null;
    }

    public function onBeforeCrawl(): void
    {
        static::$calls[] = 'onBeforeCrawl:' . $this->getOwner()->getItem()?->Title;
    }

    /**
     * @param array<int|string, string> $themes
     */
    public function updateCrawlThemes(array &$themes): void
    {
        static::$calls[] = 'updateCrawlThemes';

        if (static::$themes !== null) {
            $themes = static::$themes;
        }
    }

    public function onAfterCrawl(): void
    {
        static::$calls[] = 'onAfterCrawl';
    }
}
