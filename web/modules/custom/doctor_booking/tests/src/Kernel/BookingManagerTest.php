<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\SlotUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests booking, double-booking protection, cancelling and notifications.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class BookingManagerTest extends DoctorBookingKernelTestBase {

  /**
   * The booking manager service.
   */
  protected function manager(): BookingManager {
    return $this->container->get('doctor_booking.booking_manager');
  }

  /**
   * Tests booking creates a pending appointment owned by the patient.
   */
  public function testBookingCreatesPendingAppointmentOwnedByPatient(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $patient = $this->createUser('sara', ['patient']);

    $appointment = $this->manager()->book($doctor, $patient, $monday->setTime(10, 0), 'Check-up');

    $this->assertSame('appointment', $appointment->bundle());
    $this->assertSame('pending', $appointment->get('field_status')->value);
    $this->assertSame((int) $patient->id(), (int) $appointment->getOwnerId());
    $this->assertSame('Check-up', $appointment->get('field_reason')->value);
    $this->assertStringContainsString('Dr. Test', $appointment->label());
    $this->assertStringContainsString($monday->format('Y-m-d') . ' 10:00', $appointment->label());
    $this->assertFalse($appointment->isPromoted());
  }

  /**
   * Tests auto confirm setting.
   */
  public function testAutoConfirmSetting(): void {
    $this->config('doctor_booking.settings')->set('auto_confirm', TRUE)->save();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $appointment = $this->manager()->book($doctor, $this->createUser('sara', ['patient']), $this->futureMonday()->setTime(9, 0));
    $this->assertSame('confirmed', $appointment->get('field_status')->value);
  }

  /**
   * Tests the same slot cannot be booked twice.
   */
  public function testTheSameSlotCannotBeBookedTwice(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $this->manager()->book($doctor, $this->createUser('sara', ['patient']), $monday->setTime(10, 0));

    $this->expectException(SlotUnavailableException::class);
    $this->manager()->book($doctor, $this->createUser('omar', ['patient']), $monday->setTime(10, 0));
  }

  /**
   * Tests cancelled slot can be booked again.
   */
  public function testCancelledSlotCanBeBookedAgain(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $first = $this->manager()->book($doctor, $this->createUser('sara', ['patient']), $monday->setTime(10, 0));
    $this->manager()->cancel($first);

    $second = $this->manager()->book($doctor, $this->createUser('omar', ['patient']), $monday->setTime(10, 0));
    $this->assertNotEquals($first->id(), $second->id());
  }

  /**
   * Tests slots outside the offer are rejected.
   */
  #[DataProvider('unbookableProvider')]
  public function testSlotsOutsideTheOfferAreRejected(string $when): void {
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $tz = new \DateTimeZone('Asia/Karachi');
    $start = match ($when) {
      'outside working hours' => $this->futureMonday()->setTime(3, 0),
      'not on a slot boundary' => $this->futureMonday()->setTime(9, 10),
      'a non working day' => $this->futureMonday()->modify('+1 day')->setTime(10, 0),
      'in the past' => new \DateTimeImmutable('yesterday 10:00', $tz),
      'beyond the booking window' => $this->futureMonday()->modify('+120 days')->setTime(10, 0),
    };
    $this->expectException(SlotUnavailableException::class);
    $this->manager()->book($doctor, $this->createUser('sara', ['patient']), $start);
  }

  /**
   * Slots that must never be bookable.
   */
  public static function unbookableProvider(): array {
    return array_map(fn($w) => [$w], [
      'outside working hours',
      'not on a slot boundary',
      'a non working day',
      'in the past',
      'beyond the booking window',
    ]);
  }

  /**
   * Tests unpublished doctor cannot be booked.
   */
  public function testUnpublishedDoctorCannotBeBooked(): void {
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $doctor->setUnpublished()->save();
    $this->expectException(SlotUnavailableException::class);
    $this->manager()->book($doctor, $this->createUser('sara', ['patient']), $this->futureMonday()->setTime(10, 0));
  }

  /**
   * Tests cancellation rules.
   */
  public function testCancellationRules(): void {
    $monday = $this->futureMonday();
    $doctorUser = $this->createUser('dr_x', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $doctorUser);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $staff = $this->createUser('reception', ['receptionist']);
    $appointment = $this->manager()->book($doctor, $sara, $monday->setTime(10, 0));

    $this->assertTrue($this->manager()->canCancel($appointment, $sara), 'patient can cancel own');
    $this->assertFalse($this->manager()->canCancel($appointment, $omar), 'other patient cannot');
    $this->assertTrue($this->manager()->canCancel($appointment, $doctorUser), 'its doctor can');
    $this->assertTrue($this->manager()->canCancel($appointment, $staff), 'staff can');

    // Inside the cut-off window only staff and the doctor may cancel.
    $this->config('doctor_booking.settings')->set('cancel_cutoff_hours', 24 * 30)->save();
    $this->assertFalse($this->manager()->canCancel($appointment, $sara), 'patient blocked by cut-off');
    $this->assertTrue($this->manager()->canCancel($appointment, $staff));

    // Already cancelled: nobody can cancel again.
    $this->manager()->cancel($appointment);
    $this->assertFalse($this->manager()->canCancel($appointment, $staff));
  }

  /**
   * Tests emails go to patient and doctor and never contain the reason.
   */
  public function testEmailsGoToPatientAndDoctorAndNeverContainTheReason(): void {
    $doctorUser = $this->createUser('dr_x', ['doctor']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $doctorUser);
    $sara = $this->createUser('sara', ['patient']);
    \Drupal::state()->delete('system.test_mail_collector');

    $appointment = $this->manager()->book($doctor, $sara, $this->futureMonday()->setTime(10, 0), 'SECRET-SYMPTOM');
    $mails = \Drupal::state()->get('system.test_mail_collector', []);
    $this->assertEqualsCanonicalizing(['sara@example.test', 'dr_x@example.test'], array_column($mails, 'to'));

    $appointment->set('field_status', 'confirmed')->save();
    $this->manager()->cancel($appointment);
    $mails = \Drupal::state()->get('system.test_mail_collector', []);
    // Created x2, confirmed x1 (patient), cancelled x2 (patient + doctor).
    $this->assertCount(5, $mails);
    foreach ($mails as $mail) {
      $this->assertStringNotContainsString('SECRET-SYMPTOM', (string) $mail['subject'] . implode(' ', (array) $mail['body']));
    }
  }

}
