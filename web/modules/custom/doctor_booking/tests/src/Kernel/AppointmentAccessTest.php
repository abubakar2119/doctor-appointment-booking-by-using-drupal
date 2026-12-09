<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who can see and change an appointment (it is private health data).
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class AppointmentAccessTest extends DoctorBookingKernelTestBase {

  /**
   * Tests access matrix.
   */
  public function testAccessMatrix(): void {
    $drAyesha = $this->createUser('dr_ayesha', ['doctor']);
    $drBilal = $this->createUser('dr_bilal', ['doctor']);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $staff = $this->createUser('reception', ['receptionist']);

    $doctor = $this->createDoctor([[1, '09:00', '12:00']], 30, $drAyesha);
    $appointment = $this->container->get('doctor_booking.booking_manager')
      ->book($doctor, $sara, $this->futureMonday()->setTime(10, 0));

    // Account    view   update delete notes.
    $expected = [
      'patient (own)' => [$sara, TRUE, FALSE, FALSE, FALSE],
      'other patient' => [$omar, FALSE, FALSE, FALSE, FALSE],
      'its doctor' => [$drAyesha, TRUE, TRUE, FALSE, TRUE],
      'other doctor' => [$drBilal, FALSE, FALSE, FALSE, FALSE],
      'receptionist' => [$staff, TRUE, TRUE, TRUE, TRUE],
      'anonymous' => [User::getAnonymousUser(), FALSE, FALSE, FALSE, FALSE],
    ];
    foreach ($expected as $who => [$account, $view, $update, $delete, $notes]) {
      $this->assertSame($view, $appointment->access('view', $account), "$who: view");
      $this->assertSame($update, $appointment->access('update', $account), "$who: update");
      $this->assertSame($delete, $appointment->access('delete', $account), "$who: delete");
      $this->assertSame($notes, $appointment->get('field_internal_notes')->access('view', $account), "$who: internal notes");
    }
  }

  /**
   * Tests entity queries only return visible appointments.
   */
  public function testEntityQueriesOnlyReturnVisibleAppointments(): void {
    // Node grants also protect listings (Views, entity queries), not just
    // the node page itself.
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $monday = $this->futureMonday();
    $saras = $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $manager->book($doctor, $omar, $monday->setTime(9, 30));

    $this->container->get('current_user')->setAccount($sara);
    $ids = \Drupal::entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(TRUE)->condition('type', 'appointment')->execute();
    $this->assertSame([(int) $saras->id()], array_map('intval', array_values($ids)));
  }

  /**
   * Tests doctor profiles are public.
   */
  public function testDoctorProfilesArePublic(): void {
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $this->assertTrue($doctor->access('view', User::getAnonymousUser()));
    $this->assertFalse($doctor->access('update', $this->createUser('sara', ['patient'])));
  }

  /**
   * Tests self registered users become patients.
   */
  public function testSelfRegisteredUsersBecomePatients(): void {
    // The current user is anonymous here, like during self-registration.
    $user = User::create(['name' => 'newbie', 'mail' => 'newbie@example.test', 'status' => 1]);
    $user->save();
    $this->assertTrue($user->hasRole('patient'));
    $this->assertTrue($user->hasPermission('book appointments'));
  }

}
