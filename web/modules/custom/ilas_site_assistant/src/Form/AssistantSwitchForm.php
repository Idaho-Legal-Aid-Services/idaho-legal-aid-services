<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\ilas_site_assistant\Service\AdviceLineSchedule;
use Drupal\ilas_site_assistant\Service\AssistantAlertMailer;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use Drupal\ilas_site_assistant\Service\ContactReplyBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Turns the chat off and on, and holds the incident steps and alert addresses.
 *
 * Everything needed when something goes wrong is on this one page. Nothing
 * here is configuration: see AssistantSwitch and AssistantAlertMailer.
 */
final class AssistantSwitchForm extends FormBase {

  public function __construct(
    protected AssistantSwitch $assistantSwitch,
    protected AssistantAlertMailer $alertMailer,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ilas_site_assistant.switch'),
      $container->get('ilas_site_assistant.alert_mailer'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ilas_site_assistant_switch_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $form['switch'] = $this->buildSwitch($this->assistantSwitch->offRecord());
    $form['incident'] = $this->buildIncidentSteps();
    $form['alerts'] = $this->buildAlerts();
    return $form;
  }

  /**
   * The state of the chat and the button that changes it.
   */
  protected function buildSwitch(?array $off): array {
    $element = [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $off === NULL ? $this->t('The chat is on') : $this->t('The chat is off'),
    ];

    if ($off === NULL) {
      $element['about'] = [
        '#markup' => '<p>' . $this->t('Turning it off works on the next message a visitor sends. It needs no deploy and no cache clear. The chat button stays on the site, but every message gets the fixed reply shown below, and nothing visitors type is read, sent to an outside service or stored.') . '</p>',
      ];
      $element['reason'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Reason (optional)'),
        '#description' => $this->t('Shown on this page and in the alert email. Leave out names and case details.'),
        '#maxlength' => 255,
      ];
    }
    else {
      $element['about'] = [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('Since: @when', ['@when' => $off['since'] > 0 ? $this->dateFormatter->format($off['since'], 'custom', 'F j, Y, g:i a T') : $this->t('not recorded')]),
          $this->t('Turned off by: @who', ['@who' => $off['by'] !== '' ? $off['by'] : $this->t('not recorded')]),
          $this->t('Reason: @reason', ['@reason' => $off['reason'] !== '' ? $off['reason'] : $this->t('none given')]),
        ],
      ];
    }

    $element['preview'] = $this->buildPreview();
    $element['toggle'] = [
      '#type' => 'submit',
      '#name' => 'toggle',
      '#value' => $off === NULL ? $this->t('Turn the chat off') : $this->t('Turn the chat back on'),
      '#button_type' => $off === NULL ? 'danger' : 'primary',
      '#submit' => [$off === NULL ? '::turnOff' : '::turnOn'],
      '#limit_validation_errors' => [['reason']],
    ];
    return $element;
  }

