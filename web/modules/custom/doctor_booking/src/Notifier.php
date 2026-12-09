<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends appointment emails. The texts live in hook_mail() (Hook\MailHooks).
 *
 * Mails deliberately never contain the visit reason or any medical detail.
 * A failing mail server must never break a booking, so errors are logged.
 */
class Notifier {

  public function __construct(
    protected MailManagerInterface $mailManager,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Tells patient and doctor about a new appointment.
   */
  public function appointmentCreated(NodeInterface $appointment): void {
    $this->send('created_patient', $this->patient($appointment), $appointment);
    $this->send('created_doctor', $this->doctorUser($appointment), $appointment);
  }

  /**
   * Tells the patient (and, on cancellation, the doctor) about a status change.
   */
  public function statusChanged(NodeInterface $appointment): void {
    $status = AppointmentStatus::tryFrom((string) $appointment->get('field_status')->value);
    if ($status === AppointmentStatus::Confirmed || $status === AppointmentStatus::Cancelled) {
      $this->send('status_patient', $this->patient($appointment), $appointment);
    }
    if ($status === AppointmentStatus::Cancelled) {
      $this->send('cancelled_doctor', $this->doctorUser($appointment), $appointment);
    }
  }

  /**
   * Sends the "your appointment is tomorrow" reminder to the patient.
   */
  public function reminder(NodeInterface $appointment): bool {
    return $this->send('reminder_patient', $this->patient($appointment), $appointment);
  }

  /**
   * The patient user of an appointment.
   */
  protected function patient(NodeInterface $appointment): ?UserInterface {
    $user = $appointment->get('field_patient')->entity;
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * The login account of the appointment's doctor.
   */
  protected function doctorUser(NodeInterface $appointment): ?UserInterface {
    $doctor = $appointment->get('field_doctor')->entity;
    $user = $doctor?->get('field_user')->entity;
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Sends one mail; returns whether it was accepted for delivery.
   */
  protected function send(string $key, ?UserInterface $recipient, NodeInterface $appointment): bool {
    if (!$recipient || !$recipient->getEmail()) {
      return FALSE;
    }
    try {
      $result = $this->mailManager->mail('doctor_booking', $key, $recipient->getEmail(), $recipient->getPreferredLangcode(), [
        'appointment' => $appointment,
        'recipient' => $recipient,
      ]);
      return !empty($result['result']);
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not send "@key" mail for appointment @nid: @message', [
        '@key' => $key,
        '@nid' => $appointment->id(),
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

}
