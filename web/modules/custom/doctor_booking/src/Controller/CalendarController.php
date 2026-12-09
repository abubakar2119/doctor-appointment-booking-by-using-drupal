<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\doctor_booking\AppointmentStatus;
use Drupal\doctor_booking\CalendarBuilder;
use Drupal\doctor_booking\DoctorLocator;
use Drupal\doctor_booking\SlotGenerator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The doctor's calendar: /doctor-calendar?mode=list|week|month&date=YYYY-MM-DD.
 *
 * The slot list is the default view.
 */
class CalendarController extends ControllerBase {

  public function __construct(
    protected DoctorLocator $doctorLocator,
    protected CalendarBuilder $calendarBuilder,
    protected SlotGenerator $slots,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('doctor_booking.doctor_locator'),
      $container->get('doctor_booking.calendar_builder'),
      $container->get('doctor_booking.slot_generator'),
    );
  }

  /**
   * Shows the calendar of the logged-in doctor.
   */
  public function calendar(Request $request): array|RedirectResponse {
    $doctor = $this->doctorLocator->forAccount($this->currentUser());
    if (!$doctor) {
      $this->messenger()->addWarning($this->t('No doctor profile is linked to your account yet. Please ask reception to link it.'));
      return new RedirectResponse(Url::fromRoute('view.doctor_dashboard.page_1')->toString());
    }

    // all() instead of get(): a tampered "?date[]=x" is ignored, not a 400.
    $query = $request->query->all();
    $mode = in_array($query['mode'] ?? NULL, ['week', 'month'], TRUE) ? $query['mode'] : 'list';
    $today = $this->slots->now()->setTime(0, 0);
    $date = $this->parseDate($query['date'] ?? NULL) ?? $today;
    // Appointment links bring the doctor back to exactly this view. Built from
    // the parsed values, never from the raw query string.
    $destination = $this->link($mode, $date->format('Y-m-d'));

    $build = [
      '#theme' => 'doctor_booking_calendar',
      '#mode' => $mode,
      '#doctor' => $doctor->label(),
      '#timezone' => $this->slots->getClinicTimeZone()->getName(),
      '#legend' => array_map(fn(AppointmentStatus $s) => ['status' => $s->value, 'label' => $s->label()], [
        AppointmentStatus::Pending,
        AppointmentStatus::Confirmed,
        AppointmentStatus::Completed,
        AppointmentStatus::NoShow,
      ]),
      '#attached' => ['library' => ['doctor_booking/calendar']],
      '#cache' => [
        'contexts' => ['user', 'url.query_args'],
        'tags' => ['node_list:appointment', 'node:' . $doctor->id()],
        // "Today" is highlighted, so do not keep the page for long.
        'max-age' => 300,
      ],
    ];

    if ($mode === 'month') {
      $month = $this->calendarBuilder->month($doctor, $date, $destination);
      foreach ($month['weeks'] as &$week) {
        foreach ($week as &$cell) {
          $cell['url'] = $this->link('week', $cell['date']);
        }
      }
      unset($week, $cell);
      $build['#month'] = $month;
      $build['#period'] = $month['first']->format('F Y');
      $build['#nav'] = [
        'prev' => $this->link('month', $month['first']->modify('-1 month')->format('Y-m-d')),
        'next' => $this->link('month', $month['first']->modify('+1 month')->format('Y-m-d')),
        'today' => $this->link('month'),
      ];
    }
    else {
      // The list and the week grid show the same Monday-to-Sunday week.
      if ($mode === 'week') {
        $week = $this->calendarBuilder->week($doctor, $date, $destination);
        $build['#week'] = $week;
      }
      else {
        $week = $this->calendarBuilder->agenda($doctor, $date, $destination);
        $build['#agenda'] = $week;
      }
      $build['#period'] = $week['start']->format('j M') . ' - ' . $week['end']->format('j M Y');
      $build['#nav'] = [
        'prev' => $this->link($mode, $week['start']->modify('-7 days')->format('Y-m-d')),
        'next' => $this->link($mode, $week['start']->modify('+7 days')->format('Y-m-d')),
        'today' => $this->link($mode),
      ];
    }
    $build['#nav'] += [
      'list' => $this->link('list', $date->format('Y-m-d')),
      'week' => $this->link('week', $date->format('Y-m-d')),
      'month' => $this->link('month', $date->format('Y-m-d')),
    ];
    return $build;
  }

  /**
   * A calendar URL for a mode and (optionally) a date.
   */
  protected function link(string $mode, ?string $date = NULL): string {
    $query = ['mode' => $mode];
    if ($date !== NULL) {
      $query['date'] = $date;
    }
    return Url::fromRoute('doctor_booking.calendar', [], ['query' => $query])->toString();
  }

  /**
   * Parses a "Y-m-d" query value; anything else (or a silly year) is ignored.
   */
  protected function parseDate(mixed $value): ?\DateTimeImmutable {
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

}
