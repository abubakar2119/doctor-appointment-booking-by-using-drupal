<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\doctor_booking\SlotGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests slot generation: schedule, notice period, bookings and time off.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class SlotGeneratorTest extends DoctorBookingKernelTestBase {

  /**
   * The slot generator service.
   */
  protected function slots(): SlotGenerator {
    return $this->container->get('doctor_booking.slot_generator');
  }

  /**
   * Tests slots follow the weekly schedule.
   */
  public function testSlotsFollowTheWeeklySchedule(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00'], [1, '14:00', '15:00']]);

    $this->assertSame(['09:00', '09:30', '10:00', '10:30', '14:00', '14:30'], array_keys($this->slots()->freeSlots($doctor, $monday)));
    // Tuesday has no schedule.
    $this->assertSame([], $this->slots()->freeSlots($doctor, $monday->modify('+1 day')));
  }

  /**
   * Tests slot never overruns the working block.
   */
  public function testSlotNeverOverrunsTheWorkingBlock(): void {
    $doctor = $this->createDoctor([[1, '09:00', '10:30']], 45);
    // 09:00-09:45 and 09:45-10:30 fit; a third would end at 11:15.
    $this->assertSame(['09:00', '09:45'], array_keys($this->slots()->freeSlots($doctor, $this->futureMonday())));
  }

  /**
   * Tests booked slot is removed and cancelled slot comes back.
   */
  public function testBookedSlotIsRemovedAndCancelledSlotComesBack(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $patient = $this->createUser('sara', ['patient']);

    $appointment = $this->container->get('doctor_booking.booking_manager')->book($doctor, $patient, $monday->setTime(9, 30));
    $this->assertSame(['09:00', '10:00', '10:30'], array_keys($this->slots()->freeSlots($doctor, $monday)));

    $this->container->get('doctor_booking.booking_manager')->cancel($appointment);
    $this->assertSame(['09:00', '09:30', '10:00', '10:30'], array_keys($this->slots()->freeSlots($doctor, $monday)));
  }

  /**
   * Tests time off removes slots.
   */
  public function testTimeOffRemovesSlots(): void {
    $monday = $this->futureMonday();
    // Time off 09:45-10:15 clinic time = 04:45-05:15 UTC.
    $off = [[
      $monday->setTime(9, 45)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
      $monday->setTime(10, 15)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
    ],
    ];
    $doctor = $this->createDoctor([[1, '09:00', '11:00']], 30, NULL, $off);
    // 09:30-10:00 and 10:00-10:30 overlap the time off; 09:00 and 10:30 do not.
    $this->assertSame(['09:00', '10:30'], array_keys($this->slots()->freeSlots($doctor, $monday)));
  }

  /**
   * Tests past and too soon slots are not offered.
   */
  public function testPastAndTooSoonSlotsAreNotOffered(): void {
    $doctor = $this->createAlwaysOpenDoctor();
    $slots = $this->slots();
    // Default min_notice_hours.
    $earliest = $slots->now()->modify('+2 hours');

    $today = $slots->freeSlots($doctor, $slots->now());
    foreach ($today as $start) {
      $this->assertGreaterThanOrEqual($earliest->getTimestamp(), $start->getTimestamp());
    }
    // Yesterday is entirely in the past.
    $this->assertSame([], $slots->freeSlots($doctor, $slots->now()->modify('-1 day')));
  }

  /**
   * Tests booking window limits how far ahead slots exist.
   */
  public function testBookingWindowLimitsHowFarAheadSlotsExist(): void {
    $doctor = $this->createAlwaysOpenDoctor();
    $slots = $this->slots();
    $this->assertNotEmpty($slots->freeSlots($doctor, $slots->now()->modify('+30 days')));
    $this->assertSame([], $slots->freeSlots($doctor, $slots->now()->modify('+90 days')));
  }

  /**
   * Tests clinic time is converted to UTC for storage.
   */
  public function testClinicTimeIsConvertedToUtcForStorage(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $appointment = $this->container->get('doctor_booking.booking_manager')
      ->book($doctor, $this->createUser('omar', ['patient']), $monday->setTime(10, 0));

    // Karachi is UTC+5: 10:00 clinic time is 05:00 UTC.
    $this->assertSame($monday->format('Y-m-d') . 'T05:00:00', $appointment->get('field_start')->value);
    $this->assertSame($monday->format('Y-m-d') . 'T05:30:00', $appointment->get('field_end')->value);
  }

  /**
   * Tests has conflict ignores cancelled and the appointment itself.
   */
  public function testHasConflictIgnoresCancelledAndTheAppointmentItself(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '11:00']]);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $appointment = $manager->book($doctor, $this->createUser('omar', ['patient']), $monday->setTime(9, 0));
    $slots = $this->slots();

    $start = $monday->setTime(9, 0);
    $end = $monday->setTime(9, 30);
    $this->assertTrue($slots->hasConflict($doctor, $start, $end));
    $this->assertFalse($slots->hasConflict($doctor, $start, $end, $appointment->id()), 'editing the appointment itself is not a conflict');
    $this->assertFalse($slots->hasConflict($doctor, $monday->setTime(9, 30), $monday->setTime(10, 0)), 'back-to-back is fine');

    $manager->cancel($appointment);
    $this->assertFalse($slots->hasConflict($doctor, $start, $end));
  }

}
