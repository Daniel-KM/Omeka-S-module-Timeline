<?php declare(strict_types=1);

namespace Timeline;

use Common\Stdlib\PsrMessage;
use Omeka\Stdlib\Message;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\View\Helper\Url $url
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Laminas\I18n\View\Helper\Translate $translate
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Laminas\Mvc\I18n\Translator $translator
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Settings\SiteSettings $siteSettings
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$siteSettings = $services->get('Omeka\Settings\Site');
$entityManager = $services->get('Omeka\EntityManager');

$localConfig = require dirname(__DIR__, 2) . '/config/module.config.php';

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

$hasError = false;

if (PHP_VERSION_ID < 80100) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s requires PHP %2$s or later.'), // @translate
        'Timeline', '8.1'
    );
    $messenger->addError($message);
    $hasError = true;
}

if ($hasError) {
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare($oldVersion, '3.4.6', '<')) {
    // Replace item pool by a search query.
    $sql = <<<'SQL'
        SELECT id, data
        FROM site_page_block
        WHERE layout = 'timeline';
        SQL;
    $timelines = $connection->executeQuery($sql)->fetchAllKeyValue();
    foreach ($timelines as $id => $data) {
        $data = json_decode($data, true);
        $data['args']['query'] = empty($data['item_pool']) ? [] : $data['item_pool'];
        unset($data['item_pool']);
        if (empty($data['args']['query'])) {
            $data['args']['query'] = ['item_date_id' => '7'];
        } elseif (is_string($data['args']['query'])) {
            $query = [];
            parse_str($data['args']['query'], $query);
            $data['args']['query'] = $query;
        }
        $data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $data = $connection->quote($data);
        $sql = <<<SQL
            UPDATE site_page_block
            SET data = $data
            WHERE id = $id;
            SQL;
        $connection->executeStatement($sql);
    }
}

if (version_compare($oldVersion, '3.4.7', '<')) {
    $timelineLibrary = $settings->get('timeline_library', $localConfig['timeline']['block_settings']['timeline']['library']);
    $internalAssets = $settings->get('timeline_internal_assets', true);
    if ($timelineLibrary === 'simile' && !$internalAssets) {
        $timelineLibrary = 'simile_online';
    }
    $settings->delete('timeline_library');
    $settings->delete('timeline_internal_assets');
    $settings->delete('timeline_defaults');

    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    /** @var \Omeka\Entity\SitePageBlock[] $blocks */
    $blocks = $repository->findBy(['layout' => 'timeline']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        if (empty($data['args']['query'])) {
            $data['args']['query'] = ['item_date_id' => '7'];
        } elseif (is_string($data['args']['query'])) {
            parse_str($data['args']['query'], $query);
            $data['args']['query'] = $query;
        }
        $data['args']['library'] = $timelineLibrary;
        $data['args']['item_date_id'] = empty($data['args']['item_date_id'])
            ? (empty($data['item_date_id']) ? '7' : $data['item_date_id'])
            : $data['args']['item_date_id'];
        $block->setData($data['args']);
        $entityManager->persist($block);
    }
    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.13.3', '<')) {
    $message = new Message(
        'The json is now built dynamically from the url /api/timeline.' // @translate
    );
    $messenger->addWarning($message);
}

