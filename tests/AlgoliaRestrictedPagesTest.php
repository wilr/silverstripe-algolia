<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\Group;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use Wilr\SilverStripe\Algolia\Extensions\AlgoliaObjectExtension;
use Wilr\SilverStripe\Algolia\Service\AlgoliaIndexer;
use Wilr\SilverStripe\Algolia\Tasks\AlgoliaReindex;
use Wilr\SilverStripe\Algolia\Tests\PageCrawler\CrawlerTestPage;

/**
 * Pages anonymous visitors can't view must not be sent to Algolia, as the
 * search-only API key used by front-end search is public.
 */
class AlgoliaRestrictedPagesTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        CrawlerTestPage::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Versioned::set_stage(Versioned::DRAFT);
    }

    public function testPublicPageIsIndexed(): void
    {
        $page = $this->createPage(InheritedPermissions::ANYONE);

        $this->assertFalse(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testLoggedInUsersPageIsNotIndexed(): void
    {
        $page = $this->createPage(InheritedPermissions::LOGGED_IN_USERS);

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testGroupRestrictedPageIsNotIndexed(): void
    {
        $group = Group::create(['Title' => 'Staff']);
        $group->write();

        $page = $this->createPage(InheritedPermissions::ONLY_THESE_USERS);
        $page->ViewerGroups()->add($group);
        $page->publishSingle();

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testPageInheritingFromRestrictedParentIsNotIndexed(): void
    {
        $parent = $this->createPage(InheritedPermissions::LOGGED_IN_USERS);
        $child = $this->createPage(InheritedPermissions::INHERIT, $parent->ID);

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($child));
    }

    public function testPageInheritingFromPublicParentIsIndexed(): void
    {
        $parent = $this->createPage(InheritedPermissions::ANYONE);
        $child = $this->createPage(InheritedPermissions::INHERIT, $parent->ID);

        $this->assertFalse(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($child));
    }

    public function testTopLevelPageInheritingRestrictedSiteConfigIsNotIndexed(): void
    {
        $config = SiteConfig::current_site_config();
        $config->CanViewType = InheritedPermissions::LOGGED_IN_USERS;
        $config->write();

        $page = $this->createPage(InheritedPermissions::INHERIT);

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testRestrictedPageIsNotIndexedWhenPublishedByAnAdmin(): void
    {
        // Publishing from the CMS runs as a member who can view the page
        $this->logInWithPermission('ADMIN');

        $page = $this->createPage(InheritedPermissions::LOGGED_IN_USERS);

        $this->assertTrue($page->canView());
        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testRestrictedPagesCanBeIndexedWhenEnabled(): void
    {
        Config::modify()->set(AlgoliaObjectExtension::class, 'index_restricted_pages', true);

        $page = $this->createPage(InheritedPermissions::LOGGED_IN_USERS);

        $this->assertFalse(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testHiddenFromSearchStillWinsWhenRestrictedPagesAreEnabled(): void
    {
        Config::modify()->set(AlgoliaObjectExtension::class, 'index_restricted_pages', true);

        $page = $this->createPage(InheritedPermissions::LOGGED_IN_USERS);
        $page->ShowInSearch = false;

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testUnpublishedPageIsNotIndexed(): void
    {
        $page = CrawlerTestPage::create(['Title' => 'Draft', 'CanViewType' => InheritedPermissions::ANYONE]);
        $page->write();

        $this->assertTrue(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testPublishedRestrictionIsUsedRatherThanDraft(): void
    {
        $page = $this->createPage(InheritedPermissions::ANYONE);

        // Restricted in draft only; the public can still see the live page
        $page->CanViewType = InheritedPermissions::LOGGED_IN_USERS;
        $page->write();

        $this->assertFalse(AlgoliaObjectExtension::shouldBlockIndexingForAlgolia($page));
    }

    public function testReindexRemovesChildThatInheritsANewRestriction(): void
    {
        $indexer = new TestAlgoliaIndexer();
        Injector::inst()->registerService($indexer, AlgoliaIndexer::class);

        $parent = $this->createPage(InheritedPermissions::ANYONE);
        $child = $this->createPage(InheritedPermissions::INHERIT, $parent->ID);
        AlgoliaObjectExtension::runTouchAlgoliaIndexedDate($child);

        // Restricting the parent doesn't republish the child
        $parent->CanViewType = InheritedPermissions::LOGGED_IN_USERS;
        $parent->write();
        $parent->publishSingle();

        $this->assertNotContains($child->AlgoliaUUID, $indexer->deletedUuids());

        $child = CrawlerTestPage::get()->byID($child->ID);
        AlgoliaReindex::create()->indexItems('index', CrawlerTestPage::get()->filter('ID', $child->ID), null);

        $this->assertContains($child->AlgoliaUUID, $indexer->deletedUuids());
        $this->assertNull(CrawlerTestPage::get()->byID($child->ID)->AlgoliaIndexed);
    }

    private function createPage(string $canViewType, int $parentId = 0): CrawlerTestPage
    {
        $page = CrawlerTestPage::create([
            'Title' => 'Page ' . $canViewType,
            'CanViewType' => $canViewType,
            'ParentID' => $parentId,
        ]);
        $page->write();
        $page->publishSingle();

        return $page;
    }
}
