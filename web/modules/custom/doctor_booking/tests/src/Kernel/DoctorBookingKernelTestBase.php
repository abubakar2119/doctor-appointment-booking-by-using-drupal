<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeAccessRebuild;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Shared set-up: the full doctor_booking config on a Kernel test site.
 *
 * The clinic time zone is Asia/Karachi (UTC+5, no DST) so that a wrong
 * UTC <-> clinic conversion shows up as a failing assertion.
 */
abstract class DoctorBookingKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'datetime', 'options',
    'taxonomy', 'file', 'image', 'views', 'path', 'path_alias',
    'entity_reference_revisions', 'paragraphs', 'doctor_booking',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'paragraphs', 'doctor_booking']);

    $this->config('system.date')->set('timezone.default', 'Asia/Karachi')->save();
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    // Like hook_install() does on a real site: drop core's "everyone sees
    // every node" default grant so appointment grants take effect.
    $this->container->get(NodeAccessRebuild::class)->rebuild();

    // The first user created in a kernel test gets uid 1, the superuser who
    // bypasses every access check. Burn it so real test users are ordinary.
    $this->createUser('superuser_placeholder');
    // A normal site lets anonymous visitors see published content.
    user_role_grant_permissions('anonymous', ['access content']);
  }

  /**
   * Creates a user with the given roles.
   */
  protected function createUser(string $name, array $roles = []): UserInterface {
    $user = User::create(['name' => $name, 'mail' => "$name@example.test", 'status' => 1, 'roles' => $roles]);
    $user->save();
    return $user;
  }

  /**
   * Creates a doctor profile.
   *
   * @param array<int, array{0: int, 1: string, 2: string}> $blocks
   *   Weekly availability: [ISO weekday 1-7, "HH:MM" from, "HH:MM" until].
   * @param int $slot
   *   Appointment length in minutes.
   * @param \Drupal\user\UserInterface|null $user
   *   The doctor's login account.
   * @param array<int, array{0: string, 1: string}> $timeOff
   *   Time-off periods as [start, end] in storage (UTC) format.
   */
  protected function createDoctor(array $blocks, int $slot = 30, ?UserInterface $user = NULL, array $timeOff = []): NodeInterface {
    $schedule = [];
    foreach ($blocks as [$day, $from, $to]) {
      $p = Paragraph::create([
        'type' => 'availability',
        'field_day' => $day,
        'field_start_time' => $from,
        'field_end_time' => $to,
      ]);
      $p->save();
      $schedule[] = $p;
    }
    $off = [];
    foreach ($timeOff as [$start, $end]) {
      $p = Paragraph::create(['type' => 'time_off', 'field_off_start' => $start, 'field_off_end' => $end]);
      $p->save();
      $off[] = $p;
    }
    $term = Term::create(['vid' => 'specialty', 'name' => 'Cardiology']);
    $term->save();
    $doctor = Node::create([
      'type' => 'doctor',
      'title' => 'Dr. Test',
      'status' => 1,
      'field_specialty' => $term->id(),
      'field_slot_minutes' => $slot,
      'field_user' => $user?->id(),
      'field_schedule' => $schedule,
      'field_time_off' => $off,
    ]);
    $doctor->save();
    return $doctor;
  }

  /**
   * A doctor available all day, every day (00:00-23:30).
   */
  protected function createAlwaysOpenDoctor(int $slot = 30, ?UserInterface $user = NULL): NodeInterface {
    $blocks = [];
    foreach (range(1, 7) as $day) {
      $blocks[] = [$day, '00:00', '23:30'];
    }
    return $this->createDoctor($blocks, $slot, $user);
  }

  /**
   * A Monday at least 8 days ahead, 00:00 in the clinic time zone.
   */
  protected function futureMonday(): \DateTimeImmutable {
    $tz = new \DateTimeZone('Asia/Karachi');
    return (new \DateTimeImmutable('today +8 days', $tz))->modify('next monday');
  }

}
