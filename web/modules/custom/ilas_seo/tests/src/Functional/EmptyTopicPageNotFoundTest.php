<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_seo\Functional;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\filter\Entity\FilterFormat;
use Drupal\media\Entity\Media;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * A /forms/{topic} or /guides/{topic} page with nothing to list is a 404.
 *
 * Both views take the topic name from the URL with no validation, so any
 * string used to return a 200 page saying "No forms found in this category".
 * The views under test are the exported production ones, read from the
 * repository's config directory, so a change to either view's path, display
 * id or contextual filter is exercised here.
 *
 * @see ilas_seo_views_post_execute()
 */
#[Group('ilas_seo')]
final class EmptyTopicPageNotFoundTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    // See CanonicalHostRewriteTest for why this must come first.
    'ilas_site_assistant_action_compat',
    'eca',
    'system',
    'user',
    'field',
    'filter',
    'text',
    'file',
    'image',
    'options',
    'taxonomy',
    'media',
    'views',
    'node',
    'metatag',
    'ilas_seo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The views' empty text uses this format.
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    // Creates the file source field, field_media_document, as production has.
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);

    $this->importFromRepositoryConfig('field_storage_config', 'field.storage.media.field_document_topics');
    $this->importFromRepositoryConfig('field_config', 'field.field.media.document.field_document_topics');
    $this->importFromRepositoryConfig('field_storage_config', 'field.storage.media.field_document_type');
    $this->importFromRepositoryConfig('field_config', 'field.field.media.document.field_document_type');
    $this->importFromRepositoryConfig('view', 'views.view.forms');
    $this->importFromRepositoryConfig('view', 'views.view.guides');
    $this->container->get('router.builder')->rebuild();

    $custody = $this->createTopic('Custody');
    $power = $this->createTopic('Power of Attorney');
    $estates = $this->createTopic('Small Estates');

    $this->createDocument('Custody petition', 'form', $custody);
    $this->createDocument('Custody basics', 'guide', $custody);
    $this->createDocument('Power of attorney form', 'form', $power);
    // A real topic that has a form but no guide.
    $this->createDocument('Small estate affidavit', 'form', $estates);

    $this->drupalLogin($this->drupalCreateUser(['access content', 'view media']));
  }

  /**
   * Topics with documents still list them.
   */
  public function testTopicWithDocumentsIsListed(): void {
    $this->visitRaw('/forms/custody');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Custody petition');
    $this->assertSession()->pageTextNotContains('Custody basics');

    $this->visitRaw('/guides/custody');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Custody basics');

    // Dashes in the URL stand for spaces in the topic name.
    $this->visitRaw('/forms/power-of-attorney');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Power of attorney form');

    // A tracking parameter does not change the outcome.
    $this->visitRaw('/forms/custody?gclid=abc123');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Custody petition');
  }

  /**
   * The "all" wildcard keeps listing every document of that type.
   */
  public function testAllWildcardIsUnaffected(): void {
    $this->visitRaw('/forms/all');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Custody petition');
    $this->assertSession()->pageTextContains('Small estate affidavit');
  }

  /**
   * A topic that does not exist is a 404, not an empty listing.
   */
  public function testUnknownTopicIsNotFound(): void {
    foreach (['/forms/made-up-topic-123', '/guides/made-up-topic-123'] as $path) {
      $this->visitRaw($path);
      $this->assertSession()->statusCodeEquals(404);
      $this->assertSession()->pageTextNotContains('found in this category');
    }
  }

  /**
   * A real topic name followed by a period is a 404.
   *
   * The shape of the two ad destination URLs that prompted this.
   */
  public function testTopicWithTrailingPeriodIsNotFound(): void {
    $this->visitRaw('/forms/custody.');
    $this->assertSession()->statusCodeEquals(404);
    $this->assertSession()->pageTextNotContains('Custody petition');
  }

  /**
   * A real topic with no documents of that type is a 404 for that type only.
   */
  public function testRealTopicWithNothingToListIsNotFound(): void {
    $this->visitRaw('/guides/small-estates');
    $this->assertSession()->statusCodeEquals(404);

    $this->visitRaw('/forms/small-estates');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Small estate affidavit');
  }

  /**
   * A page number past the end of a topic is a 404.
   */
  public function testPageBeyondTheLastIsNotFound(): void {
    $this->visitRaw('/forms/custody?page=99');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Creates a config entity from a file in the repository's config directory.
   */
  private function importFromRepositoryConfig(string $entity_type_id, string $name): void {
    $data = (new FileStorage(DRUPAL_ROOT . '/../config'))->read($name);
    $this->assertIsArray($data, "config/$name.yml is missing or unreadable.");
    unset($data['uuid'], $data['_core']);
    // The file holds the stored form of the entity (list field allowed values
    // differ from their runtime form), so it is loaded as a storage record.
    $storage = $this->container->get('entity_type.manager')->getStorage($entity_type_id);
    $this->assertInstanceOf(ConfigEntityStorageInterface::class, $storage);
    $storage->createFromStorageRecord($data)->save();
  }

  /**
   * Creates a term in the topics vocabulary.
   */
  private function createTopic(string $name): Term {
    $term = Term::create(['vid' => 'topics', 'name' => $name]);
    $term->save();
    return $term;
  }

  /**
   * Creates a published document of the given type under one topic.
   */
  private function createDocument(string $name, string $type, Term $topic): void {
    Media::create([
      'bundle' => 'document',
      'name' => $name,
      'status' => 1,
      'field_document_type' => $type,
      'field_document_topics' => [['target_id' => $topic->id()]],
    ])->save();
  }

  /**
   * Visits a raw path without letting the test framework re-encode it.
   */
  private function visitRaw(string $path): void {
    $this->getSession()->visit(rtrim($this->baseUrl, '/') . $path);
  }

}
