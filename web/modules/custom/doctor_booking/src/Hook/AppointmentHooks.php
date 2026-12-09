<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\doctor_booking\AppointmentStatus;
use Drupal\doctor_booking\Form\AppointmentFormValidator;
use Drupal\doctor_booking\Notifier;
use Drupal\doctor_booking\SlotGenerator;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Appointment lifecycle: titles, notifications, reminders, UI glue.
 */
class AppointmentHooks {

  use StringTranslationTrait;

  public function __construct(
    protected SlotGenerator $slots,
    protected Notifier $notifier,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    protected MessengerInterface $messenger,
  ) {}

  /**
   * Keeps derived appointment data consistent, however it was created.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    if ($node->bundle() !== 'appointment') {
      return;
    }
    $node->setPromoted(FALSE)->setSticky(FALSE);

    $doctor = $node->get('field_doctor')->entity;
    $patient = $node->get('field_patient')->entity;
    $startValue = (string) $node->get('field_start')->value;

    // The appointment belongs to the patient.
    if ($patient) {
      $node->setOwnerId((int) $patient->id());
    }

    if ($doctor && $startValue !== '') {
      $start = $this->slots->fromStorage($startValue);
      $original = $node->isNew() ? NULL : $node->getOriginal();
      $startChanged = !$original || (string) $original->get('field_start')->value !== $startValue;
      if ($startChanged || $node->get('field_end')->isEmpty()) {
        $node->set('field_end', $this->slots->toStorage($this->slots->computeEnd($doctor, $start)));
      }
      $node->setTitle(sprintf('%s - %s - %s', $doctor->label(), $patient ? $patient->getDisplayName() : '?', $start->format('Y-m-d H:i')));
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for nodes.
   */
  #[Hook('node_insert')]
  public function nodeInsert(NodeInterface $node): void {
    if ($node->bundle() === 'appointment') {
      $this->notifier->appointmentCreated($node);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for nodes.
   */
  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    $original = $node->getOriginal();
    if ($node->bundle() === 'appointment' && $original) {
      if ($original->get('field_status')->value !== $node->get('field_status')->value) {
        $this->notifier->statusChanged($node);
      }
    }
    // Appointment access depends on which user a doctor profile points to.
    if ($node->bundle() === 'doctor' && $original) {
      if ($original->get('field_user')->target_id !== $node->get('field_user')->target_id) {
        node_access_needs_rebuild(TRUE);
      }
    }
    // A doctor may change availability that is already booked. Existing
    // appointments are never removed silently; tell whoever saved the profile.
    if ($node->bundle() === 'doctor') {
      $outside = $this->slots->appointmentsOutsideAvailability($node);
      if ($outside) {
        $this->messenger->addWarning($this->formatPlural(count($outside),
          '1 upcoming appointment is no longer within this doctor\'s availability. Please review it and cancel or move it.',
          '@count upcoming appointments are no longer within this doctor\'s availability. Please review them and cancel or move them.'
        ));
      }
    }
  }

  /**
   * Adds a "Book an appointment" button to the full doctor page.
   */
  #[Hook('node_view')]
  public function nodeView(array &$build, NodeInterface $node, EntityViewDisplayInterface $display, string $view_mode): void {
    if ($node->bundle() === 'doctor' && $view_mode === 'full') {
      $build['doctor_booking_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Book an appointment'),
        '#url' => Url::fromRoute('doctor_booking.book', ['node' => $node->id()]),
        '#attributes' => ['class' => ['button', 'button--primary']],
        '#weight' => 100,
      ];
    }
  }

  /**
   * Queues reminders for confirmed appointments starting soon.
   */
  #[Hook('cron')]
  public function cron(): void {
    $hours = (int) $this->configFactory->get('doctor_booking.settings')->get('reminder_hours');
    if ($hours <= 0) {
      return;
    }
    $now = $this->time->getCurrentTime();
    $format = DateTimeItemInterface::DATETIME_STORAGE_FORMAT;
    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'appointment')
      ->condition('field_status', AppointmentStatus::Confirmed->value)
      ->condition('field_start', gmdate($format, $now), '>')
      ->condition('field_start', gmdate($format, $now + $hours * 3600), '<=');
    $notSent = $query->orConditionGroup()
      ->notExists('field_reminder_sent')
      ->condition('field_reminder_sent', 0);
    $query->condition($notSent);

    $queue = \Drupal::queue('doctor_booking_reminders');
    foreach ($query->execute() as $nid) {
      $queue->createItem(['nid' => (int) $nid]);
    }
  }

  /**
   * People who register themselves on the site become patients.
   */
  #[Hook('user_presave')]
  public function userPresave(UserInterface $account): void {
    if ($account->isNew() && $this->currentUser->isAnonymous() && !$account->getRoles(TRUE)) {
      if ($this->entityTypeManager->getStorage('user_role')->load('patient')) {
        $account->addRole('patient');
      }
    }
  }

  /**
   * Stops staff from double-booking a doctor in the admin appointment form.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (in_array($form_id, ['node_appointment_form', 'node_appointment_edit_form'], TRUE)) {
      $form['#validate'][] = [AppointmentFormValidator::class, 'validate'];
    }
  }

}
