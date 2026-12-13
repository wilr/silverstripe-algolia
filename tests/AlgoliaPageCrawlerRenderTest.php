<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\SSViewer;
use Wilr\SilverStripe\Algolia\Service\AlgoliaPageCrawler;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestExtension;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestPage;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestPageController;

class AlgoliaPageCrawlerRenderTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        CrawlerTestPage::class,
    ];

    protected static $required_extensions = [
        AlgoliaPageCrawler::class => [
            CrawlerTestExtension::class,
        ],
    ];

    private TestLogger $logger;

    /**
     * @var array<int, Controller>
     */
    private array $controllerStack = [];

    protected function setUp(): void
    {
        parent::setUp();

        CrawlerTestPageController::reset();
        CrawlerTestExtension::reset();

        $this->logger = new TestLogger();
        Injector::inst()->registerService($this->logger, LoggerInterface::class);

        SSViewer::config()->set('themes', ['frontend-theme', '$default']);
        SSViewer::set_themes(['cms-theme', '$default']);
    }

    protected function tearDown(): void
    {
        CrawlerTestPageController::reset();
        CrawlerTestExtension::reset();

        foreach (array_reverse($this->controllerStack) as $controller) {
            $controller->pushCurrent();
        }
        $this->controllerStack = [];

        parent::tearDown();
    }

    public function testRendersWithConfiguredFrontendThemesAndRestoresActiveThemes(): void
    {
        $content = $this->crawl($this->createPublishedPage('Elephants'));

        $this->assertSame('Elephants', $content);
        $this->assertSame(['frontend-theme', '$default'], CrawlerTestPageController::$renders[0]['themes']);
        $this->assertSame(['cms-theme', '$default'], SSViewer::get_themes());
    }

    public function testExtensionHooksRunAroundRenderAndCanChangeThemes(): void
    {
        CrawlerTestExtension::$themes = ['subsite-theme', 'frontend-theme', '$default'];

        $this->crawl($this->createPublishedPage('Giraffes'));

        $this->assertSame(
            ['onBeforeCrawl:Giraffes', 'updateCrawlThemes', 'onAfterCrawl'],
            CrawlerTestExtension::$calls
        );
        $this->assertSame(
            ['subsite-theme', 'frontend-theme', '$default'],
            CrawlerTestPageController::$renders[0]['themes']
        );
        $this->assertSame(['cms-theme', '$default'], SSViewer::get_themes());
    }

    public function testStateIsRestoredAndAfterHookRunsWhenRenderFails(): void
    {
        CrawlerTestPageController::$throwOnRender = true;
        Versioned::set_stage(Versioned::DRAFT);
        $this->emptyControllerStack();

        $content = $this->crawl($this->createPublishedPage('Lions'));

        $this->assertSame('', $content);
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('error', $this->logger->records[0]['level']);
        $this->assertContains('onAfterCrawl', CrawlerTestExtension::$calls);
        $this->assertSame(['cms-theme', '$default'], SSViewer::get_themes());
        $this->assertSame(Versioned::DRAFT, Versioned::get_stage());
        $this->assertNull(Controller::curr());
    }

    public function testCrawlerDoesNotLeaveItsControllerOnTheStack(): void
    {
        // Crawl as a queued job or CLI task would, with no current controller
        $this->emptyControllerStack();

        $first = $this->createPublishedPage('First page');
        $second = $this->createPublishedPage('Second page');

        $this->assertSame('First page', $this->crawl($first));
        $this->assertNull(Controller::curr());

        $this->assertSame('Second page', $this->crawl($second));
        $this->assertNull(Controller::curr());

        // Each page is rendered with its own request, not the previous page's.
        $this->assertTrue(CrawlerTestPageController::$renders[0]['isCurrent']);
        $this->assertTrue(CrawlerTestPageController::$renders[1]['isCurrent']);
        $this->assertStringContainsString('first-page', CrawlerTestPageController::$renders[0]['url']);
        $this->assertStringContainsString('second-page', CrawlerTestPageController::$renders[1]['url']);
    }

    private function emptyControllerStack(): void
    {
        while ($controller = Controller::curr()) {
            $this->controllerStack[] = $controller;
            $controller->popCurrent();
        }
    }

    /**
     * Publishing indexes the page, which crawls it too. Only record the
     * crawls the test makes itself.
     */
    private function forgetPublishSideEffects(): void
    {
        CrawlerTestPageController::$renders = [];
        CrawlerTestExtension::$calls = [];
        $this->logger->records = [];
    }

    private function crawl(CrawlerTestPage $page): string
    {
        return Injector::inst()->create(AlgoliaPageCrawler::class, $page)->getMainContent();
    }

    private function createPublishedPage(string $title): CrawlerTestPage
    {
        $page = CrawlerTestPage::create(['Title' => $title]);
        $page->write();
        $page->publishSingle();

        $this->forgetPublishSideEffects();

        return $page;
    }
}
