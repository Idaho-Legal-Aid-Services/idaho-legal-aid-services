<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant_governance\Kernel;

use Drupal\ilas_site_assistant_governance\Service\GovernanceConversationLogger;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Stored conversations are kept 30 days after their last message, no longer.
 *
 * Visitors are told this number before they type, so it is pinned here: for
 * new conversations, and for the ones stored before the period was shortened
 * from 90 days.
 */
#[Group('ilas_site_assistant_governance')]
#[RunTestsInSeparateProcesses]
final class ConversationRetentionKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'views',
    'options',
    'search_api',
    'search_api_db',
    'entity_reference_revisions',
    'paragraphs',
    'ilas_site_assistant',
    'ilas_site_assistant_governance',
  ];

  private const DAY = 86400;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('assistant_gap_item');
    $this->installConfig(['search_api', 'search_api_db', 'ilas_site_assistant', 'ilas_site_assistant_governance']);
    $this->installSchema('ilas_site_assistant_governance', [
      'ilas_site_assistant_conversation_session',
      'ilas_site_assistant_conversation_turn',
      'ilas_site_assistant_gap_hit',
      'ilas_site_assistant_legal_hold',
    ]);
  }

  /**
   * The number visitors are told.
   */
  public function testThePeriodIsThirtyDays(): void {
    $this->assertSame(30, GovernanceConversationLogger::RETENTION_DAYS);
  }

  /**
   * A new exchange sets the purge date 30 days after it, and moves it forward.
   */
  public function testNewExchangeIsKeptThirtyDaysAfterTheLastMessage(): void {
    $conversation = '11111111-1111-4111-8111-111111111111';
    $logger = $this->container->get('ilas_site_assistant_governance.conversation_logger');
    $now = $this->container->get('datetime.time')->getRequestTime();

    $logger->logExchange($conversation, 'Where do I find eviction forms?', 'Here are the forms.', 'forms', 'resources');

    $session = $this->session($conversation);
    $this->assertSame($now, (int) $session['last_message_at']);
    $this->assertSame($now + 30 * self::DAY, (int) $session['purge_after']);

    // An older conversation that gets a new message is kept 30 days from now.
    $this->storeConversation('22222222-2222-4222-8222-222222222222', 20, 90);
    $logger->logExchange('22222222-2222-4222-8222-222222222222', 'One more question', 'One more answer.', 'faq', 'faq');
    $this->assertSame($now + 30 * self::DAY, (int) $this->session('22222222-2222-4222-8222-222222222222')['purge_after']);
  }

  /**
   * Conversations stored under the 90-day period are brought down to 30 days.
   */
  public function testStoredConversationsAreShortenedAndThenPurged(): void {
    $recent = $this->storeConversation('aaaaaaaa-0000-4000-8000-000000000001', 10, 90);
    $old = $this->storeConversation('aaaaaaaa-0000-4000-8000-000000000002', 45, 90);
    $held = $this->storeConversation('aaaaaaaa-0000-4000-8000-000000000003', 45, 90, TRUE);
    $short = $this->storeConversation('aaaaaaaa-0000-4000-8000-000000000004', 5, 7);

    require_once DRUPAL_ROOT . '/modules/custom/ilas_site_assistant_governance/ilas_site_assistant_governance.post_update.php';
    $message = \ilas_site_assistant_governance_post_update_conversation_retention_30_days();

    $this->assertStringContainsString('3 stored conversations', $message);
    $this->assertSame($recent + 30 * self::DAY, (int) $this->session('aaaaaaaa-0000-4000-8000-000000000001')['purge_after']);
    $this->assertSame($old + 30 * self::DAY, (int) $this->session('aaaaaaaa-0000-4000-8000-000000000002')['purge_after']);
    $this->assertSame($held + 30 * self::DAY, (int) $this->session('aaaaaaaa-0000-4000-8000-000000000003')['purge_after']);
    $this->assertSame($short + 7 * self::DAY, (int) $this->session('aaaaaaaa-0000-4000-8000-000000000004')['purge_after'], 'A purge date that is already earlier is left alone.');

    // Running it again changes nothing.
    $this->assertStringContainsString('0 stored conversations', \ilas_site_assistant_governance_post_update_conversation_retention_30_days());

    // The cleanup run then deletes what is past its date and not on hold.
    $this->container->get('ilas_site_assistant_governance.pruner')->prune();

    $this->assertNotNull($this->session('aaaaaaaa-0000-4000-8000-000000000001'), 'Ten days old: kept.');
    $this->assertNull($this->session('aaaaaaaa-0000-4000-8000-000000000002'), '45 days old: deleted.');
    $this->assertSame(0, $this->turnCount('aaaaaaaa-0000-4000-8000-000000000002'), 'Its text is deleted with it.');
    $this->assertNotNull($this->session('aaaaaaaa-0000-4000-8000-000000000003'), '45 days old but on hold: kept.');
    $this->assertSame(2, $this->turnCount('aaaaaaaa-0000-4000-8000-000000000003'));
    $this->assertNotNull($this->session('aaaaaaaa-0000-4000-8000-000000000004'));
  }

  /**
   * Stores a conversation whose last message was some days ago.
   *
   * @param string $conversation
   *   The conversation id.
   * @param int $days_ago
   *   Age of its last message in days.
   * @param int $kept_days
   *   The retention period its purge date was set with.
   * @param bool $held
   *   Whether it is on a legal hold.
   *
   * @return int
   *   The time of its last message.
   */
  private function storeConversation(string $conversation, int $days_ago, int $kept_days, bool $held = FALSE): int {
    // Written the way the site writes it, then moved back in time.
    $this->container->get('ilas_site_assistant_governance.conversation_logger')
      ->logExchange($conversation, 'A stored question', 'A stored reply.', 'faq', 'faq');
    $last = $this->container->get('datetime.time')->getRequestTime() - $days_ago * self::DAY;
    $database = $this->container->get('database');
    $database->update('ilas_site_assistant_conversation_session')
      ->fields([
        'first_message_at' => $last,
        'last_message_at' => $last,
        'is_held' => $held ? 1 : 0,
        'purge_after' => $last + $kept_days * self::DAY,
      ])
      ->condition('conversation_id', $conversation)
      ->execute();
    $database->update('ilas_site_assistant_conversation_turn')
      ->fields(['created' => $last])
      ->condition('conversation_id', $conversation)
      ->execute();

    return $last;
  }

  /**
   * Loads a stored conversation, or NULL when it is gone.
   *
   * @return array<string, mixed>|null
   *   The session row.
   */
  private function session(string $conversation): ?array {
    $row = $this->container->get('database')->select('ilas_site_assistant_conversation_session', 's')
      ->fields('s')
      ->condition('conversation_id', $conversation)
      ->execute()
      ->fetchAssoc();

    return $row ?: NULL;
  }

  /**
   * Counts the stored turns of a conversation.
   */
  private function turnCount(string $conversation): int {
    return (int) $this->container->get('database')->select('ilas_site_assistant_conversation_turn', 't')
      ->condition('conversation_id', $conversation)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
