<?php

namespace Wilr\SilverStripe\Algolia\Tests\PageCrawler;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

class CrawlerTestPage extends SiteTree implements TestOnly
{
    private static string $table_name = 'AlgoliaCrawlerTestPage';
}