// The version was not set in v3.4.19.
if (version_compare($oldVersion, '3.4.20', '<')) {
    // Fix a possible issue in upgrade 3.4.7.
    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    /** @var \Omeka\Entity\SitePageBlock[] $blocks */
    $blocks = $repository->findBy(['layout' => 'timeline']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        if (empty($data['query'])) {
            $data['query'] = [];
        } elseif (is_string($data['query'])) {
            $query = [];
            parse_str($data['query'], $query);
            $data['query'] = $query;
        }
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.20', '<')) {
    /** @see /BlockPlus/data/scripts/upgrade.php */

    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);

    /**
     * Replace filled setttings "heading" by a specific block "Heading" or "Html".
     */

    $hasBlockPlus = class_exists('BlockPlus\Module', false);
    $viewHelpers = $services->get('ViewHelperManager');
    $escape = $viewHelpers->get('escapeHtml');

    $blockTemplates = [
        'timeline' => 'common/block-layout/timeline',
        'timelineExhibit' => 'common/block-layout/timeline-exhibit',
    ];
    $blockTemplatesHeading = $blockTemplates;

    $pagesWithHeading = [];
    $processedBlocksId = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        $position = 0;
        foreach ($page->getBlocks() as $block) {
            $block->setPosition(++$position);
            $layout = $block->getLayout();
            if (!isset($blockTemplatesHeading[$layout])) {
                continue;
            }
            $blockId = $block->getId();
            $data = $block->getData() ?: [];
            $heading = $data['heading'] ?? '';
            if (strlen($heading) && !isset($processedBlocksId[$blockId])) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setLayout($hasBlockPlus ? 'heading' : 'html');
                $b->setPage($page);
                $b->setPosition(++$position);
                $b->setData($hasBlockPlus
                    ? ['text' => $heading, 'level' => 2]
                    : ['html' => '<h2>' . $escape($heading) . '</h2>']
                );
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesWithHeading[$siteSlug][$pageSlug] = $pageSlug;
                $processedBlocksId[$blockId] = $blockId;
            }
            unset($data['heading']);
            $block->setData($data);
        }
    }

    // Do a clear to fix issues with new blocks created during migration.
    $entityManager->flush();
    $entityManager->clear();

    if (!empty($pagesWithHeading)) {
        $pagesWithHeading = array_map('array_values', $pagesWithHeading);
        $message = new Message(
            'The setting "heading" was removed from blocks. A new block "Heading" (module BlockPlus) or "Html" was prepended to all blocks that had a filled heading. You may check pages for styles: %s', // @translate
            json_encode($pagesWithHeading, 448)
        );
        $messenger->addWarning($message);
        $logger->warn((string) $message);
    }

    /**
     * Replace filled settings "template" by the new layout data for timeline.
     */

    $blockTemplatesRenamed = [
        'simile_online' => 'timeline-simile-online', // @translate
        'knightlab' => 'timeline-knightlab', // @translate
    ];

    foreach ($blocksRepository->findBy(['layout' => 'timeline']) as $block) {
        $data = $block->getData();
        $library = $data['library'] ?? null;
        if (isset($blockTemplatesRenamed[$library])) {
            $layoutData = $block->getLayoutData();
            $layoutData['template_name'] = $blockTemplatesRenamed[$library];
            $block->setLayoutData($layoutData);
        }
        unset($data['library']);
        $block->setData($data);
    }

    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.21', '<')) {
    $message = new Message(
        'It is now possible to add groups, eras and extra-markers, for example historical events, in timelines.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new Message(
        'The timeline for Knightlab has been updated to avoid a js transformation. Check if you used the output of the api directly.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.22', '<')) {
    /** @see \Common\ManageModuleAndResources::checkStringsInFiles() */
    $checkStringsInFiles = function ($stringsOrRegex, string $globPath = '', bool $invert = false): ?array {
        if (!$stringsOrRegex) {
            return [];
        }

        // Forbid fake paths.
        if (strpos($globPath, '..') !== false || strpos($globPath, './') !== false) {
            return null;
        }

        $start = mb_strlen(OMEKA_PATH . '/');
        if (mb_substr($globPath, 0, 1) === '/') {
            if (strpos($globPath, $start) !== 0) {
                return null;
            }
        } else {
            $globPath = OMEKA_PATH . '/' . $globPath;
        }

        $result = [];

        $isStrings = is_array($stringsOrRegex);

        $paths = glob($globPath, GLOB_BRACE);
        foreach ($paths as $filepath) {
            if (!is_file($filepath) || !is_readable($filepath) || !filesize($filepath)) {
                continue;
            }
            $phtml = file_get_contents($filepath);
            if ($isStrings) {
                foreach ($stringsOrRegex as $check) {
                    $pos = mb_strpos($phtml, $check);
                    if ((!$invert && $pos) || ($invert && !$pos)) {
                        $result[] = mb_substr($filepath, $start);
                    }
                }
            } else {
                $has = preg_match($stringsOrRegex, $phtml);
                if ((!$invert && $has) || ($invert && !$has)) {
                    $result[] = mb_substr($filepath, $start);
                }
            }
        }

        return $result;
    };

    $checks = [
        "('timeline-block'",
        '("timeline-block"',
    ];
    $result = $checkStringsInFiles($checks, 'themes/*/view/{,*/,*/*/,*/*/*/,*/*/*/*/}*.phtml');
    if ($result) {
        $message = new Message(
            'The deprecated route "timeline-block" (for url "/timeline/:block-id/events.json") was replaced by "api/timeline". Check your old themes if you used it. Matching templates: %s', // @translate
            json_encode($result, 448)
        );
        $logger->err($message);
        $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
    } else {
        $message = new Message(
            'The deprecated route "timeline-block" (for url "/timeline/:block-id/events.json") was replaced by "api/timeline". Check your old themes if you used it.' // @translate
        );
        $messenger->addWarning($message);
    }

    $message = new Message(
        'It is now possible to add a timeline to an item set as a resource page block.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.23', '<')) {
    $message = new PsrMessage(
        'It is now possible to fill slides for timeline exhibit with a spreadsheet (csv, tsv) formatted according to {link}Knightslab{link_end}.', // @translate
        ['link' => '<a href="https://timeline.knightlab.com/docs/using-spreadsheets.html" target="_blank" rel="noopener">', 'link_end' => '</a>']
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.25', '<')) {
    /**
     * Update config of exhibits (remove content and background).
     */

    /** @see \Omeka\Db\Migrations\MigrateBlockLayoutData */
    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);

    $pagesUpdated = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        foreach ($page->getBlocks() as $block) {
            $layout = $block->getLayout();
            if ($layout !== 'timelineExhibit') {
                continue;
            }
            $blockId = $block->getId();
            $data = $block->getData() ?: [];
            $content = $data['content'] ?? null;
            $background = $data['background'] ?? null;
            $data['resource'] ??= null;
            $data['asset'] ??= null;
            $data['external'] ??= null;
            $data['background_resource'] ??= null;
            $data['background_asset'] ??= null;
            $data['background_external'] ??= null;
            $data['background_color'] ??= null;
            if ($content) {
                if (substr($content, 0,6) === 'asset/' && empty($data['asset'])) {
                    $data['asset'] = substr($content, 6);
                } elseif (empty($data['external'])) {
                    $data['external'] = $content;
                }
            }
            if ($background) {
                if (is_numeric($background) && empty($data['background_resource'])) {
                    $data['background_resource'] = $background;
                } elseif (substr($background, 0,6) === 'asset/' && empty($data['background_asset'])) {
                    $data['background_asset'] = substr($background, 6);
                } elseif (filter_var($background, FILTER_VALIDATE_URL)) {
                    $data['background_external'] = $background;
                } elseif (empty($data['background_color'])) {
                    $data['background_color'] = $background;
                }
            }
            unset($data['content']);
            unset($data['background']);
            $block->setData($data);
            $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
        }
    }

    // Do a clear to fix issues with new blocks created during migration.
    $entityManager->flush();
    $entityManager->clear();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The settings for exhibits were improved. You may check pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    $message = new PsrMessage(
        'It is now possible to fill a resource, asset or external url as main content or background for timeline exhibit.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'Furthermore, the file can be a native standard spreadsheet file (ods, OpenDocument Spreadsheet), avoiding issues with encoding and end of lines and allowing cells with multilines.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.28', '<')) {
    $message = new PsrMessage(
        'It is now possible to define a configuration for resource block in main settings.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.30', '<')) {
    $message = new PsrMessage(
        'It is now possible to use value annotations as date source for timeline and timeline exhibit blocks.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The module {link}DataTypeEdtf{link_end} (Extended Date/Time Format) is now fully supported: dates, intervals, seasons, centuries (17XX), and decades (192X) are rendered natively without spurious times.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-DataTypeEdtf" target="_blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.32', '<')) {
    $message = new PsrMessage(
        'The values of the timelines are now displayed in the language of the site when the site setting "Filter values based on site locale" is set.' // @translate
    );
    $messenger->addSuccess($message);
}
