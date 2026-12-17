<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant_governance\Unit;

use Drupal\ilas_site_assistant\Service\StorageNotice;
use Drupal\ilas_site_assistant_governance\Service\GovernanceConversationLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What visitors are told about storage is what this module does.
 */
#[Group('ilas_site_assistant_governance')]
final class StorageNoticeRetentionTest extends TestCase {

  /**
   * The notice names the number of days conversations are really kept.
   *
   * The assistant's notice tells visitors how long their text is stored;
   * this module stores it and deletes it. Changing one number without the
   * other would make the notice untrue.
   */
  public function testNoticeAndRetentionAgree(): void {
    $this->assertSame(
      GovernanceConversationLogger::RETENTION_DAYS,
      StorageNotice::RETENTION_DAYS,
      'The storage notice and the conversation store must name the same number of days.'
    );
  }

}
