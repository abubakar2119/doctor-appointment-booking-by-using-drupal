<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\doctor_booking\AppointmentStatus;

/**
 * Validation for the staff-facing appointment node form.
 *
 * Static so the callback survives form caching without serializing services.
 */
class AppointmentFormValidator {

  /**
   * Form validate callback: rejects a double-booked slot.
   */
  public static function validate(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\node\NodeInterface $appointment */
    $appointment = $form_state->getFormObject()->buildEntity($form, $form_state);
    $doctor = $appointment->get('field_doctor')->entity;
    $startValue = (string) $appointment->get('field_start')->value;
    if (!$doctor || $startValue === '') {
      return;
    }
    if ($appointment->get('field_status')->value === AppointmentStatus::Cancelled->value) {
      return;
    }

    /** @var \Drupal\doctor_booking\SlotGenerator $slots */
    $slots = \Drupal::service('doctor_booking.slot_generator');
    $start = $slots->fromStorage($startValue);
    $end = $slots->computeEnd($doctor, $start);
    if ($slots->hasConflict($doctor, $start, $end, $appointment->id())) {
      $form_state->setErrorByName('field_start', t('This doctor already has an appointment at that time.'));
    }
  }

}
