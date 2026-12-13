<?php

namespace Wilr\SilverStripe\Algolia\Tests\PageCrawler;

use RuntimeException;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\Control\Controller;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\View\SSViewer;

/**
 * Records the environment the crawler renders in, rather than rendering a
 * real template, so tests don't depend on any theme being present.
 */
class CrawlerTestPageController extends ContentController implements TestOnly
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public static array $renders = [];

    /**
     * @var callable|null
     */
    public static $onRender = null;

    public static bool $throwOnRender = false;

    public static function reset(): void
    {
        static::$renders = [];
        static::$onRender = null;
        static::$throwOnRender = false;
    }

    public function render($params = null): DBHTMLText
    {
        $render = [
            'themes' => SSViewer::get_themes(),
            'url' => $this->getRequest()->getURL(),
            'isCurrent' => Controller::curr() === $this,
        ];

        if (static::$onRender) {
            $render += (static::$onRender)();
        }

        static::$renders[] = $render;

        if (static::$throwOnRender) {
            throw new RuntimeException('Render failed');
        }

        return DBField::create_field('HTMLText', '<main><p>' . $this->data()->Title . '</p></main>');
    }
}
