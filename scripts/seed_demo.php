<?php

/**
 * @file
 * Demo data for the doctor booking site. Safe to run more than once.
 *
 * Run it inside DDEV with "ddev drush php:script scripts/seed_demo.php".
 * Set the DEMO_PASSWORD environment variable to choose the demo password.
 *
 * Local development only. Never run this on a production site.
 */

use Drupal\doctor_booking\SlotUnavailableException;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;

$password = getenv('DEMO_PASSWORD') ?: 'demo-password';

// ---- Specialties ----------------------------------------------------------
$terms = [];
foreach (['Cardiology', 'Dermatology', 'Dentistry', 'Pediatrics'] as $name) {
  $existing = \Drupal::entityTypeManager()->getStorage('taxonomy_term')
    ->loadByProperties(['vid' => 'specialty', 'name' => $name]);
  $terms[$name] = $existing ? reset($existing) : Term::create(['vid' => 'specialty', 'name' => $name]);
  if ($terms[$name]->isNew()) {
    $terms[$name]->save();
  }
}

/**
 * Creates (or returns the existing) demo user with one role.
 */
function dbk_seed_user(string $name, string $role, string $password): User {
  $existing = user_load_by_name($name);
  if ($existing) {
    return $existing;
  }
  $user = User::create([
    'name' => $name,
    'mail' => $name . '@example.test',
    'pass' => $password,
    'status' => 1,
    'roles' => [$role],
  ]);
  $user->save();
  return $user;
}

$users = [
  'dr_ayesha' => dbk_seed_user('dr_ayesha', 'doctor', $password),
  'dr_bilal' => dbk_seed_user('dr_bilal', 'doctor', $password),
  'reception' => dbk_seed_user('reception', 'receptionist', $password),
  'patient_sara' => dbk_seed_user('patient_sara', 'patient', $password),
  'patient_omar' => dbk_seed_user('patient_omar', 'patient', $password),
];

/**
 * Creates a demo doctor profile with a weekly schedule, unless it exists.
 *
 * @param array $blocks
 *   Working blocks per day as [from, until] pairs, e.g. [['09:00', '13:00']].
 * @param int[] $days
 *   ISO weekdays (1 = Monday ... 7 = Sunday) the blocks apply to.
 */
function dbk_seed_doctor(
  string $title,
  Term $specialty,
  User $user,
  string $clinic,
  string $fee,
  int $slot,
  array $blocks,
  array $days,
): void {
  $existing = \Drupal::entityTypeManager()->getStorage('node')
    ->loadByProperties(['type' => 'doctor', 'title' => $title]);
  if ($existing) {
    return;
  }
  $schedule = [];
  foreach ($days as $day) {
    foreach ($blocks as [$from, $to]) {
      $paragraph = Paragraph::create([
        'type' => 'availability',
        'field_day' => $day,
        'field_start_time' => $from,
        'field_end_time' => $to,
      ]);
      $paragraph->save();
      $schedule[] = $paragraph;
    }
  }
  Node::create([
    'type' => 'doctor',
    'title' => $title,
    'status' => 1,
    'field_specialty' => $specialty->id(),
    'field_bio' => ['value' => '<p>Demo doctor profile. Replace with a real biography.</p>', 'format' => 'basic_html'],
    'field_clinic' => $clinic,
    'field_fee' => $fee,
    'field_slot_minutes' => $slot,
    'field_user' => $user->id(),
    'field_schedule' => $schedule,
  ])->save();
}

dbk_seed_doctor('Dr. Ayesha Khan', $terms['Cardiology'], $users['dr_ayesha'], 'City Clinic, Room 4', '50.00', 30,
  [['09:00', '13:00'], ['14:00', '17:00']], [1, 2, 3, 4, 5]);
dbk_seed_doctor('Dr. Bilal Ahmed', $terms['Dentistry'], $users['dr_bilal'], 'Smile Dental, Floor 2', '35.00', 20,
  [['10:00', '14:00']], [1, 3, 5, 6]);

// ---- Appointments ---------------------------------------------------------
// Spread over the current week and the next weeks (relative to today) so the
// doctor dashboard and calendar have something to show. Marked with a "Demo:"
// reason; if any exist the section is skipped.
$storage = \Drupal::entityTypeManager()->getStorage('node');
$already = $storage->getQuery()->accessCheck(FALSE)
  ->condition('type', 'appointment')
  ->condition('field_reason', 'Demo:', 'STARTS_WITH')
  ->count()->execute();

