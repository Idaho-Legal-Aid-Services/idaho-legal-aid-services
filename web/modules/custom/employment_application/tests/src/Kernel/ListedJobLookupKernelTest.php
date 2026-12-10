<?php

declare(strict_types=1);

namespace Drupal\Tests\employment_application\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\employment_application\Controller\EmploymentApplicationController;
use Drupal\employment_application\Service\ApplicationValidator;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * The job lookup only accepts postings that are on the careers page.
 *
 * Removing a posting from the careers page does not delete its paragraph, and
 * the paragraph keeps naming its old category as parent. The lookup used to
 * load the paragraph by UUID from storage, so an old apply link kept working
 * for any removed posting marked "open until filled" (five on live on
 * 2026-12-04; docs/codex_audits/detached_paragraphs_audit.md, surface 4).
 *
 * These tests build a real careers page, remove a posting the way an editor
 * does, and call the controller methods behind
 * /employment-application/jobs/{uuid} and the submit check.
 */
#[Group('employment_application')]
final class ListedJobLookupKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'text',
    'node',
    'entity_reference_revisions',
    'paragraphs',
    'employment_application',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'paragraphs']);

    $this->createContentModel();
    $this->setUpCurrentUser();
  }

  /**
   * A posting that is on the page and open is returned as valid.
   */
  public function testPostingOnThePageIsAccepted(): void {
    $job = $this->createJob('Staff Attorney', ['field_job_open_until_filled' => 1]);
    $this->createCareersPage([$this->createCategory('Attorneys', [$job])]);

    $response = $this->controller()->getJobByUuid($job->uuid());
    $data = Json::decode((string) $response->getContent());

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($data['valid']);
    $this->assertSame($job->id(), $data['job']['id']);
    $this->assertSame('Attorneys', $data['job']['category']);
    $this->assertNotNull($this->validateForSubmit($job->uuid()), 'The submit check accepts a listed posting.');
  }

  /**
   * A posting removed from its category stops being accepted.
   */
  public function testPostingRemovedFromThePageIsNotFound(): void {
    $kept = $this->createJob('Legal Assistant', ['field_job_open_until_filled' => 1]);
    $removed = $this->createJob('Staff Attorney', ['field_job_open_until_filled' => 1]);
    $category = $this->createCategory('Attorneys', [$kept, $removed]);
    $page = $this->createCareersPage([$category]);

    $this->assertSame(200, $this->controller()->getJobByUuid($removed->uuid())->getStatusCode(), 'Accepted while it is listed.');

    $this->removeJobFromCategory($page, $category, $removed);

    // The situation the lookup has to survive: the paragraph still exists,
    // is still "open until filled" and still names its old category.
    $stored = Paragraph::load($removed->id());
    $this->assertNotNull($stored, 'Removing a posting from the page does not delete its paragraph.');
    $this->assertSame((string) $category->id(), (string) $stored->get('parent_id')->value);
    $this->assertSame('1', (string) $stored->get('field_job_open_until_filled')->value);

    $response = $this->controller()->getJobByUuid($removed->uuid());
    $data = Json::decode((string) $response->getContent());

    $this->assertSame(404, $response->getStatusCode());
    $this->assertFalse($data['valid']);
    $this->assertSame('not_found', $data['reason']);
    $this->assertArrayNotHasKey('job_title', $data, 'A removed posting is not described in the answer.');
    $this->assertContains('node_list:employment', $response->getCacheableMetadata()->getCacheTags(), 'Saving the careers page must invalidate the answer.');
    $this->assertNull($this->validateForSubmit($removed->uuid()), 'The submit check rejects a removed posting.');

    $this->assertSame(200, $this->controller()->getJobByUuid($kept->uuid())->getStatusCode(), 'The posting that stayed is unaffected.');
  }

  /**
   * A posting inside a category that was removed from the page is not found.
   */
  public function testPostingInRemovedCategoryIsNotFound(): void {
    $job = $this->createJob('Director of Finance', ['field_job_open_until_filled' => 1]);
    $removed_category = $this->createCategory('Administration', [$job]);
    $kept_category = $this->createCategory('Attorneys', [$this->createJob('Staff Attorney', ['field_job_open_until_filled' => 1])]);
    $page = $this->createCareersPage([$kept_category, $removed_category]);

    $page->set('field_job_listings', [$kept_category]);
    $page->setNewRevision(TRUE);
    $page->save();

    $response = $this->controller()->getJobByUuid($job->uuid());

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame('not_found', Json::decode((string) $response->getContent())['reason']);
  }

  /**
   * A paragraph that was never on a careers page is not found.
   */
  public function testPostingThatWasNeverListedIsNotFound(): void {
    $this->createCareersPage([$this->createCategory('Attorneys', [])]);
    $stray = $this->createJob('Staff Attorney', ['field_job_open_until_filled' => 1]);

    $this->assertSame(404, $this->controller()->getJobByUuid($stray->uuid())->getStatusCode());
  }

  /**
   * A posting on an unpublished careers page is not found.
   */
  public function testPostingOnUnpublishedPageIsNotFound(): void {
    $job = $this->createJob('Staff Attorney', ['field_job_open_until_filled' => 1]);
    $this->createCareersPage([$this->createCategory('Attorneys', [$job])], FALSE);

    $this->assertSame(404, $this->controller()->getJobByUuid($job->uuid())->getStatusCode());
  }

  /**
   * A listed posting past its end date still answers "closed", with its title.
   */
  public function testListedPostingPastItsEndDateIsClosed(): void {
    $job = $this->createJob('Intake Specialist', ['field_job_valid_through' => '2026-07-03']);
    $this->createCareersPage([$this->createCategory('Support staff', [$job])]);

    $response = $this->controller()->getJobByUuid($job->uuid());
    $data = Json::decode((string) $response->getContent());

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame('closed', $data['reason']);
    $this->assertSame('Intake Specialist', $data['job_title']);
    $this->assertSame('2026-07-03', $data['closed_date']);
  }

  /**
   * A listed item with no posted date is still reported as not a posting.
   */
  public function testListedItemWithoutPostedDateIsNotAJobPosting(): void {
    $item = $this->createJob('Application Steps', ['field_job_date_posted' => NULL]);
    $this->createCareersPage([$this->createCategory('How to apply', [$item])]);

    $response = $this->controller()->getJobByUuid($item->uuid());

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame('not_job_posting', Json::decode((string) $response->getContent())['reason']);
  }

  /**
   * Builds the controller with the services these two code paths use.
   */
  private function controller(): EmploymentApplicationController {
    $controller = (new \ReflectionClass(EmploymentApplicationController::class))->newInstanceWithoutConstructor();

    $entity_type_manager = new \ReflectionProperty(ControllerBase::class, 'entityTypeManager');
    $entity_type_manager->setValue($controller, $this->container->get('entity_type.manager'));

    $validator = new \ReflectionProperty(EmploymentApplicationController::class, 'validator');
    $validator->setValue($controller, new ApplicationValidator());

    return $controller;
  }

  /**
   * Runs the check the submit endpoint applies to the posted job_uuid.
   */
  private function validateForSubmit(string $uuid): ?array {
    $method = new \ReflectionMethod(EmploymentApplicationController::class, 'validateJobUuid');

    return $method->invoke($this->controller(), $uuid);
  }

  /**
   * Removes a posting from its category and saves the page, as an editor does.
   *
   * The Paragraphs widget drops the reference and saves the page; it never
   * deletes or re-saves the removed paragraph.
   */
  private function removeJobFromCategory(NodeInterface $page, Paragraph $category, Paragraph $removed): void {
    $remaining = array_values(array_filter(
      $category->get('field_category_jobs')->referencedEntities(),
      static fn (Paragraph $job): bool => $job->id() !== $removed->id(),
    ));
    $category->set('field_category_jobs', $remaining);
    $category->setNeedsSave(TRUE);

    $page->set('field_job_listings', [$category]);
    $page->setNewRevision(TRUE);
    $page->save();
  }

  /**
   * Creates a posting paragraph.
   *
   * @param string $title
   *   The posting title.
   * @param array<string, mixed> $values
   *   Field values that override the defaults (posted, no end date, not open
   *   until filled).
   */
  private function createJob(string $title, array $values = []): Paragraph {
    $job = Paragraph::create($values + [
      'type' => 'accordion_item',
      'field_accordion_title' => $title,
      'field_job_location' => 'Boise',
      'field_job_date_posted' => '2026-03-24',
      'field_job_open_until_filled' => 0,
    ]);
    $job->save();

    return $job;
  }

  /**
   * Creates a job category that lists the given postings.
   *
   * @param string $name
   *   The category name.
   * @param \Drupal\paragraphs\Entity\Paragraph[] $jobs
   *   The postings.
   */
  private function createCategory(string $name, array $jobs): Paragraph {
    $category = Paragraph::create([
      'type' => 'job_category',
      'field_category_name' => $name,
      'field_category_jobs' => $jobs,
    ]);
    $category->save();

    return $category;
  }

  /**
   * Creates the careers page with the given categories.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph[] $categories
   *   The job categories.
   * @param bool $published
   *   Whether the page is published.
   */
  private function createCareersPage(array $categories, bool $published = TRUE): NodeInterface {
    $page = Node::create([
      'type' => 'employment',
      'title' => 'Employment Opportunities',
      'status' => $published,
      'field_job_listings' => $categories,
    ]);
    $page->save();

    return $page;
  }

  /**
   * Creates the bundles and fields the lookup reads.
   *
   * Field types are simplified to what the controller reads (->value).
   */
  private function createContentModel(): void {
    NodeType::create(['type' => 'employment', 'name' => 'Employment'])->save();
    ParagraphsType::create(['id' => 'job_category', 'label' => 'Job category'])->save();
    ParagraphsType::create(['id' => 'accordion_item', 'label' => 'Accordion item'])->save();

    $this->createField('node', 'employment', 'field_job_listings', 'entity_reference_revisions');
    $this->createField('paragraph', 'job_category', 'field_category_jobs', 'entity_reference_revisions');
    $this->createField('paragraph', 'job_category', 'field_category_name', 'string');

    $job_fields = [
      'field_accordion_title' => 'string',
      'field_job_location' => 'string',
      'field_job_date_posted' => 'string',
      'field_job_valid_through' => 'string',
      'field_job_open_until_filled' => 'boolean',
      'field_position_family' => 'string',
      'field_job_employment_type' => 'string',
      'field_job_salary_range' => 'string',
      'field_job_work_arrangement' => 'string',
    ];
    foreach ($job_fields as $field_name => $type) {
      $this->createField('paragraph', 'accordion_item', $field_name, $type);
    }
  }

  /**
   * Creates a field storage and its instance on one bundle.
   */
  private function createField(string $entity_type, string $bundle, string $field_name, string $type): void {
    $is_reference = $type === 'entity_reference_revisions';

    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => $type,
      'settings' => $is_reference ? ['target_type' => 'paragraph'] : [],
      'cardinality' => $is_reference ? -1 : 1,
    ])->save();

    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $field_name,
      'settings' => $is_reference ? ['handler' => 'default:paragraph'] : [],
    ])->save();
  }

}
