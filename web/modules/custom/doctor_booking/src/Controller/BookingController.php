<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\CalendarBuilder;
use Drupal\doctor_booking\Form\BookingForm;
use Drupal\doctor_booking\SlotGenerator;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Booking entry points: /doctor/{node}/book and the cancel access check.
 *
 * /doctor/{node}/book?date=YYYY-MM-DD shows the free slots of that week, each
 * with a Book button. A button leads to ?date=YYYY-MM-DD&time=HH:MM, the
 * confirmation form for that slot.
 */
class BookingController extends ControllerBase {

  public function __construct(
    protected BookingManager $bookingManager,
    protected SlotGenerator $slots,
    protected CalendarBuilder $calendarBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('doctor_booking.booking_manager'),
      $container->get('doctor_booking.slot_generator'),
      $container->get('doctor_booking.calendar_builder'),
    );
  }

  /**
   * Shows the slot list, or the confirmation form once a slot was chosen.
   *
   * Anonymous visitors are sent to log in first.
   */
  public function book(Request $request, NodeInterface $node): array|RedirectResponse {
    if ($this->currentUser()->isAnonymous()) {
      $this->messenger()->addStatus($this->t('Please log in or register to book an appointment.'));
      // Come back to the same slot after logging in.
      $login = Url::fromRoute('user.login', [], ['query' => ['destination' => $request->getRequestUri()]]);
      return new RedirectResponse($login->toString());
    }

    // all() instead of get(): a tampered "?date[]=x" is ignored, not a 400.
    $query = $request->query->all();
    $day = $this->calendarBuilder->parseDay($query['date'] ?? NULL);

    if (isset($query['time'])) {
      $start = $day ? $this->parseStart($day, $query['time']) : NULL;
      // The slot is checked again here and once more when booking: it may have
      // been taken, or have passed, since the list was shown.
      if ($start && $this->slots->isBookable($node, $start)) {
        return $this->formBuilder()->getForm(BookingForm::class, $node, $start);
      }
      $this->messenger()->addWarning($this->t('That time is no longer available. Please choose another one.'));
    }

    return $this->slotList($node, $day ?? $this->slots->now());
  }

  /**
   * Title callback of the booking page.
   */
  public function bookTitle(NodeInterface $node): string {
    return (string) $this->t('Book an appointment with @doctor', ['@doctor' => $node->label()]);
  }

  /**
   * Only published doctor profiles can be booked, by users allowed to book.
   */
  public function bookAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    $isDoctor = $node->bundle() === 'doctor' && $node->isPublished();
    // Anonymous users pass here and are redirected to the login form.
    $mayBook = $account->isAnonymous() || $account->hasPermission('book appointments');
    return AccessResult::allowedIf($isDoctor && $mayBook)
      ->addCacheableDependency($node)
      ->cachePerPermissions();
  }

  /**
   * Cancel link access: own appointment, doctor or staff; rules in the manager.
   */
  public function cancelAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    return AccessResult::allowedIf($this->bookingManager->canCancel($node, $account))
      ->addCacheableDependency($node)
      ->cachePerUser()
      ->cachePerPermissions()
      // Depends on the current time (cut-off hours): do not cache for long.
      ->setCacheMaxAge(60);
  }

  /**
   * Builds the week list of slots with a Book button on every free one.
   */
  protected function slotList(NodeInterface $doctor, \DateTimeImmutable $date): array {
    $week = $this->calendarBuilder->bookingWeek($doctor, $date);
    foreach ($week['days'] as $d => $day) {
      foreach ($day['rows'] as $r => $row) {
        if ($row['free']) {
          $query = ['date' => $day['date'], 'time' => $row['time']];
          $week['days'][$d]['rows'][$r]['url'] = $this->bookUrl($doctor, $query);
        }
      }
    }

    return [
      '#theme' => 'doctor_booking_slots',
      '#period' => $week['start']->format('j M') . ' - ' . $week['end']->format('j M Y'),
      '#week' => $week,
      '#nav' => [
        'prev' => $week['has_prev'] ? $this->weekUrl($doctor, $week['start']->modify('-7 days')) : NULL,
        'next' => $week['has_next'] ? $this->weekUrl($doctor, $week['start']->modify('+7 days')) : NULL,
        'today' => $this->bookUrl($doctor),
      ],
      '#clinic' => $doctor->get('field_clinic')->value,
      '#fee' => $doctor->get('field_fee')->value,
      '#slot_minutes' => $this->slots->slotMinutes($doctor),
      '#timezone' => $this->slots->getClinicTimeZone()->getName(),
      '#attached' => ['library' => ['doctor_booking/calendar']],
      '#cache' => [
        'contexts' => ['url.query_args'],
        'tags' => [
          'node_list:appointment',
          'node:' . $doctor->id(),
          'config:doctor_booking.settings',
          'config:system.date',
        ],
        // Free slots depend on the clock (minimum notice, slots that start).
        'max-age' => 60,
      ],
    ];
  }

  /**
   * The booking page URL of the week containing a day.
   */
  protected function weekUrl(NodeInterface $doctor, \DateTimeImmutable $day): string {
    return $this->bookUrl($doctor, ['date' => $day->format('Y-m-d')]);
  }

  /**
   * A booking page URL, optionally with query values.
   */
  protected function bookUrl(NodeInterface $doctor, array $query = []): string {
    return Url::fromRoute('doctor_booking.book', ['node' => $doctor->id()], ['query' => $query])->toString();
  }

  /**
   * The slot start from a day and an "HH:MM" query value, or NULL if invalid.
   */
  protected function parseStart(\DateTimeImmutable $day, mixed $time): ?\DateTimeImmutable {
    if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
      return NULL;
    }
    $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day->format('Y-m-d') . ' ' . $time, $this->slots->getClinicTimeZone());
    return $start ?: NULL;
  }

}
