<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme registration for the doctor calendar and the patient booking list.
 */
class CalendarHooks {

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'doctor_booking_calendar' => [
        'variables' => [
          'mode' => 'list',
          'period' => '',
          'doctor' => '',
          'timezone' => '',
          'nav' => [],
          'agenda' => NULL,
          'week' => NULL,
          'month' => NULL,
          'legend' => [],
        ],
        'template' => 'doctor-booking-calendar',
      ],
      'doctor_booking_slots' => [
        'variables' => [
          'period' => '',
          'nav' => [],
          'week' => NULL,
          'clinic' => NULL,
          'fee' => NULL,
          'slot_minutes' => 30,
          'timezone' => '',
        ],
        'template' => 'doctor-booking-slots',
      ],
    ];
  }

}
