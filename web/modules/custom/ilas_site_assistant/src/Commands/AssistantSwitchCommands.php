<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Commands;

use Drupal\ilas_site_assistant\Service\AssistantAlertMailer;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use Drush\Commands\DrushCommands;

/**
 * Drush commands that turn the chat off and on, for when the admin is down.
 */
final class AssistantSwitchCommands extends DrushCommands {

  public function __construct(
    private readonly AssistantSwitch $assistantSwitch,
    private readonly AssistantAlertMailer $alertMailer,
  ) {
    parent::__construct();
  }

  /**
   * Turns the chat off. Works on the next message; no cache clear needed.
   *
   * @command ilas:chat-off
   * @option reason Why, without names or case details.
   * @usage ilas:chat-off --reason="Wrong deadline given for eviction answers"
   *   Turn the chat off and email the alert addresses.
   */
  public function chatOff(array $options = ['reason' => '']): int {
    $changed = $this->assistantSwitch->turnOff('Drush', (string) $options['reason']);
    $this->output()->writeln($changed ? 'The chat is off.' : 'The chat was off already.');
    return self::EXIT_SUCCESS;
  }

  /**
   * Turns the chat back on.
   *
   * @command ilas:chat-on
   * @usage ilas:chat-on
   *   Turn the chat back on and email the alert addresses.
   */
  public function chatOn(): int {
    $changed = $this->assistantSwitch->turnOn('Drush');
    $this->output()->writeln($changed ? 'The chat is on.' : 'The chat was on already.');
    return self::EXIT_SUCCESS;
  }

  /**
   * Says whether the chat is on, and how many addresses get alerts.
   *
   * @command ilas:chat-status
   * @usage ilas:chat-status
   *   Print the state of the chat.
   */
  public function chatStatus(): int {
    $off = $this->assistantSwitch->offRecord();
    if ($off === NULL) {
      $this->output()->writeln('The chat is on.');
    }
    else {
      $this->output()->writeln(sprintf('The chat is off since %s, turned off by %s. Reason: %s',
        $off['since'] > 0 ? date('Y-m-d H:i T', $off['since']) : 'an unrecorded time',
        $off['by'] !== '' ? $off['by'] : 'someone unrecorded',
        $off['reason'] !== '' ? $off['reason'] : 'none given',
      ));
    }
    $this->output()->writeln(sprintf('Alert addresses on this environment: %d', count($this->alertMailer->recipients())));
    return self::EXIT_SUCCESS;
  }

}
