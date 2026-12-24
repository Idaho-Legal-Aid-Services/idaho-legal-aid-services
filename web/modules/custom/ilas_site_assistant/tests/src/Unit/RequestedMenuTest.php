<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\Disambiguator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * A menu the visitor asked for is not replaced by the previous topic.
 */
#[Group('ilas_site_assistant')]
final class RequestedMenuTest extends TestCase {

  /**
   * Menu replies are kept.
   */
  #[DataProvider('menuTypeProvider')]
  public function testMenuReplyIsKept(string $type): void {
    $this->assertTrue(AssistantApiController::isRequestedMenu(['type' => $type], ['type' => $type, 'response_mode' => 'clarify']));
  }

  /**
   * The menu reply types.
   */
  public static function menuTypeProvider(): array {
    return [
      ['forms_inventory'],
      ['guides_inventory'],
      ['services_inventory'],
      ['form_finder_clarify'],
      ['guide_finder_clarify'],
    ];
  }

  /**
   * A bare "forms" or "guides" is asked back as a menu, which is kept.
   */
  #[DataProvider('bareMenuWordProvider')]
  public function testBareMenuWordIsKept(string $message): void {
    $intent = (new Disambiguator())->check($message, []);

    $this->assertTrue(AssistantApiController::isRequestedMenu($intent ?? [], ['type' => 'disambiguation']));
  }

  /**
   * Bare words that ask for a menu.
   */
  public static function bareMenuWordProvider(): array {
    return [['forms'], ['guides'], ['formularios'], ['guias']];
  }

  /**
   * Any other question back may still be recovered from the conversation.
   */
  public function testOtherClarificationsAreNotMenus(): void {
    $help = (new Disambiguator())->check('i need help', []);

    $this->assertSame('disambiguation', $help['type'] ?? NULL);
    $this->assertFalse(AssistantApiController::isRequestedMenu($help, ['type' => 'disambiguation']));
    $this->assertFalse(AssistantApiController::isRequestedMenu(['type' => 'unknown'], ['type' => 'clarify']));
    $this->assertFalse(AssistantApiController::isRequestedMenu(['type' => 'offices_contact'], ['type' => 'office_location_clarify']));
  }

}
