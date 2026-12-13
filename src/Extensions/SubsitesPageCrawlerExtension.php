<?php

namespace Wilr\SilverStripe\Algolia\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Subsites\Model\Subsite;
use SilverStripe\Subsites\Service\ThemeResolver;
use SilverStripe\Subsites\State\SubsiteState;
use SilverStripe\View\SSViewer;
use Wilr\SilverStripe\Algolia\Service\AlgoliaPageCrawler;

/**
 * Renders crawled pages in the context of their own subsite.
 *
 * Subsites applies the subsite and its theme during controller init(), which
 * the crawler does not run. Without this, a page from a themed subsite is
 * rendered with the main site's themes and the current (often CMS) subsite
 * state, so subsite-only templates can't be found.
 *
 * @extends Extension<AlgoliaPageCrawler>
 */
class SubsitesPageCrawlerExtension extends Extension
{
    private ?SubsiteState $originalState = null;

    public function onBeforeCrawl(): void
    {
        $subsiteId = $this->getCrawledSubsiteId();

        if ($subsiteId === null) {
            return;
        }

        // Mirror SubsiteState::withState(): work on an isolated copy and put
        // the original back afterwards.
        $this->originalState = SubsiteState::singleton();
        $crawlState = clone $this->originalState;
        $crawlState->setSubsiteId($subsiteId);

        Injector::inst()->registerService($crawlState, SubsiteState::class);
    }

    /**
     * @param array<int|string, string> $themes
     */
    public function updateCrawlThemes(array &$themes): void
    {
        $subsiteId = $this->getCrawledSubsiteId();

        if (!$subsiteId) {
            return;
        }

        $subsite = DataObject::get_by_id(Subsite::class, $subsiteId);

        if (!$subsite instanceof Subsite || !$subsite->Theme) {
            return;
        }

        // ThemeResolver builds on the active themes, so resolve against the
        // frontend themes rather than whatever is active now (e.g. CMS themes).
        $oldThemes = SSViewer::get_themes();
        SSViewer::set_themes($themes);

        try {
            $themes = ThemeResolver::singleton()->getThemeList($subsite);
        } finally {
            SSViewer::set_themes($oldThemes);
        }
    }

    public function onAfterCrawl(): void
    {
        if ($this->originalState === null) {
            return;
        }

        Injector::inst()->registerService($this->originalState, SubsiteState::class);
        $this->originalState = null;
    }

    private function getCrawledSubsiteId(): ?int
    {
        if (!class_exists(Subsite::class)) {
            return null;
        }

        $item = $this->getOwner()->getItem();

        if (!$item || !$item->hasField('SubsiteID')) {
            return null;
        }

        return (int) $item->getField('SubsiteID');
    }
}
