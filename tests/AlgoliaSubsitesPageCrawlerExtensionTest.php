<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Subsites\Model\Subsite;
use SilverStripe\Subsites\State\SubsiteState;
use SilverStripe\View\SSViewer;
use Wilr\SilverStripe\Algolia\Extensions\SubsitesPageCrawlerExtension;
use Wilr\SilverStripe\Algolia\Service\AlgoliaPageCrawler;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestPage;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestPageController;

/**
 * Only runs when silverstripe/subsites is installed.
 */
class AlgoliaSubsitesPageCrawlerExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        CrawlerTestPage::class,
    ];

    protected static $required_extensions = [
        AlgoliaPageCrawler::class => [
            SubsitesPageCrawlerExtension::class,
        ],
    ];

    private TestLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(Subsite::class)) {
            $this->markTestSkipped('silverstripe/subsites is not installed');
        }


        CrawlerTestPageController::reset();
        CrawlerTestPageController::$onRender = static fn () => [
            'subsiteId' => SubsiteState::singleton()->getSubsiteId(),
        ];

        $this->logger = new TestLogger();
        Injector::inst()->registerService($this->logger, LoggerInterface::class);

        SSViewer::config()->set('themes', ['frontend-theme', '$default']);
        SSViewer::set_themes(['cms-theme', '$default']);
        SubsiteState::singleton()->setSubsiteId(0);
    }

    protected function tearDown(): void
    {
        CrawlerTestPageController::reset();

        parent::tearDown();
    }

    public function testRendersPageWithItsSubsiteStateAndTheme(): void
    {
        $subsite = Subsite::create(['Title' => 'Themed', 'Theme' => 'subsite-theme']);
        $subsite->write();

        $page = $this->createPublishedPage('Themed page', $subsite->ID);

        $content = $this->crawl($page);

        $this->assertSame('Themed page', $content);
        $this->assertSame([], $this->logger->records);
        $this->assertSame($subsite->ID, CrawlerTestPageController::$renders[0]['subsiteId']);
        $this->assertSame(
            ['subsite-theme', 'frontend-theme', '$default'],
            CrawlerTestPageController::$renders[0]['themes']
        );

        // The caller's context is put back afterwards
        $this->assertSame(0, SubsiteState::singleton()->getSubsiteId());
        $this->assertSame(['cms-theme', '$default'], SSViewer::get_themes());
    }

    public function testSubsiteWithoutThemeUsesFrontendThemes(): void
    {
        $subsite = Subsite::create(['Title' => 'Unthemed']);
        $subsite->write();

        $this->crawl($this->createPublishedPage('Unthemed page', $subsite->ID));

        $this->assertSame($subsite->ID, CrawlerTestPageController::$renders[0]['subsiteId']);
        $this->assertSame(['frontend-theme', '$default'], CrawlerTestPageController::$renders[0]['themes']);
        $this->assertSame(0, SubsiteState::singleton()->getSubsiteId());
    }

    public function testMainSitePageIsRenderedAsMainSiteWhenCrawledFromASubsite(): void
    {
        $subsite = Subsite::create(['Title' => 'Themed', 'Theme' => 'subsite-theme']);
        $subsite->write();

        $page = $this->createPublishedPage('Main site page', 0);
        SubsiteState::singleton()->setSubsiteId($subsite->ID);

        $this->crawl($page);

        $this->assertSame(0, CrawlerTestPageController::$renders[0]['subsiteId']);
        $this->assertSame(['frontend-theme', '$default'], CrawlerTestPageController::$renders[0]['themes']);
        $this->assertSame($subsite->ID, SubsiteState::singleton()->getSubsiteId());
    }

    public function testSubsiteStateIsRestoredWhenRenderFails(): void
    {
        $subsite = Subsite::create(['Title' => 'Themed', 'Theme' => 'subsite-theme']);
        $subsite->write();

        CrawlerTestPageController::$throwOnRender = true;

        $this->assertSame('', $this->crawl($this->createPublishedPage('Broken page', $subsite->ID)));
        $this->assertCount(1, $this->logger->records);
        $this->assertSame(0, SubsiteState::singleton()->getSubsiteId());
        $this->assertSame(['cms-theme', '$default'], SSViewer::get_themes());
    }

    /**
     * Publishing indexes the page, which crawls it too. Only record the
     * crawls the test makes itself.
     */
    private function forgetPublishSideEffects(): void
    {
        CrawlerTestPageController::$renders = [];
        $this->logger->records = [];
    }

    private function crawl(CrawlerTestPage $page): string
    {
        return Injector::inst()->create(AlgoliaPageCrawler::class, $page)->getMainContent();
    }

    private function createPublishedPage(string $title, int $subsiteId): CrawlerTestPage
    {
        $previous = SubsiteState::singleton()->getSubsiteId();
        SubsiteState::singleton()->setSubsiteId($subsiteId);

        try {
            $page = CrawlerTestPage::create(['Title' => $title, 'SubsiteID' => $subsiteId]);
            $page->write();
            $page->publishSingle();
        } finally {
            SubsiteState::singleton()->setSubsiteId($previous);
        }

        $this->forgetPublishSideEffects();

        return $page;
    }
}
