<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\doctor_booking\Controller\CalendarController;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the doctor calendar: data, access, controller and rendering.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class CalendarTest extends DoctorBookingKernelTestBase {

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
   * Tests any day maps to the Monday of its week, at midnight clinic time.
   */
  public function testWeekStartIsMondayAtMidnight(): void {
    $tz = new \DateTimeZone('Asia/Karachi');
    foreach (['2026-12-21 00:00', '2026-12-23 15:45', '2026-12-27 23:59'] as $day) {
      $start = $this->builder()->weekStart(new \DateTimeImmutable($day, $tz));
      $this->assertSame('2026-12-21 00:00', $start->format('Y-m-d H:i'), $day);
    }
    // A UTC moment late on Sunday is already Monday in the clinic (UTC+5).
    $start = $this->builder()->weekStart(new \DateTimeImmutable('2026-12-27 20:00', new \DateTimeZone('UTC')));
    $this->assertSame('2026-12-28', $start->format('Y-m-d'));
  }

  /**
   * Tests working hours become boxes in minutes from the top of the grid.
   */
  public function testWeekGridPositionsWorkingHours(): void {
    $doctor = $this->createDoctor([[1, '09:00', '12:00'], [2, '13:00', '17:30']]);
    $week = $this->builder()->week($doctor, $this->futureMonday()->modify('+2 days'));

    // Default grid is 08:00-18:00.
    $this->assertSame(480, $week['grid']['start_min']);
    $this->assertSame(1080, $week['grid']['end_min']);
    $this->assertSame(600, $week['grid']['span']);
    $this->assertSame('08:00', $week['grid']['hours'][0]['label']);
    $this->assertSame('17:00', end($week['grid']['hours'])['label']);
    $this->assertCount(10, $week['grid']['hours']);

    $this->assertCount(7, $week['days']);
    $this->assertSame($this->futureMonday()->format('Y-m-d'), $week['days'][0]['date']);
    $this->assertSame('Mon', $week['days'][0]['label']);
    $this->assertSame('Sun', $week['days'][6]['label']);
    $this->assertSame($this->futureMonday()->modify('+6 days')->format('Y-m-d'), $week['end']->format('Y-m-d'));

    $this->assertSame([['top' => 60, 'height' => 180]], $week['days'][0]['working']);
    $this->assertSame([['top' => 300, 'height' => 270]], $week['days'][1]['working']);
    $this->assertSame([], $week['days'][2]['working'], 'no schedule on Wednesday');
  }

  /**
   * Tests the grid grows to fit early or late hours, in whole hours.
   */
  public function testGridGrowsToFitWorkingHoursAndAppointments(): void {
    $doctor = $this->createDoctor([[1, '06:30', '20:00']]);
    $week = $this->builder()->week($doctor, $this->futureMonday());
    $this->assertSame(360, $week['grid']['start_min'], 'floor to 06:00');
    $this->assertSame(1200, $week['grid']['end_min']);
    $this->assertSame(840, $week['grid']['span']);
    // 06:30 is 30 minutes below the top of the grid.
    $this->assertSame([['top' => 30, 'height' => 810]], $week['days'][0]['working']);

    // An appointment outside the working hours is still shown, so the grid
    // reaches it (07:15 is stored directly; booking would refuse it).
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $staff = $this->createUser('reception', ['receptionist']);
    $sara = $this->createUser('sara', ['patient']);
    $slots = $this->container->get('doctor_booking.slot_generator');
    $start = $this->futureMonday()->setTime(7, 15);
    Node::create([
      'type' => 'appointment',
      'title' => 'Early',
      'field_doctor' => $doctor->id(),
      'field_patient' => $sara->id(),
      'field_start' => $slots->toStorage($start),
      'field_end' => $slots->toStorage($start->modify('+30 minutes')),
      'field_status' => 'confirmed',
    ])->save();
    $this->container->get('current_user')->setAccount($staff);
    $week = $this->builder()->week($doctor, $this->futureMonday());
    $this->assertSame(420, $week['grid']['start_min']);
    $this->assertSame(['07:15'], array_column($week['days'][0]['appointments'], 'time'));
    $this->assertSame(15, $week['days'][0]['appointments'][0]['top']);
  }

  /**
   * Tests appointments sit at the right place, in clinic time, with details.
   */
  public function testAppointmentsAppearOnTheirDay(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00'], [3, '09:00', '12:00']], 30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $sara, $monday->setTime(10, 0));
    $manager->book($doctor, $omar, $monday->setTime(9, 0));
    $manager->book($doctor, $sara, $monday->modify('+2 days')->setTime(11, 30));

    $this->container->get('current_user')->setAccount($drUser);
    $days = $this->builder()->week($doctor, $monday, '/doctor-calendar?mode=week')['days'];

    $this->assertCount(2, $days[0]['appointments']);
    $this->assertCount(0, $days[1]['appointments']);
    $this->assertCount(1, $days[2]['appointments']);

    // Sorted by time.
    $first = $days[0]['appointments'][0];
    $second = $days[0]['appointments'][1];
    $this->assertSame('09:00', $first['time']);
    $this->assertSame('omar', $first['patient']);
    $this->assertSame('10:00', $second['time']);
    $this->assertSame('10:00-10:30', $second['time_range']);
    $this->assertSame('pending', $second['status']);
    $this->assertSame('Pending', (string) $second['status_label']);
    $this->assertSame(600, $second['start_min']);
    $this->assertSame(630, $second['end_min']);
    // 10:00 is 120 minutes below the 08:00 top of the grid.
    $this->assertSame(120, $second['top']);
    $this->assertSame(30, $second['height']);

    // The doctor can edit it and returns to the calendar afterwards.
    $this->assertStringContainsString('/node/' . $second['nid'] . '/edit', $second['url']);
    $this->assertStringContainsString('destination=', $second['url']);
  }

  /**
   * Tests cancelled bookings and other doctors' bookings are not shown.
   */
  public function testCancelledAndOtherDoctorsAppointmentsAreLeftOut(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $drUser);
    $other = $this->createDoctor([[1, '09:00', '12:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $cancelled = $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->book($doctor, $sara, $monday->setTime(9, 30));
    $manager->book($other, $sara, $monday->setTime(10, 0));
    $cancelled->set('field_status', 'cancelled')->save();

    $this->container->get('current_user')->setAccount($drUser);
    $appointments = $this->builder()->week($doctor, $monday)['days'][0]['appointments'];
    $this->assertSame(['09:30'], array_column($appointments, 'time'));
  }

  /**
   * Tests only appointments of the chosen week are loaded.
   */
  public function testOtherWeeksAreNotMixedIn(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $sara, $monday->modify('-1 day')->setTime(23, 0));
    $manager->book($doctor, $sara, $monday->setTime(0, 0));
    $manager->book($doctor, $sara, $monday->modify('+6 days')->setTime(23, 0));
    $manager->book($doctor, $sara, $monday->modify('+7 days')->setTime(0, 0));

    $this->container->get('current_user')->setAccount($drUser);
    $week = $this->builder()->week($doctor, $monday);
    $counts = array_map(fn(array $d) => count($d['appointments']), $week['days']);
    $this->assertSame([1, 0, 0, 0, 0, 0, 1], $counts);
    // Late evening is shown even though the default grid ends at 18:00.
    $this->assertSame(1440, $week['grid']['end_min']);
    $this->assertSame('23:00', $week['days'][6]['appointments'][0]['time']);
  }

  /**
   * Tests time off is clipped to each day, also across midnight.
   */
  public function testTimeOffIsClippedPerDay(): void {
    $monday = $this->futureMonday();
    $slots = $this->container->get('doctor_booking.slot_generator');
    // Monday 16:00 until Wednesday 10:00 (clinic time).
    $doctor = $this->createDoctor(
      [[1, '09:00', '17:00'], [2, '09:00', '17:00'], [3, '09:00', '17:00']],
      30,
      NULL,
      [[$slots->toStorage($monday->setTime(16, 0)), $slots->toStorage($monday->modify('+2 days')->setTime(10, 0))]],
    );
    $days = $this->builder()->week($doctor, $monday)['days'];

    // Default grid 08:00-18:00 (480 + 600). Monday: 16:00 to the end of the
    // grid; Tuesday: all of it; Wednesday: up to 10:00.
    $this->assertSame([['top' => 480, 'height' => 120]], $days[0]['off']);
    $this->assertSame([['top' => 0, 'height' => 600]], $days[1]['off']);
    $this->assertSame([['top' => 0, 'height' => 120]], $days[2]['off']);
    $this->assertSame([], $days[3]['off']);
  }

  /**
   * Tests the month grid: Monday first, full weeks, days of the month flagged.
   */
  public function testMonthGrid(): void {
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $tz = new \DateTimeZone('Asia/Karachi');
    // February 2027 starts on a Monday and has exactly 28 days: four weeks.
    $feb = $this->builder()->month($doctor, new \DateTimeImmutable('2027-02-17', $tz));
    $this->assertSame('2027-02-01', $feb['first']->format('Y-m-d'));
    $this->assertCount(4, $feb['weeks']);
    $this->assertSame('2027-02-01', $feb['weeks'][0][0]['date']);
    $this->assertSame('2027-02-28', $feb['weeks'][3][6]['date']);
    $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $feb['weekdays']);

    // December 2026 starts on a Tuesday: the first row begins on 30 November
    // and the last day (Thursday 31st) leaves two more days to complete it.
    $dec = $this->builder()->month($doctor, new \DateTimeImmutable('2026-12-09', $tz));
    $this->assertCount(5, $dec['weeks']);
    $this->assertSame('2026-11-30', $dec['weeks'][0][0]['date']);
    $this->assertFalse($dec['weeks'][0][0]['in_month']);
    $this->assertTrue($dec['weeks'][0][1]['in_month']);
    $this->assertSame('2027-01-03', $dec['weeks'][4][6]['date']);
    $this->assertFalse($dec['weeks'][4][6]['in_month']);
    foreach ($dec['weeks'] as $row) {
      $this->assertCount(7, $row);
    }

    // A month needing six rows.
    $aug = $this->builder()->month($doctor, new \DateTimeImmutable('2026-08-10', $tz));
    $this->assertCount(6, $aug['weeks']);
  }

  /**
   * Tests appointments land in the month cell of their day.
   */
  public function testMonthShowsAppointmentsInTheirCells(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->book($doctor, $sara, $monday->setTime(9, 30));
    $manager->book($doctor, $sara, $monday->modify('+1 day')->setTime(9, 0));

    $this->container->get('current_user')->setAccount($drUser);
    $month = $this->builder()->month($doctor, $monday);
    $found = [];
    foreach ($month['weeks'] as $row) {
      foreach ($row as $cell) {
        if ($cell['appointments']) {
          $found[$cell['date']] = count($cell['appointments']);
        }
      }
    }
    $this->assertSame([
      $monday->format('Y-m-d') => 2,
      $monday->modify('+1 day')->format('Y-m-d') => 1,
    ], $found);
  }

  /**
   * Tests the calendar only lists appointments the viewer is allowed to see.
   */
  public function testAccessControlAppliesToTheCalendar(): void {
    $monday = $this->futureMonday();
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $staff = $this->createUser('reception', ['receptionist']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->book($doctor, $omar, $monday->setTime(9, 30));

    $visibleTo = function ($account) use ($doctor, $monday): array {
      $this->container->get('current_user')->setAccount($account);
      return array_column($this->builder()->week($doctor, $monday)['days'][0]['appointments'], 'patient');
    };

    $this->assertSame(['sara', 'omar'], $visibleTo($drA), 'the doctor sees all of their patients');
    $this->assertSame(['sara', 'omar'], $visibleTo($staff), 'reception sees everything');
    $this->assertSame(['sara'], $visibleTo($sara), 'a patient sees only their own');
    $this->assertSame([], $visibleTo($drB), "another doctor sees nothing of this doctor's patients");
  }

  /**
   * Tests the route is for doctors only.
   */
  public function testRouteRequiresTheDoctorRole(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('doctor_booking.calendar');
    $this->assertSame('/doctor-calendar', $route->getPath());
    $this->assertSame('doctor', $route->getRequirement('_role'));
  }

  /**
   * Tests the controller reads mode and date from the URL.
   */
  public function testControllerReadsModeAndDate(): void {
    $drUser = $this->createUser('dr_a', ['doctor']);
    $this->createAlwaysOpenDoctor(30, $drUser);
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar(['mode' => 'month', 'date' => '2026-12-23']);
    $this->assertSame('doctor_booking_calendar', $build['#theme']);
    $this->assertSame('month', $build['#mode']);
    $this->assertSame('December 2026', $build['#period']);
    $this->assertSame('/doctor-calendar?mode=month&date=2026-11-01', $build['#nav']['prev']);
    $this->assertSame('/doctor-calendar?mode=month&date=2027-01-01', $build['#nav']['next']);
    $this->assertSame('/doctor-calendar?mode=month', $build['#nav']['today']);
    $this->assertSame('/doctor-calendar?mode=week&date=2026-12-23', $build['#nav']['week']);
    $this->assertSame('/doctor-calendar?mode=month&date=2026-12-23', $build['#nav']['month']);
    // Each day cell links to that day's week.
    $this->assertSame('/doctor-calendar?mode=week&date=2026-11-30', $build['#month']['weeks'][0][0]['url']);

    $build = $this->calendar(['mode' => 'week', 'date' => '2026-12-23']);
    $this->assertSame('week', $build['#mode']);
    $this->assertSame('21 Dec - 27 Dec 2026', $build['#period']);
    $this->assertSame('/doctor-calendar?mode=week&date=2026-12-14', $build['#nav']['prev']);
    $this->assertSame('/doctor-calendar?mode=week&date=2026-12-28', $build['#nav']['next']);
    $this->assertSame('/doctor-calendar?mode=week', $build['#nav']['today']);
    $this->assertSame('/doctor-calendar?mode=list&date=2026-12-23', $build['#nav']['list']);
    $this->assertSame('/doctor-calendar?mode=month&date=2026-12-23', $build['#nav']['month']);
    $this->assertArrayNotHasKey('#agenda', $build);

    $build = $this->calendar(['date' => '2026-12-23']);
    $this->assertSame('list', $build['#mode'], 'the slot list is the default');
    $this->assertSame('21 Dec - 27 Dec 2026', $build['#period']);
    $this->assertSame('/doctor-calendar?mode=list&date=2026-12-14', $build['#nav']['prev']);
    $this->assertSame('/doctor-calendar?mode=list&date=2026-12-28', $build['#nav']['next']);
    $this->assertSame('/doctor-calendar?mode=list', $build['#nav']['today']);
    $this->assertSame('/doctor-calendar?mode=week&date=2026-12-23', $build['#nav']['week']);
    $this->assertSame('/doctor-calendar?mode=month&date=2026-12-23', $build['#nav']['month']);
    $this->assertArrayHasKey('days', $build['#agenda']);
    $this->assertArrayNotHasKey('#week', $build);

    $this->assertContains('doctor_booking/calendar', $build['#attached']['library']);
  }

  /**
   * Tests silly or malicious query values fall back to the current week.
   */
  #[DataProvider('badQueryProvider')]
  public function testControllerIgnoresBadQueryValues(array $query): void {
    $drUser = $this->createUser('dr_a', ['doctor']);
    $this->createAlwaysOpenDoctor(30, $drUser);
    $this->container->get('current_user')->setAccount($drUser);

    $slots = $this->container->get('doctor_booking.slot_generator');
    $expected = $this->builder()->weekStart($slots->now())->format('j M');
    $build = $this->calendar($query);
    $this->assertSame('list', $build['#mode']);
    $this->assertStringStartsWith($expected . ' - ', (string) $build['#period']);
  }

  /**
   * Bad "mode" and "date" values.
   */
  public static function badQueryProvider(): array {
    return [
      'not a date' => [['date' => 'tomorrow']],
      'impossible day' => [['date' => '2026-02-31']],
      'wrong format' => [['date' => '23-12-2026']],
      'year too small' => [['date' => '1066-10-14']],
      'year too large' => [['date' => '9999-01-01']],
      'array values' => [['date' => ['x'], 'mode' => ['month']]],
      'unknown mode' => [['mode' => 'year']],
      'script' => [['date' => '"><script>alert(1)</script>', 'mode' => '<b>']],
    ];
  }

  /**
   * Tests the appointment links bring the doctor back to the same view.
   */
  public function testAppointmentLinksReturnToTheSameView(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 0));
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar(['mode' => 'week', 'date' => $monday->format('Y-m-d'), 'evil' => 'x']);
    $url = $build['#week']['days'][0]['appointments'][0]['url'];
    $query = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertSame('/doctor-calendar?mode=week&date=' . $monday->format('Y-m-d'), $query['destination']);
  }

  /**
   * Tests a doctor account without a profile is sent away with an explanation.
   */
  public function testControllerWithoutProfileRedirects(): void {
    $lonely = $this->createUser('dr_lonely', ['doctor']);
    $this->container->get('current_user')->setAccount($lonely);
    $this->container->get('messenger')->deleteAll();

    $response = $this->calendar([]);
    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertStringContainsString('doctor-dashboard', $response->getTargetUrl());
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
  }

  /**
   * Tests the page can be cached per user and is refreshed by changes.
   */
  public function testCacheability(): void {
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar([]);
    $metadata = CacheableMetadata::createFromRenderArray($build);
    $this->assertContains('user', $metadata->getCacheContexts());
    $this->assertContains('url.query_args', $metadata->getCacheContexts());
    $this->assertContains('node_list:appointment', $metadata->getCacheTags());
    $this->assertContains('node:' . $doctor->id(), $metadata->getCacheTags());
    $this->assertLessThanOrEqual(300, $metadata->getCacheMaxAge());
  }

  /**
   * Tests both modes render to HTML, with names escaped.
   */
  public function testRendering(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $drUser);
    $evil = $this->createUser('<script>alert(1)</script>', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $evil, $monday->setTime(10, 0));
    $this->container->get('current_user')->setAccount($drUser);

    $date = $monday->format('Y-m-d');
    $renderer = $this->container->get('renderer');

    $week = $this->calendar(['mode' => 'week', 'date' => $date]);
    $html = (string) $renderer->renderInIsolation($week);
    $this->assertStringContainsString('dbk-cal--week', $html);
    $this->assertStringContainsString('dbk-cal__appt--pending', $html);
    $this->assertStringContainsString('--top: 120; --h: 30', $html);
    $this->assertStringContainsString('10:00', $html);
    $this->assertStringContainsString('Working hours', $html);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $html, 'names are escaped');
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

    $month = $this->calendar(['mode' => 'month', 'date' => $date]);
    $html = (string) $renderer->renderInIsolation($month);
    $this->assertStringContainsString('dbk-cal--month', $html);
    $this->assertStringContainsString('dbk-cal__chip', $html);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
  }

  /**
   * Tests a crowded day collapses to "+N more" in the month view.
   */
  public function testMonthCollapsesCrowdedDays(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createAlwaysOpenDoctor(30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    foreach (['09:00', '09:30', '10:00', '10:30', '11:00'] as $time) {
      [$h, $m] = explode(':', $time);
      $manager->book($doctor, $sara, $monday->setTime((int) $h, (int) $m));
    }
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar(['mode' => 'month', 'date' => $monday->format('Y-m-d')]);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertSame(3, substr_count($html, 'dbk-cal__chip '), 'three chips');
    $this->assertStringContainsString('+2 more', $html);
  }

  /**
   * Tests every schedule slot is a row, with free and booked told apart.
   */
  public function testAgendaListsEverySlotWithItsState(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '11:00']], 30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 30));
    $this->container->get('current_user')->setAccount($drUser);

    $agenda = $this->builder()->agenda($doctor, $monday->modify('+3 days'), '/doctor-calendar?mode=list');

    $this->assertSame($monday->format('Y-m-d'), $agenda['start']->format('Y-m-d'));
    $this->assertSame($monday->modify('+6 days')->format('Y-m-d'), $agenda['end']->format('Y-m-d'));
    $this->assertCount(1, $agenda['days'], 'only Monday has slots');
    $day = $agenda['days'][0];
    $this->assertSame($monday->format('Y-m-d'), $day['date']);
    $this->assertSame($monday->format('D, M j Y'), $day['heading']);
    $this->assertFalse($day['is_today']);
    $this->assertSame(3, $day['free']);

    $this->assertSame(['09:00-09:30', '09:30-10:00', '10:00-10:30', '10:30-11:00'], array_column($day['rows'], 'time_range'));
    $this->assertSame(['free', 'booked', 'free', 'free'], array_column($day['rows'], 'state'));
    $this->assertSame([1, 0, 1, 1], array_column($day['rows'], 'available'));
    $this->assertSame([1, 1, 1, 1], array_column($day['rows'], 'total'));

    $booked = $day['rows'][1];
    $this->assertSame('sara', $booked['appointment']['patient']);
    $this->assertSame('pending', $booked['appointment']['status']);
    $this->assertFalse($booked['outside']);
    $this->assertStringContainsString('/edit', $booked['appointment']['url']);
    $this->assertStringContainsString('destination=', $booked['appointment']['url']);
    $this->assertNull($day['rows'][0]['appointment']);
  }

  /**
   * Tests passed slots are left out, unless booked, and time off is marked.
   */
  public function testAgendaLeavesOutPastSlotsAndMarksTimeOff(): void {
    $slots = $this->container->get('doctor_booking.slot_generator');
    $future = $this->futureMonday();
    $past = $this->builder()->weekStart($slots->now())->modify('-14 days');
    $doctor = $this->createDoctor([[1, '09:00', '10:00']], 30, NULL, [
      [$slots->toStorage($future->setTime(9, 30)), $slots->toStorage($future->setTime(10, 0))],
    ]);

    $this->assertSame([], $this->builder()->agenda($doctor, $past)['days'], 'unused past slots are not listed');

    // A past appointment is history the doctor may want to see, so it stays.
    $staff = $this->createUser('reception', ['receptionist']);
    $sara = $this->createUser('sara', ['patient']);
    $start = $past->setTime(9, 0);
    Node::create([
      'type' => 'appointment',
      'title' => 'History',
      'field_doctor' => $doctor->id(),
      'field_patient' => $sara->id(),
      'field_start' => $slots->toStorage($start),
      'field_end' => $slots->toStorage($start->modify('+30 minutes')),
      'field_status' => 'completed',
    ])->save();
    $this->container->get('current_user')->setAccount($staff);
    $pastDay = $this->builder()->agenda($doctor, $past)['days'][0];
    $this->assertSame(['09:00-09:30'], array_column($pastDay['rows'], 'time_range'));
    $this->assertSame(['booked'], array_column($pastDay['rows'], 'state'));
    $this->assertSame(0, $pastDay['free']);

    $futureDay = $this->builder()->agenda($doctor, $future)['days'][0];
    $this->assertSame(['free', 'off'], array_column($futureDay['rows'], 'state'));
    $this->assertSame([1, 0], array_column($futureDay['rows'], 'available'));
    $this->assertSame(1, $futureDay['free']);
  }

  /**
   * Tests today is flagged.
   */
  public function testAgendaFlagsToday(): void {
    $slots = $this->container->get('doctor_booking.slot_generator');
    $doctor = $this->createAlwaysOpenDoctor();
    $staff = $this->createUser('reception', ['receptionist']);
    $sara = $this->createUser('sara', ['patient']);
    // An appointment at the start of today keeps today in the list whatever
    // the time of day (slots that already passed are not listed).
    $start = $slots->now()->setTime(0, 0);
    Node::create([
      'type' => 'appointment',
      'title' => 'Early',
      'field_doctor' => $doctor->id(),
      'field_patient' => $sara->id(),
      'field_start' => $slots->toStorage($start),
      'field_end' => $slots->toStorage($start->modify('+30 minutes')),
      'field_status' => 'confirmed',
    ])->save();
    $this->container->get('current_user')->setAccount($staff);

    $days = $this->builder()->agenda($doctor, $slots->now())['days'];
    $flags = array_column($days, 'is_today', 'date');
    $this->assertSame([$start->format('Y-m-d')], array_keys(array_filter($flags)));
  }

  /**
   * Tests an appointment outside the working hours still has a row.
   */
  public function testAgendaShowsAppointmentsOutsideTheSchedule(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:00']]);
    $staff = $this->createUser('reception', ['receptionist']);
    $sara = $this->createUser('sara', ['patient']);
    $slots = $this->container->get('doctor_booking.slot_generator');
    // Stored directly; booking would refuse this time.
    $start = $monday->setTime(14, 0);
    Node::create([
      'type' => 'appointment',
      'title' => 'Late',
      'field_doctor' => $doctor->id(),
      'field_patient' => $sara->id(),
      'field_start' => $slots->toStorage($start),
      'field_end' => $slots->toStorage($start->modify('+30 minutes')),
      'field_status' => 'confirmed',
    ])->save();
    // And one on a Tuesday, a day without any working hours.
    $tuesday = $monday->modify('+1 day')->setTime(9, 0);
    Node::create([
      'type' => 'appointment',
      'title' => 'Tuesday',
      'field_doctor' => $doctor->id(),
      'field_patient' => $sara->id(),
      'field_start' => $slots->toStorage($tuesday),
      'field_end' => $slots->toStorage($tuesday->modify('+30 minutes')),
      'field_status' => 'pending',
    ])->save();
    $this->container->get('current_user')->setAccount($staff);

    $days = $this->builder()->agenda($doctor, $monday)['days'];
    $this->assertSame([$monday->format('Y-m-d'), $tuesday->format('Y-m-d')], array_column($days, 'date'));

    $rows = $days[0]['rows'];
    $this->assertSame(['09:00-09:30', '09:30-10:00', '14:00-14:30'], array_column($rows, 'time_range'));
    $this->assertSame(['free', 'free', 'booked'], array_column($rows, 'state'));
    $this->assertTrue($rows[2]['outside']);
    $this->assertSame('sara', $rows[2]['appointment']['patient']);
    $this->assertFalse($rows[0]['outside']);

    $this->assertCount(1, $days[1]['rows']);
    $this->assertTrue($days[1]['rows'][0]['outside']);
    $this->assertSame(0, $days[1]['free']);
  }

  /**
   * Tests cancelled appointments free their slot again in the list.
   */
  public function testAgendaFreesCancelledSlots(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '10:00']], 30, $drUser);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $appointment = $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->cancel($appointment);
    $this->container->get('current_user')->setAccount($drUser);

    $day = $this->builder()->agenda($doctor, $monday)['days'][0];
    $this->assertSame(['free', 'free'], array_column($day['rows'], 'state'));
  }

  /**
   * Tests the list only names patients the viewer may see.
   */
  public function testAgendaAccessControl(): void {
    $monday = $this->futureMonday();
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $doctor = $this->createDoctor([[1, '09:00', '10:00']], 30, $drA);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->book($doctor, $omar, $monday->setTime(9, 30));

    $patientsFor = function ($account) use ($doctor, $monday): array {
      $this->container->get('current_user')->setAccount($account);
      $rows = $this->builder()->agenda($doctor, $monday)['days'][0]['rows'];
      return array_map(fn(array $row) => $row['appointment']['patient'] ?? NULL, $rows);
    };

    $this->assertSame(['sara', 'omar'], $patientsFor($drA));
    $this->assertSame(['sara', NULL], $patientsFor($sara), 'a patient never sees another patient');
    $this->assertSame([NULL, NULL], $patientsFor($drB));
  }

  /**
   * Tests the list renders like a booking calendar, with names escaped.
   */
  public function testAgendaRendering(): void {
    $monday = $this->futureMonday();
    $drUser = $this->createUser('dr_a', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '10:30']], 30, $drUser);
    $evil = $this->createUser('<script>alert(1)</script>', ['patient']);
    $this->container->get('doctor_booking.booking_manager')->book($doctor, $evil, $monday->setTime(9, 30));
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar(['mode' => 'list', 'date' => $monday->format('Y-m-d')]);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('dbk-cal--list', $html);
    $this->assertStringContainsString($monday->format('D, M j Y'), $html, 'a heading per day');
    $this->assertStringContainsString('Slots Available', $html);
    $this->assertStringContainsString('09:00-09:30', $html);
    $this->assertStringContainsString('1/1', $html);
    $this->assertStringContainsString('0/1', $html);
    $this->assertStringContainsString('dbk-agenda__btn--free', $html);
    $this->assertStringContainsString('dbk-cal__appt--pending', $html);
    $this->assertStringContainsString('Asia/Karachi', $html);
    $this->assertSame(2, substr_count($html, 'dbk-agenda__btn--free'), 'two free slots');
    $this->assertSame(1, substr_count($html, 'href="/node/'), 'one appointment link');
    $this->assertStringNotContainsString('<script>alert(1)</script>', $html, 'names are escaped');
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    // The toolbar offers all three views, with the list marked as current.
    $this->assertStringContainsString('mode=week', $html);
    $this->assertStringContainsString('mode=month', $html);
    $this->assertMatchesRegularExpression('/is-active"[^>]*aria-current="true">List</', $html);
  }

  /**
   * Tests a week without any slots says so instead of showing nothing.
   */
  public function testAgendaEmptyWeek(): void {
    $drUser = $this->createUser('dr_a', ['doctor']);
    $this->createDoctor([], 30, $drUser);
    $this->container->get('current_user')->setAccount($drUser);

    $build = $this->calendar(['mode' => 'list']);
    $this->assertSame([], $build['#agenda']['days']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('No working hours or appointments this week.', $html);
    $this->assertStringContainsString('/my-doctor-profile', $html);
    $this->assertStringNotContainsString('dbk-agenda__table', $html);
  }

  /**
   * Tests finding the doctor profile of a login account.
   */
  public function testDoctorLocator(): void {
    $locator = $this->container->get('doctor_booking.doctor_locator');
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $nobody = $this->createUser('dr_nobody', ['doctor']);
    $profileA = $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);
    $profileB = $this->createDoctor([[1, '09:00', '12:00']], 30, $drB);
    // A second, newer profile for the same account: the oldest one wins.
    $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);

    $this->assertEquals($profileA->id(), $locator->forAccount($drA)->id());
    $this->assertEquals($profileB->id(), $locator->forAccount($drB)->id());
    $this->assertNull($locator->forAccount($nobody));
    $this->assertNull($locator->forAccount(User::getAnonymousUser()));
    // Unpublished profiles are still the doctor's own.
    Node::load($profileA->id())->setUnpublished()->save();
    $this->assertEquals($profileA->id(), $locator->forAccount($drA)->id());
  }

  /**
   * Runs the calendar controller with the given query string values.
   *
   * @return array|\Symfony\Component\HttpFoundation\RedirectResponse
   *   The render array, or a redirect.
   */
  protected function calendar(array $query): array|RedirectResponse {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(CalendarController::class);
    return $controller->calendar(new Request($query));
  }

}
