<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Creates and cancels appointments.
 *
 * The one place that writes bookings, so the double-booking guard lives here:
 * the slot is re-checked while holding a per-doctor lock, so two patients
 * submitting the same slot at the same moment cannot both succeed.
 */
class BookingManager {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SlotGenerator $slots,
    protected LockBackendInterface $lock,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Books a slot for a patient.
   *
   * @throws \Drupal\doctor_booking\SlotUnavailableException
   *   When the slot is no longer free or cannot be booked.
   */
  public function book(NodeInterface $doctor, AccountInterface $patient, \DateTimeImmutable $start, string $reason = ''): NodeInterface {
    if ($doctor->bundle() !== 'doctor' || !$doctor->isPublished()) {
      throw new SlotUnavailableException('This doctor is not available for booking.');
    }

    $lockName = 'doctor_booking:doctor:' . $doctor->id();
    if (!$this->lock->acquire($lockName, 15.0)) {
      $this->lock->wait($lockName, 5);
      if (!$this->lock->acquire($lockName, 15.0)) {
        throw new SlotUnavailableException('The booking system is busy. Please try again.');
      }
    }

    try {
      if (!$this->slots->isBookable($doctor, $start)) {
        throw new SlotUnavailableException('Sorry, that time slot is no longer available. Please choose another one.');
      }
      $end = $this->slots->computeEnd($doctor, $start);
      $status = $this->configFactory->get('doctor_booking.settings')->get('auto_confirm')
        ? AppointmentStatus::Confirmed
        : AppointmentStatus::Pending;

      $appointment = $this->entityTypeManager->getStorage('node')->create([
        'type' => 'appointment',
        // The real title is generated in hook_node_presave().
        'title' => 'Appointment',
        'uid' => $patient->id(),
        'status' => 1,
        'promote' => 0,
        'sticky' => 0,
        'field_doctor' => $doctor->id(),
        'field_patient' => $patient->id(),
        'field_start' => $this->slots->toStorage($start),
        'field_end' => $this->slots->toStorage($end),
        'field_status' => $status->value,
        'field_reason' => $reason,
      ]);
      $appointment->save();
      return $appointment;
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * Whether the account may cancel the appointment right now.
   */
  public function canCancel(NodeInterface $appointment, AccountInterface $account): bool {
    if ($appointment->bundle() !== 'appointment') {
      return FALSE;
    }
    $status = AppointmentStatus::tryFrom((string) $appointment->get('field_status')->value);
    if (!$status?->isActive()) {
      return FALSE;
    }
    $start = $this->slots->fromStorage((string) $appointment->get('field_start')->value);
    $now = $this->slots->now();
    if ($start <= $now) {
      return FALSE;
    }

    // Clinic staff can always cancel (future) appointments.
    if ($account->hasPermission('manage all appointments')) {
      return TRUE;
    }
    // The doctor of the appointment can cancel too.
    $doctorUid = $appointment->get('field_doctor')->entity?->get('field_user')->target_id;
    if ($doctorUid && (int) $doctorUid === (int) $account->id()) {
      return TRUE;
    }
    // Patients: only their own, and not too close to the start time.
    if ($account->isAuthenticated() && (int) $appointment->get('field_patient')->target_id === (int) $account->id()) {
      $cutoff = (int) $this->configFactory->get('doctor_booking.settings')->get('cancel_cutoff_hours');
      return $start >= $now->modify("+{$cutoff} hours");
    }
    return FALSE;
  }

  /**
   * Cancels an appointment (frees the slot; status mail is sent by a hook).
   */
  public function cancel(NodeInterface $appointment): void {
    $appointment->set('field_status', AppointmentStatus::Cancelled->value);
    $appointment->save();
  }

}
