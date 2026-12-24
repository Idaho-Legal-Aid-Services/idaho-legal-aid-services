<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns the chat off and on without a deploy.
 *
 * Kept in state so that it takes effect on the next message, needs no cache
 * clear, and is not undone by the configuration import of a deploy. While it
 * is off, every message gets the same fixed reply (ContactReplyBuilder's
 * chatOff()): nothing the visitor types is read, searched, sent to an outside
 * service or stored.
 *
 * The chat button stays on the pages, because pages are cached for up to a
 * day and removing it could not be relied on.
 */
class AssistantSwitch {

  /**
   * State key; present only while the chat is off.
   */
  public const STATE_KEY = 'ilas_site_assistant.chat_off';

  /**
   * Seconds between two reminders that the chat is still off.
   */
  public const REMINDER_INTERVAL = 86400;

  /**
   * Where the switch is, for the alert emails.
   */
  public const PAGE = '/admin/config/ilas/site-assistant/switch';

  public function __construct(
    protected StateInterface $state,
    protected TimeInterface $time,
    protected AssistantAlertMailer $mailer,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Whether the chat is turned off.
   */
  public function isOff(): bool {
    return $this->offRecord() !== NULL;
  }

  /**
   * Since when, by whom and why the chat is off.
   *
   * @return array{since: int, by: string, reason: string}|null
   *   NULL while the chat is on.
   */
  public function offRecord(): ?array {
    $record = $this->state->get(self::STATE_KEY);
    if (empty($record)) {
      return NULL;
    }
    // Anything stored under the key means off, so that a value written by
    // hand ("drush state:set ... 1") works too.
    $record = is_array($record) ? $record : [];
    return [
      'since' => (int) ($record['since'] ?? 0),
      'by' => (string) ($record['by'] ?? ''),
      'reason' => (string) ($record['reason'] ?? ''),
    ];
  }

  /**
   * Turns the chat off.
   *
   * @return bool
   *   FALSE when it was off already; the first record is then kept.
   */
  public function turnOff(string $by, string $reason = ''): bool {
    if ($this->isOff()) {
      return FALSE;
    }
    $now = $this->time->getCurrentTime();
    $reason = mb_substr(trim($reason), 0, 255);
    $this->state->set(self::STATE_KEY, [
      'since' => $now,
      'by' => $by,
      'reason' => $reason,
      'reminded' => $now,
    ]);
    $this->logger->notice('The chat was turned off by @by.', ['@by' => $by]);
    $this->mailer->send('The chat was turned off', implode("\n", [
      'The site assistant was turned off by ' . $by . '.',
      'Reason: ' . ($reason !== '' ? $reason : 'none given'),
      '',
      'Visitors who write to it now get a fixed reply with the Legal Advice Line, the application page and the emergency numbers.',
      'What to do next, and the button to turn it back on: ' . $this->mailer->link(self::PAGE),
    ]));
    return TRUE;
  }

  /**
   * Turns the chat back on.
   *
   * @return bool
   *   FALSE when it was on already.
   */
  public function turnOn(string $by): bool {
    if (!$this->isOff()) {
      return FALSE;
    }
    $this->state->delete(self::STATE_KEY);
    $this->logger->notice('The chat was turned back on by @by.', ['@by' => $by]);
    $this->mailer->send('The chat is back on', 'The site assistant was turned back on by ' . $by . ' and is answering visitors again.');
    return TRUE;
  }

  /**
   * Emails a reminder once a day while the chat is off. Called from cron.
   */
  public function remindIfStillOff(): void {
    $record = $this->state->get(self::STATE_KEY);
    if (empty($record)) {
      return;
    }
    $record = is_array($record) ? $record : [];
    $now = $this->time->getCurrentTime();
    if ($now - (int) ($record['reminded'] ?? 0) < self::REMINDER_INTERVAL) {
      return;
    }
    $sent = $this->mailer->send('The chat is still turned off', implode("\n", [
      'The site assistant is still off' . (empty($record['since']) ? '.' : ', since ' . date('F j, Y, g:i a T', (int) $record['since']) . '.'),
      'Turn it back on here when it is ready: ' . $this->mailer->link(self::PAGE),
      '',
      'You get this reminder once a day until then.',
    ]));
    // Only a reminder that went out counts, and only while the chat is off:
    // someone may have turned it on while the email was being sent.
    if ($sent > 0 && $this->isOff()) {
      $record['reminded'] = $now;
      $this->state->set(self::STATE_KEY, $record);
    }
  }

}
