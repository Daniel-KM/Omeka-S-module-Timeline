<?php declare(strict_types=1);

namespace TimelineTest\Controller;

use CommonTest\AbstractHttpControllerTestCase;
use TimelineTest\TimelineTestTrait;

/**
 * Tests for the selection of the values according to the language of the site.
 */
class TimelineLanguageTest extends AbstractHttpControllerTestCase
{
    use TimelineTestTrait;

    /**
     * @var int
     */
    protected $siteId;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $site = $this->api()->create('sites', [
            'o:slug' => 'timeline-language-test',
            'o:title' => 'Timeline language test',
            'o:theme' => 'default',
        ])->getContent();
        $this->siteId = $site->id();
        $this->createdResources[] = ['type' => 'sites', 'id' => $this->siteId];
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    public function testFirstValueWithoutFilter(): void
    {
        $this->setSiteLanguage('en', false);
        $item = $this->createMultilingualItem();

        $event = $this->fetchEvent($item->id());

        $this->assertSame('Titre', $event['title']);
        $this->assertSame('Description en français', $event['description']);
    }

    public function testValueInLanguageOfSite(): void
    {
        $this->setSiteLanguage('en', true);
        $item = $this->createMultilingualItem();

        $event = $this->fetchEvent($item->id());

        $this->assertSame('Title', $event['title']);
        $this->assertSame('Description in English', $event['description']);
    }

    public function testShortLanguageMatchesFullLocale(): void
    {
        $this->setSiteLanguage('en_US', true);
        $item = $this->createMultilingualItem();

        $event = $this->fetchEvent($item->id());

        $this->assertSame('Title', $event['title']);
    }

    public function testValueWithoutLanguageIsKept(): void
    {
        $this->setSiteLanguage('de', true);
        $item = $this->createItem([
            'o:site' => [['o:id' => $this->siteId]],
            'dcterms:title' => [
                ['@value' => 'Title', '@language' => 'en'],
                ['@value' => 'Neutral title'],
            ],
            'dcterms:date' => [['@value' => '2001-02-03']],
        ]);

        $event = $this->fetchEvent($item->id());

        $this->assertSame('Neutral title', $event['title']);
    }

    public function testFirstValueWhenNoLanguageMatches(): void
    {
        $this->setSiteLanguage('de', true);
        $item = $this->createMultilingualItem();

        $event = $this->fetchEvent($item->id());

        $this->assertSame('Titre', $event['title']);
        $this->assertSame('Description en français', $event['description']);
    }

    public function testMetadataInLanguageOfSite(): void
    {
        $this->setSiteLanguage('en', true);
        $item = $this->createItem([
            'o:site' => [['o:id' => $this->siteId]],
            'dcterms:title' => [['@value' => 'Title']],
            'dcterms:subject' => [
                ['@value' => 'Sujet', '@language' => 'fr'],
                ['@value' => 'Subject', '@language' => 'en'],
            ],
            'dcterms:date' => [['@value' => '2001-02-03']],
        ]);

        $event = $this->fetchEvent($item->id(), ['item_description' => 'dcterms:subject']);

        $this->assertSame('Subject', $event['description']);
    }

    protected function createMultilingualItem()
    {
        return $this->createItem([
            'o:site' => [['o:id' => $this->siteId]],
            'dcterms:title' => [
                ['@value' => 'Titre', '@language' => 'fr'],
                ['@value' => 'Title', '@language' => 'en'],
            ],
            'dcterms:description' => [
                ['@value' => 'Description en français', '@language' => 'fr'],
                ['@value' => 'Description in English', '@language' => 'en'],
            ],
            'dcterms:date' => [['@value' => '2001-02-03']],
        ]);
    }

    protected function setSiteLanguage(string $locale, bool $filter): void
    {
        $siteSettings = $this->getServiceLocator()->get('Omeka\Settings\Site');
        $siteSettings->setTargetId($this->siteId);
        $siteSettings->set('locale', $locale);
        $siteSettings->set('filter_locale_values', $filter);
    }

    protected function fetchEvent(int $itemId, array $query = []): array
    {
        $this->dispatch('/api/timeline', 'GET', $query + [
            'id' => $itemId,
            'site_id' => $this->siteId,
            'output' => 'simile',
        ]);
        $this->assertResponseStatusCode(200);
        $data = json_decode($this->getResponse()->getBody(), true);
        $this->assertCount(1, $data['events'] ?? []);
        return $data['events'][0];
    }
}
