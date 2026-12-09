<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\node\NodeInterface;

/**
 * Works out which time slots of a doctor are free on a given day.
 *
 * A doctor's day is built from the weekly "field_schedule" paragraphs, cut
 * into slots of "field_slot_minutes", and then everything that is in the
 * past / too soon / too far ahead / booked / on time off is removed.
 *
 * All "clinic" times use the site default time zone. Datetimes are stored in
 * UTC by Drupal; the conversion happens here and nowhere else.
 */
class SlotGenerator {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * The clinic time zone (the site default time zone).
   */
  public function getClinicTimeZone(): \DateTimeZone {
    $name = $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    return new \DateTimeZone($name);
  }

  /**
   * Current moment in the clinic time zone.
   */
  public function now(): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone($this->getClinicTimeZone());
  }

  /**
   * Slot length of a doctor in minutes (default 30, minimum 5).
   */
  public function slotMinutes(NodeInterface $doctor): int {
    return max(5, (int) ($doctor->get('field_slot_minutes')->value ?: 30));
  }

  /**
   * End of an appointment that starts at $start with this doctor.
   */
  public function computeEnd(NodeInterface $doctor, \DateTimeImmutable $start): \DateTimeImmutable {
    return $start->modify('+' . $this->slotMinutes($doctor) . ' minutes');
  }

  /**
   * Converts a moment to Drupal's datetime storage string (UTC).
   */
  public function toStorage(\DateTimeInterface $moment): string {
    return \DateTimeImmutable::createFromInterface($moment)
      ->setTimezone(new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE))
      ->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
  }

  /**
   * Converts a datetime storage string (UTC) to the clinic time zone.
   */
  public function fromStorage(string $value): \DateTimeImmutable {
    return (new \DateTimeImmutable($value, new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE)))
      ->setTimezone($this->getClinicTimeZone());
  }

  /**
   * Free, bookable slots of a doctor on one calendar day.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $day
   *   Any moment on the wanted day; the day is taken in the clinic time zone.
   *
   * @return \DateTimeImmutable[]
   *   Slot start times in the clinic time zone, keyed by "H:i".
   */
  public function freeSlots(NodeInterface $doctor, \DateTimeInterface $day): array {
    $dayStart = \DateTimeImmutable::createFromInterface($day)
      ->setTimezone($this->getClinicTimeZone())
      ->setTime(0, 0);
    $dayEnd = $dayStart->modify('+1 day');

    $candidates = $this->scheduleSlots($doctor, $dayStart);
    if (!$candidates) {
      return [];
    }

    $earliest = $this->earliestBookable();
    $latest = $this->latestBookable();

    $busy = array_merge(
      $this->bookedIntervals($doctor, $dayStart, $dayEnd),
      $this->timeOffIntervals($doctor, $dayStart, $dayEnd),
    );

    $free = [];
    foreach ($candidates as $key => [$start, $end]) {
      if ($start < $earliest || $start > $latest) {
        continue;
      }
      foreach ($busy as [$busyStart, $busyEnd]) {
        if ($start < $busyEnd && $end > $busyStart) {
          continue 2;
        }
      }
      $free[$key] = $start;
    }
    return $free;
  }

  /**
   * The soonest moment a patient may book (now plus the minimum notice).
   */
  public function earliestBookable(): \DateTimeImmutable {
    $hours = (int) $this->configFactory->get('doctor_booking.settings')->get('min_notice_hours');
    return $this->now()->modify("+{$hours} hours");
  }

  /**
   * The last moment a patient may book (now plus the booking window).
   */
  public function latestBookable(): \DateTimeImmutable {
    $days = (int) $this->configFactory->get('doctor_booking.settings')->get('booking_window_days');
    return $this->now()->modify("+{$days} days");
  }

  /**
   * All slots of a doctor on one day that a patient could still care about.
   *
   * Used for the booking list: every slot that has not started yet and is
   * inside the booking window, free or not, so taken slots can be shown as
   * unavailable. Slots in the past or beyond the window are left out.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $day
   *   Any moment on the wanted day; the day is taken in the clinic time zone.
   *
   * @return array
   *   Items with "start" and "end" (\DateTimeImmutable) and "free" (bool),
   *   in time order.
   */
  public function daySlots(NodeInterface $doctor, \DateTimeInterface $day): array {
    $dayStart = \DateTimeImmutable::createFromInterface($day)
      ->setTimezone($this->getClinicTimeZone())
      ->setTime(0, 0);
    $now = $this->now();
    $latest = $this->latestBookable();
    $free = $this->freeSlots($doctor, $dayStart);

    $slots = [];
    foreach ($this->scheduleSlots($doctor, $dayStart) as $key => [$start, $end]) {
      if ($start <= $now || $start > $latest) {
        continue;
      }
      $slots[] = ['start' => $start, 'end' => $end, 'free' => isset($free[$key])];
    }
    return $slots;
  }

  /**
   * Whether $start is a currently bookable slot of the doctor.
   */
  public function isBookable(NodeInterface $doctor, \DateTimeInterface $start): bool {
    $start = \DateTimeImmutable::createFromInterface($start)->setTimezone($this->getClinicTimeZone());
    $free = $this->freeSlots($doctor, $start);
    return isset($free[$start->format('H:i')]) && $free[$start->format('H:i')]->getTimestamp() === $start->getTimestamp();
  }

  /**
   * Whether an existing non-cancelled appointment overlaps the interval.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $start
   *   Start of the interval.
   * @param \DateTimeInterface $end
   *   End of the interval.
   * @param int|string|null $excludeNid
   *   An appointment to ignore (when editing it).
   */
  public function hasConflict(NodeInterface $doctor, \DateTimeInterface $start, \DateTimeInterface $end, int|string|null $excludeNid = NULL): bool {
    return (bool) $this->overlappingAppointmentIds($doctor, $start, $end, $excludeNid);
  }

  /**
   * Upcoming active appointments that no longer fit the doctor's availability.
   *
   * After a doctor edits their schedule or time off, appointments that were
   * already booked stay in place. This finds those now outside every working
   * block, or overlapping time off, so the doctor can be told to review them.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The appointments, soonest first.
   */
  public function appointmentsOutsideAvailability(NodeInterface $doctor): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appointment')
      ->condition('field_doctor', $doctor->id())
      ->condition('field_status', [AppointmentStatus::Pending->value, AppointmentStatus::Confirmed->value], 'IN')
      ->condition('field_start', $this->toStorage($this->now()), '>')
      ->sort('field_start')
      ->execute();

    $outside = [];
    foreach ($storage->loadMultiple($ids) as $appointment) {
      $start = $this->fromStorage((string) $appointment->get('field_start')->value);
      $end = $this->fromStorage((string) $appointment->get('field_end')->value);
      $inBlock = FALSE;
      foreach ($this->workingBlocks($doctor, $start->setTime(0, 0)) as [$from, $to]) {
        if ($from <= $start && $end <= $to) {
          $inBlock = TRUE;
          break;
        }
      }
      if (!$inBlock || $this->timeOffIntervals($doctor, $start, $end)) {
        $outside[] = $appointment;
      }
    }
    return $outside;
  }

  /**
   * Slots defined by the weekly schedule for the day, before any filtering.
   *
   * Nothing is removed here: past, booked and time-off slots are all included.
   * The calendar list shows them with their state; freeSlots() filters them.
   *
   * @return array
   *   [start, end] pairs of \DateTimeImmutable, keyed by "H:i".
   */
  public function scheduleSlots(NodeInterface $doctor, \DateTimeImmutable $dayStart): array {
    $step = $this->slotMinutes($doctor);
    $slots = [];
    foreach ($this->workingBlocks($doctor, $dayStart) as [$from, $to]) {
      for ($cursor = $from; ($end = $cursor->modify("+{$step} minutes")) <= $to; $cursor = $end) {
        $slots[$cursor->format('H:i')] = [$cursor, $end];
      }
    }
    ksort($slots);
    return $slots;
  }

  /**
   * The doctor's working blocks (from the weekly schedule) on one day.
   *
   * @return array
   *   List of [from, until] pairs of \DateTimeImmutable.
   */
  public function workingBlocks(NodeInterface $doctor, \DateTimeImmutable $dayStart): array {
    if (!$doctor->hasField('field_schedule')) {
      return [];
    }
    $isoDay = (int) $dayStart->format('N');
    $blocks = [];
    foreach ($doctor->get('field_schedule')->referencedEntities() as $block) {
      if ((int) $block->get('field_day')->value !== $isoDay) {
        continue;
      }
      $from = $this->atTime($dayStart, (string) $block->get('field_start_time')->value);
      $to = $this->atTime($dayStart, (string) $block->get('field_end_time')->value);
      if ($from && $to) {
        $blocks[] = [$from, $to];
      }
    }
    return $blocks;
  }

  /**
   * Sets the time of day from an "H:i" string, or NULL if malformed.
   */
  protected function atTime(\DateTimeImmutable $dayStart, string $time): ?\DateTimeImmutable {
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
      return NULL;
    }
    return $dayStart->setTime((int) $m[1], (int) $m[2]);
  }

  /**
   * Intervals taken by active appointments overlapping [$from, $to).
   *
   * @return array
   *   List of [start, end] pairs of \DateTimeImmutable.
   */
  protected function bookedIntervals(NodeInterface $doctor, \DateTimeInterface $from, \DateTimeInterface $to): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $intervals = [];
    foreach ($storage->loadMultiple($this->overlappingAppointmentIds($doctor, $from, $to)) as $appointment) {
      $intervals[] = [
        $this->fromStorage((string) $appointment->get('field_start')->value),
        $this->fromStorage((string) $appointment->get('field_end')->value),
      ];
    }
    return $intervals;
  }

  /**
   * IDs of non-cancelled appointments of the doctor overlapping the interval.
   *
   * Same parameters as hasConflict(), with $from/$to as the interval.
   *
   * @return array
   *   Node IDs.
   */
  protected function overlappingAppointmentIds(NodeInterface $doctor, \DateTimeInterface $from, \DateTimeInterface $to, int|string|null $excludeNid = NULL): array {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appointment')
      ->condition('field_doctor', $doctor->id())
      ->condition('field_status', AppointmentStatus::Cancelled->value, '<>')
      ->condition('field_start', $this->toStorage($to), '<')
      ->condition('field_end', $this->toStorage($from), '>');
    if ($excludeNid) {
      $query->condition('nid', $excludeNid, '<>');
    }
    return $query->execute();
  }

  /**
   * Intervals the doctor is on time off, overlapping [$from, $to).
   *
   * @return array
   *   List of [start, end] pairs of \DateTimeImmutable.
   */
  public function timeOffIntervals(NodeInterface $doctor, \DateTimeInterface $from, \DateTimeInterface $to): array {
    if (!$doctor->hasField('field_time_off')) {
      return [];
    }
    $intervals = [];
    foreach ($doctor->get('field_time_off')->referencedEntities() as $block) {
      $start = (string) $block->get('field_off_start')->value;
      $end = (string) $block->get('field_off_end')->value;
      if ($start === '' || $end === '') {
        continue;
      }
      $interval = [$this->fromStorage($start), $this->fromStorage($end)];
      if ($interval[0] < $to && $interval[1] > $from) {
        $intervals[] = $interval;
      }
    }
    return $intervals;
  }

}
