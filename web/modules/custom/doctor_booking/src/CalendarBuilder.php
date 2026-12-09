<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Builds the data behind the doctor calendar and the patient booking list.
 *
 * Pure data: the template and CSS decide how it looks. Everything is in the
 * clinic time zone. Cancelled appointments are left out because they no longer
 * occupy the calendar.
 *
 * Appointments are loaded with an access check, so node grants apply here as
 * well: whoever views the calendar only ever sees appointments they could open.
 */
class CalendarBuilder {

  /**
   * The week grid always shows at least these hours.
   */
  const DEFAULT_GRID_START = 8 * 60;
  const DEFAULT_GRID_END = 18 * 60;

  /**
   * Appointments shown per day in the month overview before "+N more".
   */
  const MONTH_CHIPS = 3;

  public function __construct(
    protected SlotGenerator $slots,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The Monday of the week containing the given day, at 00:00 clinic time.
   */
  public function weekStart(\DateTimeInterface $day): \DateTimeImmutable {
    $day = \DateTimeImmutable::createFromInterface($day)
      ->setTimezone($this->slots->getClinicTimeZone())
      ->setTime(0, 0);
    return $day->modify('-' . ((int) $day->format('N') - 1) . ' days');
  }

  /**
   * Parses a "Y-m-d" value from a URL; anything else (or a silly year) is NULL.
   *
   * @param mixed $value
   *   The raw value, which may be an array when the URL was tampered with.
   */
  public function parseDay(mixed $value): ?\DateTimeImmutable {
    if (!is_string($value)) {
      return NULL;
    }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->slots->getClinicTimeZone());
    $errors = \DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
      return NULL;
    }
    $year = (int) $date->format('Y');
    return ($year >= 2000 && $year <= 2100) ? $date : NULL;
  }

  /**
   * Builds one week of a doctor's slots for the booking list (patients).
   *
   * Like agenda(), but for someone who wants to book: every slot that has not
   * started yet is a row, and a row is either free (bookable) or taken. Who
   * took a slot is never exposed. The week is clamped to the booking window:
   * not before the current week, not after the last bookable day.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $anyDay
   *   Any day of the wanted week.
   *
   * @return array
   *   Keys: "start" and "end" (first and last day of the week), "has_prev" and
   *   "has_next" (whether more weeks can be reached) and "days": the days that
   *   have slots, each with date, heading, is_today, free (number of free
   *   slots) and rows. A row has time ("H:i"), time_range, free (bool),
   *   available (0 or 1) and total (1).
   */
  public function bookingWeek(NodeInterface $doctor, \DateTimeInterface $anyDay): array {
    $now = $this->slots->now();
    $firstWeek = $this->weekStart($now);
    $lastWeek = $this->weekStart($this->slots->latestBookable());
    $start = $this->weekStart($anyDay);
    $start = max($firstWeek, min($start, $lastWeek));

    $days = [];
    for ($i = 0; $i < 7; $i++) {
      $day = $start->modify("+{$i} days");
      $rows = [];
      foreach ($this->slots->daySlots($doctor, $day) as $slot) {
        $rows[] = [
          'time' => $slot['start']->format('H:i'),
          'time_range' => $slot['start']->format('H:i') . '-' . $slot['end']->format('H:i'),
          'free' => $slot['free'],
          'available' => $slot['free'] ? 1 : 0,
          'total' => 1,
        ];
      }
      if (!$rows) {
        continue;
      }
      $days[] = [
        'date' => $day->format('Y-m-d'),
        'heading' => $day->format('D, M j Y'),
        'is_today' => $now->format('Y-m-d') === $day->format('Y-m-d'),
        'free' => count(array_filter($rows, fn(array $row) => $row['free'])),
        'rows' => $rows,
      ];
    }

    return [
      'start' => $start,
      'end' => $start->modify('+6 days'),
      'has_prev' => $start > $firstWeek,
      'has_next' => $start < $lastWeek,
      'days' => $days,
    ];
  }

  /**
   * Builds one week as a list: a table of time slots for each day.
   *
   * Every slot of the weekly schedule is a row, so free slots are visible too,
   * not only the booked ones. A slot holds one appointment, so "slots
   * available" is 1 (free) or 0 (booked or on time off). Slots that have
   * already passed without an appointment, and days without any rows, are
   * left out.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $anyDay
   *   Any day of the wanted week.
   * @param string $destination
   *   Where appointment links should return to after editing.
   *
   * @return array
   *   Keys: "start" and "end" (first and last day of the week) and "days": the
   *   days that have rows, each with date, heading, is_today, free (number of
   *   free slots) and rows. A row has time_range, state (free, booked or
   *   off), available (0 or 1), total (1), outside (an appointment outside the
   *   working hours) and appointment (NULL or the appointment item).
   */
  public function agenda(NodeInterface $doctor, \DateTimeInterface $anyDay, string $destination = ''): array {
    $start = $this->weekStart($anyDay);
    $end = $start->modify('+7 days');
    $byDay = $this->appointmentsByDay($doctor, $start, $end, $destination);
    $now = $this->slots->now();

    $days = [];
    for ($i = 0; $i < 7; $i++) {
      $day = $start->modify("+{$i} days");
      $key = $day->format('Y-m-d');
      $rows = $this->agendaRows($doctor, $day, $byDay[$key] ?? [], $now);
      if (!$rows) {
        continue;
      }
      $days[] = [
        'date' => $key,
        'heading' => $day->format('D, M j Y'),
        'is_today' => $now->format('Y-m-d') === $key,
        'free' => count(array_filter($rows, fn(array $row) => $row['state'] === 'free')),
        'rows' => $rows,
      ];
    }

    return ['start' => $start, 'end' => $end->modify('-1 day'), 'days' => $days];
  }

  /**
   * The rows of one day in the list: schedule slots plus stray appointments.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeImmutable $day
   *   The day, at 00:00 clinic time.
   * @param array $appointments
   *   The day's appointment items, from appointmentsByDay().
   * @param \DateTimeImmutable $now
   *   The current moment.
   *
   * @return array
   *   Rows sorted by start time, see agenda().
   */
  protected function agendaRows(NodeInterface $doctor, \DateTimeImmutable $day, array $appointments, \DateTimeImmutable $now): array {
    $off = $this->slots->timeOffIntervals($doctor, $day, $day->modify('+1 day'));
    $rows = [];
    $placed = [];

    foreach ($this->slots->scheduleSlots($doctor, $day) as [$from, $to]) {
      $fromMin = $this->clock($from);
      $toMin = $this->clock($to, $day);

      $appointment = NULL;
      foreach ($appointments as $index => $candidate) {
        if ($candidate['start_min'] < $toMin && $candidate['end_min'] > $fromMin) {
          $appointment = $candidate;
          $placed[$index] = TRUE;
          break;
        }
      }

      // A slot that passed without a booking tells the doctor nothing; leaving
      // it out keeps today and past days short.
      if (!$appointment && $to <= $now) {
        continue;
      }

      $state = 'free';
      if ($appointment) {
        $state = 'booked';
      }
      elseif (array_filter($off, fn(array $o) => $o[0] < $to && $o[1] > $from)) {
        $state = 'off';
      }
      $rows[] = $this->agendaRow($fromMin, $from->format('H:i') . '-' . $to->format('H:i'), $state, $appointment);
    }

    // An appointment that fits no slot (the schedule changed after it was
    // booked) must still show up, or the doctor would not see the patient.
    foreach ($appointments as $index => $appointment) {
      if (!isset($placed[$index])) {
        $rows[] = $this->agendaRow($appointment['start_min'], $appointment['time_range'], 'booked', $appointment, TRUE);
      }
    }

    usort($rows, fn(array $a, array $b) => $a['sort'] <=> $b['sort']);
    return $rows;
  }

  /**
   * One row of the list.
   *
   * @param int $sort
   *   Minutes since midnight, to order the rows.
   * @param string $timeRange
   *   For example "09:00-09:30".
   * @param string $state
   *   One of free, booked or off.
   * @param array|null $appointment
   *   The appointment item of a booked row.
   * @param bool $outside
   *   TRUE for an appointment outside the working hours.
   */
  protected function agendaRow(int $sort, string $timeRange, string $state, ?array $appointment, bool $outside = FALSE): array {
    return [
      'sort' => $sort,
      'time_range' => $timeRange,
      'state' => $state,
      'available' => $state === 'free' ? 1 : 0,
      'total' => 1,
      'outside' => $outside,
      'appointment' => $appointment,
    ];
  }

  /**
   * Builds one week as a time grid.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $anyDay
   *   Any day of the wanted week.
   * @param string $destination
   *   Where appointment links should return to after editing.
   *
   * @return array
   *   Keys: "start" and "end" (first and last day), "grid" (start_min,
   *   end_min, span in minutes and the hour labels) and "days": seven items
   *   with date, label, day, is_today, working, off and appointments. Positions
   *   (top, height) are minutes from the top of the grid.
   */
  public function week(NodeInterface $doctor, \DateTimeInterface $anyDay, string $destination = ''): array {
    $start = $this->weekStart($anyDay);
    $end = $start->modify('+7 days');
    $byDay = $this->appointmentsByDay($doctor, $start, $end, $destination);
    $today = $this->slots->now()->format('Y-m-d');

    $rows = [];
    $min = self::DEFAULT_GRID_START;
    $max = self::DEFAULT_GRID_END;
    for ($i = 0; $i < 7; $i++) {
      $day = $start->modify("+{$i} days");
      $dayEnd = $day->modify('+1 day');
      $key = $day->format('Y-m-d');

      $working = [];
      foreach ($this->slots->workingBlocks($doctor, $day) as [$from, $to]) {
        $working[] = [$this->clock($from), $this->clock($to, $day)];
      }
      $off = [];
      foreach ($this->slots->timeOffIntervals($doctor, $day, $dayEnd) as [$from, $to]) {
        $off[] = [
          $from < $day ? 0 : $this->clock($from),
          $to >= $dayEnd ? 1440 : $this->clock($to),
        ];
      }
      $appointments = $byDay[$key] ?? [];

      // The grid must reach every working block and every appointment.
      $ranges = array_map(fn($a) => [$a['start_min'], $a['end_min']], $appointments);
      foreach (array_merge($working, $ranges) as [$from, $to]) {
        $min = min($min, $from);
        $max = max($max, $to);
      }
      $rows[] = [$day, $working, $off, $appointments, $today === $key];
    }

    // Whole hours, so the axis labels line up with the grid lines.
    $gridStart = max(0, intdiv($min, 60) * 60);
    $gridEnd = min(1440, (int) ceil($max / 60) * 60);
    $span = max(60, $gridEnd - $gridStart);

    $days = [];
    foreach ($rows as [$day, $working, $off, $appointments, $isToday]) {
      $days[] = [
        'date' => $day->format('Y-m-d'),
        'label' => $day->format('D'),
        'day' => (int) $day->format('j'),
        'is_today' => $isToday,
        'working' => array_map(fn($b) => $this->box($b[0], $b[1], $gridStart, $span), $working),
        'off' => array_map(fn($b) => $this->box($b[0], $b[1], $gridStart, $span), $off),
        'appointments' => array_map(function (array $a) use ($gridStart, $span) {
          return $a + $this->box($a['start_min'], $a['end_min'], $gridStart, $span);
        }, $appointments),
      ];
    }

    // One label per hour row, written at the row's top line; the closing line
    // of the grid gets none (it would hang below the grid).
    $hours = [];
    for ($m = $gridStart; $m < $gridEnd; $m += 60) {
      $hours[] = ['label' => sprintf('%02d:00', intdiv($m, 60) % 24), 'top' => $m - $gridStart];
    }

    return [
      'start' => $start,
      'end' => $end->modify('-1 day'),
      'grid' => ['start_min' => $gridStart, 'end_min' => $gridEnd, 'span' => $span, 'hours' => $hours],
      'days' => $days,
    ];
  }

  /**
   * Builds one month as a Monday-first grid of days.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   A "doctor" node.
   * @param \DateTimeInterface $anyDay
   *   Any day of the wanted month.
   * @param string $destination
   *   Where appointment links should return to after editing.
   *
   * @return array
   *   Keys: "first" (first day of the month), "weekdays" (column labels) and
   *   "weeks": rows of seven cells with date, day, in_month, is_today and
   *   appointments.
   */
  public function month(NodeInterface $doctor, \DateTimeInterface $anyDay, string $destination = ''): array {
    $first = \DateTimeImmutable::createFromInterface($anyDay)
      ->setTimezone($this->slots->getClinicTimeZone())
      ->modify('first day of this month')
      ->setTime(0, 0);
    $gridStart = $this->weekStart($first);
    $daysInMonth = (int) $first->format('t');
    $weekCount = (int) ceil((((int) $first->format('N') - 1) + $daysInMonth) / 7);
    $gridEnd = $gridStart->modify('+' . ($weekCount * 7) . ' days');

    $byDay = $this->appointmentsByDay($doctor, $gridStart, $gridEnd, $destination);
    $today = $this->slots->now()->format('Y-m-d');

    $weeks = [];
    for ($w = 0; $w < $weekCount; $w++) {
      $row = [];
      for ($d = 0; $d < 7; $d++) {
        $day = $gridStart->modify('+' . ($w * 7 + $d) . ' days');
        $key = $day->format('Y-m-d');
        $row[] = [
          'date' => $key,
          'day' => (int) $day->format('j'),
          'in_month' => $day->format('Y-m') === $first->format('Y-m'),
          'is_today' => $key === $today,
          'appointments' => $byDay[$key] ?? [],
        ];
      }
      $weeks[] = $row;
    }

    return [
      'first' => $first,
      'weekdays' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
      'weeks' => $weeks,
    ];
  }

  /**
   * Active appointments of the doctor in [$from, $to), grouped by clinic day.
   *
   * @return array
   *   Day ("Y-m-d") => list of appointment items, sorted by start time.
   */
  protected function appointmentsByDay(NodeInterface $doctor, \DateTimeImmutable $from, \DateTimeImmutable $to, string $destination): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'appointment')
      ->condition('field_doctor', $doctor->id())
      ->condition('field_status', AppointmentStatus::Cancelled->value, '<>')
      ->condition('field_start', $this->slots->toStorage($from), '>=')
      ->condition('field_start', $this->slots->toStorage($to), '<')
      ->sort('field_start')
      ->execute();

    $byDay = [];
    foreach ($storage->loadMultiple($ids) as $appointment) {
      if (!$appointment->access('view')) {
        continue;
      }
      $start = $this->slots->fromStorage((string) $appointment->get('field_start')->value);
      $end = $this->slots->fromStorage((string) $appointment->get('field_end')->value);
      $status = AppointmentStatus::tryFrom((string) $appointment->get('field_status')->value) ?? AppointmentStatus::Pending;
      $day = $start->setTime(0, 0);

      $byDay[$start->format('Y-m-d')][] = [
        'nid' => (int) $appointment->id(),
        'time' => $start->format('H:i'),
        'time_range' => $start->format('H:i') . '-' . $end->format('H:i'),
        'patient' => $appointment->get('field_patient')->entity?->getDisplayName() ?? '?',
        'status' => $status->value,
        'status_label' => $status->label(),
        'url' => $this->appointmentUrl($appointment, $destination),
        'start_min' => $this->clock($start),
        'end_min' => $this->clock($end, $day),
      ];
    }
    return $byDay;
  }

  /**
   * Where clicking an appointment goes.
   *
   * The edit form if the viewer may edit it, else the appointment page.
   */
  protected function appointmentUrl(NodeInterface $appointment, string $destination): string {
    if ($appointment->access('update')) {
      $options = $destination !== '' ? ['query' => ['destination' => $destination]] : [];
      return Url::fromRoute('entity.node.edit_form', ['node' => $appointment->id()], $options)->toString();
    }
    return Url::fromRoute('entity.node.canonical', ['node' => $appointment->id()])->toString();
  }

  /**
   * Minutes since midnight by the wall clock.
   *
   * @param \DateTimeImmutable $time
   *   The moment.
   * @param \DateTimeImmutable|null $day
   *   When given, a moment on or after the next midnight counts as 24:00 (end
   *   of day) instead of wrapping to 00:00.
   */
  protected function clock(\DateTimeImmutable $time, ?\DateTimeImmutable $day = NULL): int {
    if ($day && $time->format('Y-m-d') !== $day->format('Y-m-d')) {
      return 1440;
    }
    $minutes = (int) $time->format('G') * 60 + (int) $time->format('i');
    return ($day && $minutes === 0 && $time > $day) ? 1440 : $minutes;
  }

  /**
   * Position of a [from, to) range inside the grid, clipped to it.
   *
   * @return array
   *   Keys "top" and "height", in minutes.
   */
  protected function box(int $from, int $to, int $gridStart, int $span): array {
    $top = max(0, $from - $gridStart);
    $bottom = min($span, $to - $gridStart);
    return ['top' => $top, 'height' => max(0, $bottom - $top)];
  }

}
