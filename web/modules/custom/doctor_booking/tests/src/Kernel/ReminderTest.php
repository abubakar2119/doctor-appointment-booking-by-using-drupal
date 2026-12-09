<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cron -> queue -> email reminder pipeline.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class ReminderTest extends DoctorBookingKernelTestBase {

  /**
   * Creates an appointment directly (bypassing the booking rules).
   */
  protected function createAppointmentAt(string $relative, string $status): Node {
    $doctor = $this->createAlwaysOpenDoctor(30, $this->createUser('dr_' . uniqid(), ['doctor']));
    $slots = $this->container->get('doctor_booking.slot_generator');
    $start = new \DateTimeImmutable($relative, new \DateTimeZone('UTC'));
    $appointment = Node::create([
      'type' => 'appointment',
      'title' => 'x',
      'status' => 1,
      'field_doctor' => $doctor->id(),
      'field_patient' => $this->createUser('sara_' . uniqid(), ['patient'])->id(),
      'field_start' => $slots->toStorage($start),
      'field_status' => $status,
    ]);
    $appointment->save();
    return $appointment;
  }

  /**
   * Runs all hook_cron() implementations.
   */
  protected function runCron(): void {
    \Drupal::moduleHandler()->invokeAll('cron');
  }

  /**
   * Processes every queued reminder.
   */
  protected function runQueue(): void {
    $queue = \Drupal::queue('doctor_booking_reminders');
    $worker = \Drupal::service('plugin.manager.queue_worker')->createInstance('doctor_booking_reminders');
    while ($item = $queue->claimItem()) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
  }

  /**
   * Tests confirmed appointment gets exactly one reminder.
   */
  public function testConfirmedAppointmentGetsExactlyOneReminder(): void {
    $appointment = $this->createAppointmentAt('+5 hours', 'confirmed');
    \Drupal::state()->delete('system.test_mail_collector');

    $this->runCron();
    $this->assertSame(1, \Drupal::queue('doctor_booking_reminders')->numberOfItems());
    $this->runQueue();

    $mails = \Drupal::state()->get('system.test_mail_collector', []);
    $reminders = array_filter($mails, fn($m) => str_contains((string) $m['subject'], 'Reminder'));
    $this->assertCount(1, $reminders);
    $this->assertTrue((bool) Node::load($appointment->id())->get('field_reminder_sent')->value);

    // A second cron run must not queue it again.
    $this->runCron();
    $this->assertSame(0, \Drupal::queue('doctor_booking_reminders')->numberOfItems());
  }

  /**
   * Tests no reminder for pending cancelled or far away appointments.
   */
  public function testNoReminderForPendingCancelledOrFarAwayAppointments(): void {
    $this->createAppointmentAt('+5 hours', 'pending');
    $this->runCron();
    $this->assertSame(0, \Drupal::queue('doctor_booking_reminders')->numberOfItems(), 'pending');

    $cancelled = $this->createAppointmentAt('+6 hours', 'confirmed');
    $cancelled->set('field_status', 'cancelled')->save();
    $this->runCron();
    $this->assertSame(0, \Drupal::queue('doctor_booking_reminders')->numberOfItems(), 'cancelled');

    $this->createAppointmentAt('+3 days', 'confirmed');
    $this->runCron();
    $this->assertSame(0, \Drupal::queue('doctor_booking_reminders')->numberOfItems(), 'outside reminder window');
  }

  /**
   * Tests reminders can be switched off.
   */
  public function testRemindersCanBeSwitchedOff(): void {
    $this->config('doctor_booking.settings')->set('reminder_hours', 0)->save();
    $this->createAppointmentAt('+5 hours', 'confirmed');
    $this->runCron();
    $this->assertSame(0, \Drupal::queue('doctor_booking_reminders')->numberOfItems());
  }

}