  /**
   * What visitors read while the chat is off.
   */
  protected function buildPreview(): array {
    $reply = (new ContactReplyBuilder(NULL, new AdviceLineSchedule(), $this->getStringTranslation()))
      ->chatOff(ilas_site_assistant_get_canonical_urls());

    $preview = [
      '#type' => 'details',
      '#title' => $this->t('What visitors see while it is off'),
    ];
    foreach (explode("\n\n", $reply['message']) as $i => $paragraph) {
      $preview['p' . $i] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => $paragraph];
    }
    $preview['buttons'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Buttons: @labels', ['@labels' => implode(', ', array_column($reply['links'], 'label'))]),
    ];
    return $preview;
  }

  /**
   * The incident steps, short; docs/aila/incident-procedure.md is the rest.
   */
  protected function buildIncidentSteps(): array {
    $conversations = Url::fromUserInput('/admin/reports/ilas-assistant/governance/conversations')->toString();
    return [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $this->t('If the chat has said something harmful or wrong'),
      'steps' => [
        '#theme' => 'item_list',
        '#list_type' => 'ol',
        '#items' => [
          $this->t('Turn the chat off above. If you are unsure whether it is serious, turn it off: visitors still get the phone number, the application page and the emergency numbers.'),
          $this->t('Save the evidence. Open the conversation in <a href=":url">Conversations</a> and print the page to PDF. Conversations are deleted 30 days after their last message.', [':url' => $conversations]),
          $this->t('Write down when it happened, what the visitor asked and what the chat answered. If a visitor reported it, write down how to reach them.'),
          $this->t('Tell the site lead at once. The site lead decides who else needs to know, and who contacts the visitor.'),
          $this->t('Have the cause fixed and tested on the test site with the same question.'),
          $this->t('Turn the chat back on here, ask it the same question on the live site and read the answer.'),
        ],
      ],
    ];
  }

  /**
   * Who gets alert emails.
   */
  protected function buildAlerts(): array {
    $config = $this->config('ilas_site_assistant.settings');
    $recipients = $this->alertMailer->recipients();

    $about = $this->t('An email is sent when the chat is turned off or on, and once a day while it is off.');
    if ($config->get('safety_alerting.enabled')) {
      $about = $this->t('An email is sent when the chat gives @count or more safety replies (crisis, emergency or refusal) within @window, and then no more of these for @gap. One is also sent when the chat is turned off or on, and once a day while it is off. Alert emails hold no message text.', [
        '@count' => (int) $config->get('safety_alerting.threshold'),
        '@window' => $this->formatPlural((int) $config->get('safety_alerting.window_hours'), '1 hour', '@count hours'),
        '@gap' => $this->formatPlural((int) max(1, round((int) $config->get('safety_alerting.cooldown_minutes') / 60)), '1 hour', '@count hours'),
      ]);
    }

    return [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $this->t('Alert emails'),
      'about' => ['#markup' => '<p>' . $about . '</p>'],
      'recipients' => [
        '#type' => 'textfield',
        '#title' => $this->t('Send alerts to'),
        '#description' => $recipients === []
          ? $this->t('No address is saved, so no alerts are sent. Press Save to use the address above. Separate several addresses with commas.')
          : $this->t('Separate several addresses with commas. Empty the field and save to stop the emails.'),
        '#default_value' => $recipients === [] ? (string) $this->currentUser()->getEmail() : implode(', ', $recipients),
        '#maxlength' => 500,
      ],
      'save' => [
        '#type' => 'submit',
        '#name' => 'save_recipients',
        '#value' => $this->t('Save'),
        '#validate' => ['::validateRecipients'],
        '#submit' => ['::saveRecipients'],
        '#limit_validation_errors' => [['recipients']],
      ],
      'test' => [
        '#type' => 'submit',
        '#name' => 'test_email',
        '#value' => $this->t('Send a test email'),
        '#submit' => ['::sendTestEmail'],
        '#limit_validation_errors' => [],
        '#access' => $recipients !== [],
      ],
    ];
  }

  /**
   * Submit handler: turns the chat off.
   */
  public function turnOff(array &$form, FormStateInterface $form_state): void {
    $this->assistantSwitch->turnOff($this->currentUser()->getDisplayName(), (string) $form_state->getValue('reason'));
    $this->messenger()->addWarning($this->t('The chat is off.'));
  }

  /**
   * Submit handler: turns the chat back on.
   */
  public function turnOn(array &$form, FormStateInterface $form_state): void {
    $this->assistantSwitch->turnOn($this->currentUser()->getDisplayName());
    $this->messenger()->addStatus($this->t('The chat is on again.'));
  }

  /**
   * Validation handler: names the addresses that are not email addresses.
   */
  public function validateRecipients(array &$form, FormStateInterface $form_state): void {
    $invalid = AssistantAlertMailer::parse((string) $form_state->getValue('recipients'))['invalid'];
    if ($invalid !== []) {
      $form_state->setErrorByName('recipients', $this->t('Not an email address: @list', ['@list' => implode(', ', $invalid)]));
    }
  }

  /**
   * Submit handler: saves the alert addresses.
   */
  public function saveRecipients(array &$form, FormStateInterface $form_state): void {
    $addresses = AssistantAlertMailer::parse((string) $form_state->getValue('recipients'))['valid'];
    $this->alertMailer->saveRecipients($addresses);
    $this->messenger()->addStatus($addresses === []
      ? $this->t('Alert emails are stopped.')
      : $this->t('Alerts go to @list. Send a test email to check that they arrive.', ['@list' => implode(', ', $addresses)]));
  }

  /**
   * Submit handler: emails the saved addresses.
   */
  public function sendTestEmail(array &$form, FormStateInterface $form_state): void {
    $sent = $this->alertMailer->send('Test email', 'This is a test. Alerts about the site assistant will reach you at this address.');
    if ($sent > 0 && $sent === count($this->alertMailer->recipients())) {
      $this->messenger()->addStatus($this->t('Test email sent. If it does not arrive in a few minutes, look in the spam folder.'));
      return;
    }
    $this->messenger()->addError($this->t('The test email could not be sent to every address. The site log has the details.'));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Every button has its own handler.
  }

}
