<?php

namespace Wilr\SilverStripe\Algolia\Service;

use DOMNode;
use DOMXPath;
use Masterminds\HTML5;
use Psr\Log\LoggerInterface;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\ORM\DataObject;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use SilverStripe\View\SSViewer;
use Throwable;

/**
 * Fetches the main content off the page to index. This handles more complex
 * templates. Main content should be low-weighted as depending on your
 * front-end the <main> element may contain other information which should
 * not be indexed.
 *
 * Pages are rendered outside of the normal request lifecycle, so
 * controller init() logic (such as theme selection) does not run. Extensions
 * can restore that context with the following hooks:
 *
 * - onBeforeCrawl(): called before the page is rendered
 * - updateCrawlThemes(array &$themes): adjust the themes used to render
 * - onAfterCrawl(): called after rendering, even when rendering failed
 */
class AlgoliaPageCrawler
{
    use Configurable;
    use Extensible;

    /**
     * DOM elements that should create a separator after their content
     * to avoid words being concatenated when HTML is minified.
     */
    private const CONTENT_SEPARATOR_TAGS = [
        'address',
        'article',
        'aside',
        'blockquote',
        'br',
        'dd',
        'div',
        'dl',
        'dt',
        'fieldset',
        'figcaption',
        'figure',
        'footer',
        'form',
        'h1',
        'h2',
        'h3',
        'h4',
        'h5',
        'h6',
        'header',
        'hr',
        'li',
        'main',
        'nav',
        'ol',
        'p',
        'pre',
        'section',
        'table',
        'tbody',
        'td',
        'tfoot',
        'th',
        'thead',
        'tr',
        'ul'
    ];

    private ?DataObject $item = null;


    /**
     * @config
     */
    private static int $content_cutoff_bytes = 100000;

    /**
     * Defines the xpath selector for the first element of content
     * that should be indexed. If blank, defaults to the `main` element
     *
     * @config
     */
    private static string $content_xpath_selector = '';

    /**
     * @config
     */
    private static string $content_element_tag = 'main';


    public function __construct(?DataObject $item = null)
    {
        $this->item = $item;
    }

    public function getMainContent(): string
    {
        if (!$this->item instanceof SiteTree) {
            return '';
        }

        $selector = $this->config()->get('content_xpath_selector');
        $useXpath = true;

        if (!$selector) {
            $useXpath = false;
            $selector = $this->config()->get('content_element_tag');
        }

        $originalStage = Versioned::get_stage();
        //Always set to live to ensure we don't pick up draft content in our render eg. draft elemental blocks
        Versioned::set_stage(Versioned::LIVE);

        Config::nest();
        $oldThemes = SSViewer::get_themes();
        Requirements::clear();

        $pushedController = null;
        $output = '';

        try {
            $this->extend('onBeforeCrawl');

            // Enable frontend themes in order to correctly render the elements as
            // they would be for the frontend
            $themes = SSViewer::config()->get('themes');
            $this->extend('updateCrawlThemes', $themes);
            SSViewer::set_themes($themes);

            $controller = ModelAsController::controller_for($this->item);
            $current = Controller::curr();

            if ($current) {
                $controller->setRequest($current->getRequest());
            } else {
                $request = new HTTPRequest('GET', $this->item->Link());
                $request->setSession(new Session([]));

                $controller->setRequest($request);
                $controller->pushCurrent();
                $pushedController = $controller;
            }

            $renderedContent = $controller->render();

            $pageText = '';

            if ($renderedContent->exists()) {
                libxml_use_internal_errors(true);
                $html5 = new HTML5();

                $dom = $html5->loadHTML($renderedContent->forTemplate());

                if ($useXpath) {
                    $xpath = new DOMXPath($dom);
                    $nodes = $xpath->query((string) $selector);
                } else {
                    $nodes = $dom->getElementsByTagName((string) $selector);
                }

                if (isset($nodes[0])) {
                    $pageText = $this->processMainContent($this->extractNodeText($nodes[0]));
                }
            }

            $output = $pageText;
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error($e);
        } finally {
            // Don't leave the crawled page's controller as the current
            // controller, otherwise subsequent crawls reuse its request.
            if ($pushedController && Controller::curr() === $pushedController) {
                $pushedController->popCurrent();
            }

            try {
                $this->extend('onAfterCrawl');
            } finally {
                SSViewer::set_themes($oldThemes);
                Requirements::restore();
                Config::unnest();

                if ($originalStage) {
                    Versioned::set_stage($originalStage);
                }
            }
        }

        if ($this->config()->get('content_cutoff_bytes')) {
            $output = mb_strcut($output, 0, $this->config()->get('content_cutoff_bytes') - 1);
        }

        return $output;
    }

    public function getItem(): ?DataObject
    {
        return $this->item;
    }

    /**
     * Process page DOM content
     *
     * @param string $content DOM node content
     */
    private function processMainContent($content): string
    {
        // Clean up the DOM content
        $collapsed = preg_replace('/\s+/', ' ', $content);
        $content = trim(is_string($collapsed) ? $collapsed : $content);

        // set cutoff to allow room for other fields
        $cutoffCfg = $this->config()->get('content_cutoff_bytes');
        $contentCutoffThreshold = max(21000, (int) $cutoffCfg - 20000);
        if (strlen($content) >= $contentCutoffThreshold) {
            $content = mb_strcut($content, 0, $contentCutoffThreshold);
        }

        return $content;
    }

    private function extractNodeText(DOMNode $node): string
    {
        if ($this->shouldSkipNode($node)) {
            return '';
        }

        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return $node->nodeValue ?? '';
        }

        if (!$node->hasChildNodes()) {
            return '';
        }

        $output = '';

        foreach ($node->childNodes as $childNode) {
            $output .= $this->extractNodeText($childNode);

            if ($childNode->nodeType === XML_ELEMENT_NODE && $this->needsSeparator($childNode)) {
                $output .= ' ';
            }
        }

        return $output;
    }

    private function shouldSkipNode(DOMNode $node): bool
    {
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return false;
        }

        return in_array(strtolower($node->nodeName), ['script', 'style', 'template', 'noscript'], true);
    }

    private function needsSeparator(DOMNode $node): bool
    {
        return in_array(strtolower($node->nodeName), self::CONTENT_SEPARATOR_TAGS, true);
    }
}
