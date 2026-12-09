<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\doctor_booking\AppointmentStatus;
use Drupal\doctor_booking\SlotGenerator;

/**
 * Subjects and bodies of all appointment emails (see Notifier).
 *
 * No medical detail (visit reason, notes) is ever put in an email.
 */
class MailHooks {

  use StringTranslationTrait;

  public function __construct(protected SlotGenerator $slots) {}

  /**
   * Implements hook_mail().
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $appointment = $params['appointment'] ?? NULL;
    if (!$appointment) {
      return;
    }
    $options = ['langcode' => $message['langcode']];
    $recipient = $params['recipient'] ?? NULL;
    $doctor = $appointment->get('field_doctor')->entity?->label() ?? '';
    $patient = $appointment->get('field_patient')->entity?->getDisplayName() ?? '';
    $when = $this->slots->fromStorage((string) $appointment->get('field_start')->value)->format('l, j F Y \a\t g:i A');
    $status = AppointmentStatus::tryFrom((string) $appointment->get('field_status')->value)?->label() ?? '';
    $url = Url::fromRoute('entity.node.canonical', ['node' => $appointment->id()], ['absolute' => TRUE])->toString();
    $vars = [
      '@doctor' => $doctor,
      '@patient' => $patient,
      '@when' => $when,
      '@status' => $status,
      '@url' => $url,
      '@name' => $recipient?->getDisplayName() ?? '',
    ];

    switch ($key) {
      case 'created_patient':
        $message['subject'] = $this->t('Your appointment request with @doctor', $vars, $options);
        $message['body'][] = $this->t('Hello @name,', $vars, $options);
        $message['body'][] = $this->t('We received your appointment with @doctor on @when. Current status: @status.', $vars, $options);
        $message['body'][] = $this->t('You can view or cancel it here: @url', $vars, $options);
        break;

      case 'created_doctor':
        $message['subject'] = $this->t('New appointment: @patient on @when', $vars, $options);
        $message['body'][] = $this->t('Hello @name,', $vars, $options);
        $message['body'][] = $this->t('@patient booked an appointment with you on @when. Status: @status.', $vars, $options);
        $message['body'][] = $this->t('Manage it here: @url', $vars, $options);
        break;

      case 'status_patient':
        $message['subject'] = $this->t('Your appointment with @doctor is now @status', $vars, $options);
        $message['body'][] = $this->t('Hello @name,', $vars, $options);
        $message['body'][] = $this->t('Your appointment with @doctor on @when is now: @status.', $vars, $options);
        $message['body'][] = $this->t('Details: @url', $vars, $options);
        break;

      case 'cancelled_doctor':
        $message['subject'] = $this->t('Appointment cancelled: @patient on @when', $vars, $options);
        $message['body'][] = $this->t('Hello @name,', $vars, $options);
        $message['body'][] = $this->t('The appointment of @patient on @when has been cancelled. The slot is free again.', $vars, $options);
        break;

      case 'reminder_patient':
        $message['subject'] = $this->t('Reminder: appointment with @doctor on @when', $vars, $options);
        $message['body'][] = $this->t('Hello @name,', $vars, $options);
        $message['body'][] = $this->t('This is a reminder of your appointment with @doctor on @when.', $vars, $options);
        $message['body'][] = $this->t('Need to cancel? @url', $vars, $options);
        break;
    }
  }

}