if ($already) {
  echo "Demo appointments already exist ($already), skipping.\n";
}
else {
  $slots = \Drupal::service('doctor_booking.slot_generator');
  $manager = \Drupal::service('doctor_booking.booking_manager');
  $monday = \Drupal::service('doctor_booking.calendar_builder')->weekStart($slots->now());
  $doctors = [];
  foreach (['Dr. Ayesha Khan', 'Dr. Bilal Ahmed'] as $title) {
    $found = $storage->loadByProperties(['type' => 'doctor', 'title' => $title]);
    $doctors[$title] = $found ? reset($found) : NULL;
  }

  // Doctor, day offset from this week's Monday, time, patient, status, reason.
  $plan = [
    ['Dr. Ayesha Khan', 0, '09:00', 'patient_sara', 'completed', 'annual check-up'],
    ['Dr. Ayesha Khan', 0, '10:30', 'patient_omar', 'completed', 'chest pain follow-up'],
    ['Dr. Ayesha Khan', 1, '11:00', 'patient_sara', 'completed', 'blood pressure review'],
    ['Dr. Ayesha Khan', 1, '15:00', 'patient_omar', 'no_show', 'ECG'],
    ['Dr. Ayesha Khan', 2, '09:30', 'patient_omar', 'completed', 'test results'],
    ['Dr. Ayesha Khan', 3, '09:00', 'patient_sara', 'confirmed', 'palpitations'],
    ['Dr. Ayesha Khan', 3, '09:30', 'patient_omar', 'pending', 'second opinion'],
    ['Dr. Ayesha Khan', 3, '10:00', 'patient_sara', 'pending', 'medication review'],
    ['Dr. Ayesha Khan', 3, '10:30', 'patient_omar', 'confirmed', 'check-up'],
    ['Dr. Ayesha Khan', 3, '11:00', 'patient_sara', 'pending', 'ECG'],
    ['Dr. Ayesha Khan', 3, '14:00', 'patient_omar', 'confirmed', 'follow-up'],
    ['Dr. Ayesha Khan', 4, '14:00', 'patient_sara', 'confirmed', 'follow-up'],
    ['Dr. Ayesha Khan', 4, '15:30', 'patient_omar', 'pending', 'check-up'],
    ['Dr. Ayesha Khan', 7, '09:30', 'patient_sara', 'confirmed', 'stress test'],
    ['Dr. Ayesha Khan', 7, '11:00', 'patient_omar', 'pending', 'check-up'],
    ['Dr. Ayesha Khan', 9, '15:00', 'patient_omar', 'confirmed', 'follow-up'],
    ['Dr. Ayesha Khan', 10, '10:00', 'patient_sara', 'pending', 'check-up'],
    ['Dr. Ayesha Khan', 14, '09:00', 'patient_omar', 'confirmed', 'annual check-up'],
    ['Dr. Ayesha Khan', 16, '14:30', 'patient_sara', 'pending', 'follow-up'],
    ['Dr. Bilal Ahmed', 0, '10:00', 'patient_omar', 'completed', 'tooth pain'],
    ['Dr. Bilal Ahmed', 2, '11:20', 'patient_sara', 'completed', 'cleaning'],
    ['Dr. Bilal Ahmed', 4, '10:40', 'patient_sara', 'confirmed', 'filling'],
    ['Dr. Bilal Ahmed', 5, '11:00', 'patient_omar', 'pending', 'check-up'],
    ['Dr. Bilal Ahmed', 7, '10:20', 'patient_sara', 'pending', 'cleaning'],
    ['Dr. Bilal Ahmed', 9, '12:00', 'patient_omar', 'confirmed', 'filling'],
  ];

  $created = $skipped = 0;
  foreach ($plan as [$doctorTitle, $offset, $time, $who, $status, $reason]) {
    $doctor = $doctors[$doctorTitle];
    if (!$doctor) {
      continue;
    }
    [$h, $m] = array_map('intval', explode(':', $time));
    $start = $monday->modify("+$offset days")->setTime($h, $m);
    try {
      if ($start <= $slots->now()) {
        // Already happened: store it as history (BookingManager refuses the
        // past).
        $appointment = $storage->create([
          'type' => 'appointment',
          'title' => 'Appointment',
          'field_doctor' => $doctor->id(),
          'field_patient' => $users[$who]->id(),
          'field_start' => $slots->toStorage($start),
          'field_status' => $status,
          'field_reason' => "Demo: $reason",
        ]);
      }
      else {
        $appointment = $manager->book($doctor, $users[$who], $start, "Demo: $reason");
        $appointment->set('field_status', $status);
      }
      $appointment->save();
      $created++;
    }
    catch (SlotUnavailableException $e) {
      // Too soon (minimum notice) or outside the booking window: just skip it.
      $skipped++;
    }
  }
  echo "Demo appointments: $created created, $skipped skipped (too soon to book).\n";
}

echo "Demo data ready.\n";
echo "Logins (password: $password): dr_ayesha, dr_bilal (doctors), reception (receptionist), patient_sara, patient_omar (patients)\n";
