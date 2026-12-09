<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\Core\Messenger\MessengerInterface;
use Drupal\doctor_booking\Controller\ProfileController;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests doctors editing their own profile and schedule.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class DoctorProfileTest extends DoctorBookingKernelTestBase {

  /**
   * Tests a doctor can update only the profile linked to their own account.
   */
  public function testDoctorCanUpdateOnlyOwnProfile(): void {
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $profileA = $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);
    $profileB = $this->createDoctor([[1, '09:00', '12:00']], 30, $drB);
    $patient = $this->createUser('sara', ['patient']);
    $staff = $this->createUser('reception', ['receptionist']);

    $this->assertTrue($profileA->access('update', $drA), 'own profile');
    $this->assertFalse($profileB->access('update', $drA), "another doctor's profile");
    $this->assertFalse($profileA->access('delete', $drA), 'doctors cannot delete profiles');
    $this->assertFalse($profileA->access('update', $patient), 'patient');
    $this->assertFalse($profileA->access('update', User::getAnonymousUser()), 'anonymous');
    $this->assertTrue($profileA->access('update', $staff), 'receptionist keeps full access');
    $this->assertTrue($profileA->access('view', User::getAnonymousUser()), 'profiles stay public');
  }

  /**
   * Tests the permission is required, not just the account link.
   */
  public function testPermissionIsRequired(): void {
    $doctorUser = $this->createUser('dr_a', ['doctor']);
    $profile = $this->createDoctor([[1, '09:00', '12:00']], 30, $doctorUser);
    $this->assertTrue($profile->access('update', $doctorUser));

    Role::load('doctor')->revokePermission('edit own doctor profile')->save();
    // Access results are cached per request; start from a clean slate.
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertFalse(Node::load($profile->id())->access('update', User::load($doctorUser->id())));
  }

  /**
   * Tests schedule and time-off rows can be edited along with the profile.
   */
  public function testScheduleRowsFollowTheProfile(): void {
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $profileA = $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);
    $profileB = $this->createDoctor([[1, '09:00', '12:00']], 30, $drB);

    $rowA = $profileA->get('field_schedule')->referencedEntities()[0];
    $rowB = $profileB->get('field_schedule')->referencedEntities()[0];
    $this->assertTrue($rowA->access('update', $drA));
    $this->assertTrue($rowA->access('delete', $drA));
    $this->assertFalse($rowB->access('update', $drA));
    $this->assertFalse($rowB->access('delete', $drA));
  }

  /**
   * Tests a doctor cannot hand the profile to someone else or unpublish it.
   */
  public function testDoctorCannotChangeLoginAccountOrPublishing(): void {
    $doctorUser = $this->createUser('dr_a', ['doctor']);
    $staff = $this->createUser('reception', ['receptionist']);
    $profile = $this->createDoctor([[1, '09:00', '12:00']], 30, $doctorUser);

    $this->assertFalse($profile->get('field_user')->access('edit', $doctorUser), 'login account is staff-only');
    $this->assertTrue($profile->get('field_user')->access('edit', $staff));
    $this->assertFalse($profile->get('status')->access('edit', $doctorUser), 'publishing is not up to the doctor');
    // Ordinary profile fields are editable.
    foreach (['field_bio', 'field_clinic', 'field_fee', 'field_slot_minutes', 'field_schedule', 'field_time_off'] as $field) {
      $this->assertTrue($profile->get($field)->access('edit', $doctorUser), "$field is editable");
    }
  }

  /**
   * Tests /my-doctor-profile sends a doctor to their own edit form.
   */
  public function testMyProfileRedirectsToTheOwnEditForm(): void {
    $this->container->get('router.builder')->rebuild();
    $drA = $this->createUser('dr_a', ['doctor']);
    $drB = $this->createUser('dr_b', ['doctor']);
    $this->createDoctor([[1, '09:00', '12:00']], 30, $drA);
    $profileB = $this->createDoctor([[1, '09:00', '12:00']], 30, $drB);

    $this->container->get('current_user')->setAccount($drB);
    $response = $this->container->get('class_resolver')->getInstanceFromDefinition(ProfileController::class)->myProfile();
    $this->assertStringContainsString('/node/' . $profileB->id() . '/edit', $response->getTargetUrl());
    $this->assertStringContainsString('destination=', $response->getTargetUrl());
  }

  /**
   * Tests a doctor account with no linked profile gets a clear message.
   */
  public function testMyProfileWithoutLinkedProfileExplainsWhy(): void {
    $this->container->get('router.builder')->rebuild();
    $lonely = $this->createUser('dr_lonely', ['doctor']);
    $this->container->get('current_user')->setAccount($lonely);
    $this->container->get('messenger')->deleteAll();

    $response = $this->container->get('class_resolver')->getInstanceFromDefinition(ProfileController::class)->myProfile();
    $this->assertStringContainsString('doctor-dashboard', $response->getTargetUrl());
    $warnings = $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_WARNING);
    $this->assertCount(1, $warnings);
  }

  /**
   * Tests editing availability never drops bookings silently.
   */
  public function testBookedAppointmentsOutsideNewAvailabilityAreFlagged(): void {
    $monday = $this->futureMonday();
    $doctorUser = $this->createUser('dr_a', ['doctor']);
    $profile = $this->createDoctor([[1, '09:00', '12:00']], 30, $doctorUser);
    $sara = $this->createUser('sara', ['patient']);
    $appointment = $this->container->get('doctor_booking.booking_manager')->book($profile, $sara, $monday->setTime(10, 0));
    $slots = $this->container->get('doctor_booking.slot_generator');
    $messenger = $this->container->get('messenger');

    $this->assertSame([], $slots->appointmentsOutsideAvailability($profile), 'fits the schedule');

    // Monday hours move to the afternoon, orphaning the 10:00 visit.
    $afternoon = Paragraph::create([
      'type' => 'availability',
      'field_day' => 1,
      'field_start_time' => '13:00',
      'field_end_time' => '15:00',
    ]);
    $afternoon->save();
    $messenger->deleteAll();
    $profile->set('field_schedule', [$afternoon])->save();

    $flagged = $slots->appointmentsOutsideAvailability($profile);
    $this->assertSame([$appointment->id()], array_map(fn($n) => $n->id(), $flagged));
    $warnings = $messenger->messagesByType(MessengerInterface::TYPE_WARNING);
    $this->assertCount(1, $warnings, 'the doctor is told');
    $this->assertStringContainsString('1 upcoming appointment', (string) $warnings[0]);

    // The booking itself is untouched.
    $this->assertSame('pending', Node::load($appointment->id())->get('field_status')->value);

    // Once cancelled it is no longer a problem.
    $this->container->get('doctor_booking.booking_manager')->cancel($appointment);
    $this->assertSame([], $slots->appointmentsOutsideAvailability($profile));
  }

  /**
   * Tests time off added later also flags the bookings it overlaps.
   */
  public function testNewTimeOffFlagsOverlappingBookings(): void {
    $monday = $this->futureMonday();
    $profile = $this->createDoctor([[1, '09:00', '12:00']]);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $manager->book($profile, $this->createUser('sara', ['patient']), $monday->setTime(9, 0));
    $manager->book($profile, $this->createUser('omar', ['patient']), $monday->setTime(11, 0));
    $slots = $this->container->get('doctor_booking.slot_generator');

    $utc = new \DateTimeZone('UTC');
    $off = Paragraph::create([
      'type' => 'time_off',
      'field_off_start' => $monday->setTime(8, 0)->setTimezone($utc)->format('Y-m-d\TH:i:s'),
      'field_off_end' => $monday->setTime(10, 0)->setTimezone($utc)->format('Y-m-d\TH:i:s'),
    ]);
    $off->save();
    $profile->set('field_time_off', [$off])->save();

    // Only the 09:00 visit overlaps the time off.
    $this->assertCount(1, $slots->appointmentsOutsideAvailability($profile));
  }

  /**
   * Tests changing the appointment length does not orphan existing bookings.
   */
  public function testChangingSlotLengthKeepsExistingBookingsValid(): void {
    $monday = $this->futureMonday();
    $profile = $this->createDoctor([[1, '09:00', '12:00']], 30);
    $this->container->get('doctor_booking.booking_manager')
      ->book($profile, $this->createUser('sara', ['patient']), $monday->setTime(10, 0));

    $profile->set('field_slot_minutes', 45)->save();
    $this->assertSame([], $this->container->get('doctor_booking.slot_generator')->appointmentsOutsideAvailability($profile));
  }

}
