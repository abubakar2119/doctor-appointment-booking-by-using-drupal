<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\doctor_booking\Controller\BookingController;
use Drupal\doctor_booking\Form\BookingForm;
use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the patient booking list and the confirmation step.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class BookingPageTest extends DoctorBookingKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The calendar builder service.
   */
  protected function builder() {
    return $this->container->get('doctor_booking.calendar_builder');
  }

  /**
   * The slot generator service.
   */
  protected function slots() {
    return $this->container->get('doctor_booking.slot_generator');
  }

  /**
   * Tests every upcoming slot is listed, free or taken.
   */
  public function testDaySlotsMarkFreeAndTakenSlots(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 30));

    $slots = $this->slots()->daySlots($doctor, $monday->setTime(15, 20));
    $this->assertSame(['09:00', '09:30', '10:00', '10:30'], array_map(fn($s) => $s['start']->format('H:i'), $slots));
    $this->assertSame(['09:30', '10:00', '10:30', '11:00'], array_map(fn($s) => $s['end']->format('H:i'), $slots));
    $this->assertSame([TRUE, FALSE, TRUE, TRUE], array_column($slots, 'free'));
    $this->assertSame([], $this->slots()->daySlots($doctor, $monday->modify('+1 day')), 'no schedule on Tuesday');
  }

  /**
   * Tests slots inside the minimum notice are listed but not bookable.
   */
  public function testSlotsInsideTheMinimumNoticeAreTaken(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:00']]);
    // The Monday is at least 9 days away; ask for 30 days of notice.
    $this->config('doctor_booking.settings')->set('min_notice_hours', 720)->save();

    $slots = $this->slots()->daySlots($doctor, $monday);
    $this->assertCount(2, $slots);
    $this->assertSame([FALSE, FALSE], array_column($slots, 'free'));
    $this->assertSame([], $this->slots()->freeSlots($doctor, $monday));
  }

  /**
   * Tests slots that already started or lie beyond the window are left out.
   */
  public function testDaySlotsLeaveOutThePastAndTheFarFuture(): void {
    $doctor = $this->createAlwaysOpenDoctor();
    $now = $this->slots()->now();

    $this->assertSame([], $this->slots()->daySlots($doctor, $now->modify('-3 days')));
    $this->assertSame([], $this->slots()->daySlots($doctor, $now->modify('+90 days')));

    foreach ($this->slots()->daySlots($doctor, $now) as $slot) {
      $this->assertGreaterThan($now, $slot['start'], 'a slot that already started is not offered');
    }
  }

  /**
   * Tests the week list is clamped to the booking window.
   */
  public function testBookingWeekIsClampedToTheBookingWindow(): void {
    $doctor = $this->createAlwaysOpenDoctor();
    $thisWeek = $this->builder()->weekStart($this->slots()->now());
    $lastWeek = $this->builder()->weekStart($this->slots()->latestBookable());

    $past = $this->builder()->bookingWeek($doctor, $this->slots()->now()->modify('-30 days'));
    $this->assertSame($thisWeek->format('Y-m-d'), $past['start']->format('Y-m-d'), 'never before the current week');
    $this->assertFalse($past['has_prev']);
    $this->assertTrue($past['has_next']);

    $middle = $this->builder()->bookingWeek($doctor, $thisWeek->modify('+14 days'));
    $this->assertSame($thisWeek->modify('+14 days')->format('Y-m-d'), $middle['start']->format('Y-m-d'));
    $this->assertSame($thisWeek->modify('+20 days')->format('Y-m-d'), $middle['end']->format('Y-m-d'));
    $this->assertTrue($middle['has_prev']);
    $this->assertTrue($middle['has_next']);

    $far = $this->builder()->bookingWeek($doctor, $this->slots()->now()->modify('+200 days'));
    $this->assertSame($lastWeek->format('Y-m-d'), $far['start']->format('Y-m-d'), 'never after the booking window');
    $this->assertTrue($far['has_prev']);
    $this->assertFalse($far['has_next']);
  }

  /**
   * Tests the rows of a booking week.
   */
  public function testBookingWeekRows(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:30'], [3, '14:00', '14:30']]);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 30));

    $week = $this->builder()->bookingWeek($doctor, $monday->modify('+4 days'));
    $this->assertSame($monday->format('Y-m-d'), $week['start']->format('Y-m-d'));
    $this->assertCount(2, $week['days'], 'days without slots are skipped');

    $day = $week['days'][0];
    $this->assertSame($monday->format('D, M j Y'), $day['heading']);
    $this->assertSame(2, $day['free']);
    $this->assertSame(['09:00', '09:30', '10:00'], array_column($day['rows'], 'time'));
    $this->assertSame(['09:00-09:30', '09:30-10:00', '10:00-10:30'], array_column($day['rows'], 'time_range'));
    $this->assertSame([TRUE, FALSE, TRUE], array_column($day['rows'], 'free'));
    $this->assertSame([1, 0, 1], array_column($day['rows'], 'available'));
    $this->assertSame([1, 1, 1], array_column($day['rows'], 'total'));
    $this->assertSame($monday->modify('+2 days')->format('Y-m-d'), $week['days'][1]['date']);

    // Nothing in the data says who took the slot.
    $this->assertStringNotContainsString('sara', serialize($week));
  }

  /**
   * Tests the date parser used by the URLs.
   */
  public function testParseDay(): void {
    $this->assertSame('2026-12-23', $this->builder()->parseDay('2026-12-23')->format('Y-m-d'));
    foreach ([NULL, '', 'tomorrow', '2026-02-31', '23-12-2026', '1066-10-14', '9999-01-01', ['2026-12-23']] as $bad) {
      $this->assertNull($this->builder()->parseDay($bad), var_export($bad, TRUE));
    }
  }

  /**
   * Tests the booking page lists the week with Book links on free slots only.
   */
  public function testBookingPageListsSlotsWithBookLinks(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:30']]);
    $omar = $this->createUser('omar', ['patient']);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $omar, $monday->setTime(9, 30));
    $this->container->get('current_user')->setAccount($sara);

    $build = $this->book(['date' => $monday->format('Y-m-d')], $doctor);
    $this->assertSame('doctor_booking_slots', $build['#theme']);
    $this->assertContains('doctor_booking/calendar', $build['#attached']['library']);
    $this->assertSame(30, $build['#slot_minutes']);
    $this->assertSame('Asia/Karachi', $build['#timezone']);

    $rows = $build['#week']['days'][0]['rows'];
    $this->assertSame([TRUE, FALSE, TRUE], array_column($rows, 'free'));
    $query = [];
    parse_str((string) parse_url($rows[0]['url'], PHP_URL_QUERY), $query);
    $this->assertSame(['date' => $monday->format('Y-m-d'), 'time' => '09:00'], $query);
    $this->assertSame('/doctor/' . $doctor->id() . '/book', parse_url($rows[0]['url'], PHP_URL_PATH));
    $this->assertArrayNotHasKey('url', $rows[1], 'a taken slot has no Book link');

    // Week navigation stays inside the booking window.
    $this->assertSame('/doctor/' . $doctor->id() . '/book?date=' . $monday->modify('-7 days')->format('Y-m-d'), $build['#nav']['prev']);
    $this->assertSame('/doctor/' . $doctor->id() . '/book?date=' . $monday->modify('+7 days')->format('Y-m-d'), $build['#nav']['next']);
    $this->assertSame('/doctor/' . $doctor->id() . '/book', $build['#nav']['today']);

    $default = $this->book([], $doctor);
    $this->assertNull($default['#nav']['prev'], 'the current week has no earlier week');
    $this->assertNotNull($default['#nav']['next']);
  }

  /**
   * Tests the booking page renders like the doctor list, with escaped text.
   */
  public function testBookingPageRendering(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:30']]);
    $doctor->set('field_clinic', '<b>City</b> Clinic & Co')->save();
    $omar = $this->createUser('omar', ['patient']);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $omar, $monday->setTime(9, 30));
    $this->container->get('current_user')->setAccount($sara);

    $build = $this->book(['date' => $monday->format('Y-m-d')], $doctor);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('dbk-cal--booking', $html);
    $this->assertStringContainsString($monday->format('D, M j Y'), $html);
    $this->assertStringContainsString('Slots Available', $html);
    $this->assertStringContainsString('09:30-10:00', $html);
    $this->assertSame(2, substr_count($html, '>Book<'), 'two free slots have a Book button');
    $this->assertSame(1, substr_count($html, 'No Slots Available'), 'the taken slot says so');
    $this->assertSame(2, substr_count($html, '1/1'));
    $this->assertSame(1, substr_count($html, '0/1'));
    $this->assertStringContainsString('Appointment length: 30 minutes', $html);
    $this->assertStringContainsString('Times are shown in Asia/Karachi.', $html);
    $this->assertStringNotContainsString('omar', $html, 'who took a slot is not shown');
    $this->assertStringNotContainsString('<b>City</b>', $html, 'the clinic name is escaped');
    $this->assertStringContainsString('&lt;b&gt;City&lt;/b&gt; Clinic &amp; Co', $html);
    // The first week cannot go back.
    $first = $this->book([], $doctor);
    $this->assertStringContainsString('is-disabled', (string) $this->container->get('renderer')->renderInIsolation($first));
  }

  /**
   * Tests a week without slots says so.
   */
  public function testBookingPageWithoutSlots(): void {
    $doctor = $this->createDoctor([]);
    $this->container->get('current_user')->setAccount($this->createUser('sara', ['patient']));

    $build = $this->book([], $doctor);
    $this->assertSame([], $build['#week']['days']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('no times to book in this week', $html);
    $this->assertStringNotContainsString('dbk-agenda__table', $html);
  }

  /**
   * Tests the cache settings: fresh after every booking, short-lived.
   */
  public function testBookingPageCacheability(): void {
    $doctor = $this->createAlwaysOpenDoctor();
    $this->container->get('current_user')->setAccount($this->createUser('sara', ['patient']));

    $build = $this->book([], $doctor);
    $this->assertContains('url.query_args', $build['#cache']['contexts']);
    $this->assertContains('node_list:appointment', $build['#cache']['tags']);
    $this->assertContains('node:' . $doctor->id(), $build['#cache']['tags']);
    $this->assertContains('config:doctor_booking.settings', $build['#cache']['tags']);
    $this->assertLessThanOrEqual(60, $build['#cache']['max-age']);
  }

  /**
   * Tests choosing a free slot opens the confirmation form for exactly it.
   */
  public function testChosenSlotOpensTheConfirmationForm(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $doctor->set('field_clinic', 'City Clinic')->save();
    $this->container->get('current_user')->setAccount($this->createUser('sara', ['patient']));

    $build = $this->book(['date' => $monday->format('Y-m-d'), 'time' => '10:00'], $doctor);
    $this->assertSame('doctor_booking_booking_form', $build['#form_id']);
    $this->assertArrayHasKey('reason', $build);
    $this->assertArrayNotHasKey('date', $build, 'the date picker is gone');
    $this->assertArrayNotHasKey('slots', $build);

    $items = array_map('strval', $build['info']['#items']);
    $this->assertContains('Doctor: Dr. Test', $items);
    $this->assertContains('When: ' . $monday->format('l, j F Y') . ', 10:00 AM - 10:30 AM', $items);
    $this->assertContains('Clinic: City Clinic', $items);
    $this->assertSame('Book appointment', (string) $build['actions']['submit']['#value']);

    $back = $build['actions']['back']['#url'];
    $this->assertSame('doctor_booking.book', $back->getRouteName());
    $this->assertSame(['date' => $monday->format('Y-m-d')], $back->getOption('query'));
  }

  /**
   * Tests an unavailable or malformed slot falls back to the list.
   */
  #[DataProvider('badSlotProvider')]
  public function testUnavailableSlotFallsBackToTheList(string $when, mixed $time): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $omar = $this->createUser('omar', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $omar, $monday->setTime(9, 30));
    $this->container->get('current_user')->setAccount($this->createUser('sara', ['patient']));
    $this->container->get('messenger')->deleteAll();

    $date = match ($when) {
      'monday' => $monday->format('Y-m-d'),
      'past' => $this->slots()->now()->modify('-3 days')->format('Y-m-d'),
      'tuesday' => $monday->modify('+1 day')->format('Y-m-d'),
      'array' => ['x'],
      default => $when,
    };
    $build = $this->book(['date' => $date, 'time' => $time], $doctor);

    $this->assertSame('doctor_booking_slots', $build['#theme']);
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('no longer available', (string) $warnings[0]);
  }

  /**
   * Slots that cannot be booked: [date kind, time].
   */
  public static function badSlotProvider(): array {
    return [
      'taken by someone else' => ['monday', '09:30'],
      'not a slot start' => ['monday', '09:15'],
      'outside the schedule' => ['monday', '15:00'],
      'a day without schedule' => ['tuesday', '09:00'],
      'in the past' => ['past', '09:00'],
      'bad time' => ['monday', '25:99'],
      'bad time text' => ['monday', '<script>'],
      'time as array' => ['monday', ['09:00']],
      'bad date' => ['2026-02-31', '09:00'],
      'date as array' => ['array', '09:00'],
      'no date' => ['', '09:00'],
    ];
  }

  /**
   * Tests visitors who are not logged in are sent to log in and then back.
   */
  public function testAnonymousVisitorsLogInAndComeBackToTheSlot(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $uri = '/doctor/' . $doctor->id() . '/book?date=' . $monday->format('Y-m-d') . '&time=09%3A00';
    $response = $this->container->get('class_resolver')->getInstanceFromDefinition(BookingController::class)
      ->book(Request::create($uri), $doctor);

    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertStringContainsString('/user/login', $response->getTargetUrl());
    $query = [];
    parse_str((string) parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
    $this->assertSame($uri, $query['destination']);
  }

  /**
   * Tests only published doctor profiles can be booked.
   */
  public function testBookAccessNeedsPublishedDoctor(): void {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(BookingController::class);
    $sara = $this->createUser('sara', ['patient']);
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);

    $this->assertTrue($controller->bookAccess($sara, $doctor)->isAllowed());
    $this->assertTrue($controller->bookAccess(new AnonymousUserSession(), $doctor)->isAllowed());

    $doctor->setUnpublished()->save();
    $this->assertFalse($controller->bookAccess($sara, $doctor)->isAllowed());

    $other = Node::create(['type' => 'appointment', 'title' => 'x']);
    $this->assertFalse($controller->bookAccess($sara, $other)->isAllowed());
  }

  /**
   * Tests confirming books the chosen slot with the reason, for the patient.
   */
  public function testConfirmingBooksTheSlot(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('messenger')->deleteAll();

    $form_state = $this->submitBooking($doctor, $sara, $monday->setTime(10, 0), "  Sore throat \n");

    $this->assertSame([], $form_state->getErrors());
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('status'));

    $appointments = Node::loadMultiple($this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(FALSE)->condition('type', 'appointment')->execute());
    $this->assertCount(1, $appointments);
    $appointment = reset($appointments);
    $this->assertEquals($sara->id(), $appointment->get('field_patient')->target_id);
    $this->assertEquals($doctor->id(), $appointment->get('field_doctor')->target_id);
    $this->assertSame('pending', $appointment->get('field_status')->value);
    $this->assertSame('Sore throat', $appointment->get('field_reason')->value);
    $this->assertSame($monday->setTime(10, 0)->getTimestamp(), $this->slots()->fromStorage($appointment->get('field_start')->value)->getTimestamp());
    $this->assertSame($monday->setTime(10, 30)->getTimestamp(), $this->slots()->fromStorage($appointment->get('field_end')->value)->getTimestamp());

    // After confirming, the patient lands on their appointments. (The form
    // builder drops the redirect of programmed submissions, so the submit
    // handler is called directly for it.)
    $redirect = $this->submitHandler($doctor, $sara, $monday->setTime(10, 30))->getRedirect();
    $this->assertSame('view.my_appointments.page_1', $redirect->getRouteName());
  }

  /**
   * Tests a slot taken meanwhile is refused and the patient is sent back.
   */
  public function testConfirmingTakenSlotIsRefused(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    // Sara opened the form for 10:00; before it is confirmed, Omar takes it.
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $omar, $monday->setTime(10, 0));
    $this->container->get('messenger')->deleteAll();

    $form_state = $this->submitBooking($doctor, $sara, $monday->setTime(10, 0), '');
    $this->assertSame([], $form_state->getErrors());
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('error'));
    $this->assertCount(0, $this->container->get('messenger')->messagesByType('status'));

    // The patient goes back to the list of that week to pick another time.
    $redirect = $this->submitHandler($doctor, $sara, $monday->setTime(10, 0))->getRedirect();
    $this->assertSame('doctor_booking.book', $redirect->getRouteName());
    $this->assertSame(['date' => $monday->format('Y-m-d')], $redirect->getOption('query'));

    $ids = $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(FALSE)->condition('type', 'appointment')->execute();
    $this->assertCount(1, $ids, 'only Omar has the slot');
  }

  /**
   * Runs the booking controller with the given query values.
   *
   * @return array|\Symfony\Component\HttpFoundation\RedirectResponse
   *   The render array, or a redirect.
   */
  protected function book(array $query, $doctor): array|RedirectResponse {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(BookingController::class);
    return $controller->book(Request::create('/doctor/' . $doctor->id() . '/book', 'GET', $query), $doctor);
  }

  /**
   * Calls the submit handler of the confirmation form directly.
   *
   * Unlike a programmed submission, this keeps the redirect for inspection.
   */
  protected function submitHandler($doctor, $account, \DateTimeImmutable $start): FormState {
    $this->container->get('current_user')->setAccount($account);
    $form_state = new FormState();
    $form_state->set('doctor_nid', $doctor->id());
    $form_state->set('start', $start->getTimestamp());
    $form_state->setValue('reason', '');
    $form = [];
    BookingForm::create($this->container)->submitForm($form, $form_state);
    return $form_state;
  }

  /**
   * Submits the confirmation form as the given patient.
   */
  protected function submitBooking($doctor, $account, \DateTimeImmutable $start, string $reason): FormState {
    $this->container->get('current_user')->setAccount($account);
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$doctor, $start]);
    $form_state->setValues(['reason' => $reason]);
    $this->container->get('form_builder')->submitForm(BookingForm::class, $form_state);
    return $form_state;
  }

}
