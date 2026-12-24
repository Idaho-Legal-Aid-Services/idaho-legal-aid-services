<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps the assistant's alert addresses and sends its alert emails.
 *
 * The addresses are entered on the switch page and kept in state, not in
 * configuration: configuration is committed to a public repository, and what
 * is edited on the live site is overwritten by the next deploy.
 *
 * They are stored with the name of the environment they were entered on and
 * are used only there. A copy of the live database on dev or test therefore
 * never emails the people who asked for alerts about the live site.
 */
class AssistantAlertMailer {

  /**
   * State key: ['environment' => string, 'addresses' => string[]].
   */
  public const STATE_KEY = 'ilas_site_assistant.alert_recipients';

  public function __construct(
    protected MailManagerInterface $mailManager,
    protected StateInterface $state,
    protected EnvironmentDetector $environmentDetector,
    protected LoggerInterface $logger,
    protected RequestStack $requestStack,
  ) {}

  /**
   * The addresses alerts go to on this environment.
   *
   * @return string[]
   *   Valid addresses; empty when none were entered here.
   */
  public function recipients(): array {
    $stored = $this->state->get(self::STATE_KEY);
    if (!is_array($stored) || ($stored['environment'] ?? '') !== $this->environment()) {
      return [];
    }
    return self::parse(implode(',', array_filter((array) ($stored['addresses'] ?? []), 'is_string')))['valid'];
  }

  /**
   * Stores the addresses alerts go to on this environment.
   *
   * @param string[] $addresses
   *   The addresses; an empty list turns alert emails off.
   */
  public function saveRecipients(array $addresses): void {
    $this->state->set(self::STATE_KEY, [
      'environment' => $this->environment(),
      'addresses' => array_values($addresses),
    ]);
  }

  /**
   * Splits a comma-separated list into valid addresses and the rest.
   *
   * @return array{valid: string[], invalid: string[]}
   *   Each address once, in the order typed.
   */
  public static function parse(string $list): array {
    $result = ['valid' => [], 'invalid' => []];
    foreach (preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
      $kind = filter_var($address, FILTER_VALIDATE_EMAIL) ? 'valid' : 'invalid';
      if (!in_array($address, $result[$kind], TRUE)) {
        $result[$kind][] = $address;
      }
    }
    return $result;
  }

  /**
   * Sends one alert to every address.
   *
   * Never throws: an alert that cannot be sent must not stop what raised it.
   *
   * @return int
   *   How many of the emails were accepted for sending.
   */
  public function send(string $subject, string $body): int {
    $environment = $this->environment();
    $params = [
      'subject' => ($environment === 'live' ? '[Aila] ' : '[Aila on ' . $environment . '] ') . $subject,
      'body' => $body,
    ];

    $sent = 0;
    foreach ($this->recipients() as $address) {
      try {
        $message = $this->mailManager->mail('ilas_site_assistant', 'safety_alert', $address, 'en', $params);
        // FALSE is the mail system's answer for "could not be sent".
        if (!is_array($message) || ($message['result'] ?? NULL) !== FALSE) {
          $sent++;
          continue;
        }
        $this->logger->error('Assistant alert email was not accepted for sending.');
      }
      catch (\Throwable $e) {
        $this->logger->error('Assistant alert email failed: @class @error_signature', [
          '@class' => get_class($e),
          '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
        ]);
      }
    }
    return $sent;
  }

  /**
   * A page of this site, as an address that can be opened from an email.
   *
   * @param string $path
   *   The path, starting with a slash.
   *
   * @return string
   *   The full address, or only the path when cron runs without knowing the
   *   site's own address.
   */
  public function link(string $path): string {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || in_array($request->getHost(), ['', 'default', 'localhost'], TRUE)) {
      return $path;
    }
    return $request->getSchemeAndHttpHost() . $path;
  }

  /**
   * The environment's name; "local" outside Pantheon.
   */
  protected function environment(): string {
    return $this->environmentDetector->getPantheonEnvironment() ?? 'local';
  }

}
