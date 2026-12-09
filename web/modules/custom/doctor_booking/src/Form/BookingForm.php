<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\SlotGenerator;
use Drupal\doctor_booking\SlotUnavailableException;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Patient booking form: pick a date, pick a free slot, confirm.
 *
 * Changing the date reloads the list of free slots over AJAX.
 */
class BookingForm extends FormBase {

  public function __construct(
    protected SlotGenerator $slots,
    protected BookingManager $bookingManager,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('doctor_booking.slot_generator'),
      $container->get('doctor_booking.booking_manager'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'doctor_booking_booking_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $doctor = NULL): array {
    if ($doctor) {
      $form_state->set('doctor_nid', $doctor->id());
    }
    $doctor = $this->loadDoctor($form_state);
    $tz = $this->slots->getClinicTimeZone();
    $today = $this->slots->now()->setTime(0, 0);
    $window = (int) $this->config('doctor_booking.settings')->get('booking_window_days');

    $details = [];
    if (!$doctor->get('field_clinic')->isEmpty()) {
      $details[] = $this->t('Clinic: @clinic', ['@clinic' => $doctor->get('field_clinic')->value]);
    }
    if (!$doctor->get('field_fee')->isEmpty()) {
      $details[] = $this->t('Fee: @fee', ['@fee' => $doctor->get('field_fee')->value]);
    }
    $details[] = $this->t('Appointment length: @min minutes', ['@min' => $this->slots->slotMinutes($doctor)]);
    $details[] = $this->t('Times are shown in @tz.', ['@tz' => $tz->getName()]);
    $form['info'] = [
      '#theme' => 'item_list',
      '#items' => $details,
    ];

    $form['date'] = [
      '#type' => 'date',
      '#title' => $this->t('Date'),
      '#required' => TRUE,
      '#attributes' => [
        'min' => $today->format('Y-m-d'),
        'max' => $today->modify("+{$window} days")->format('Y-m-d'),
      ],
      '#ajax' => [
        'callback' => '::refreshSlots',
        'wrapper' => 'doctor-booking-slots',
        'event' => 'change',
      ],
      // Changing the date must not complain about the (stale) slot choice.
      '#limit_validation_errors' => [['date']],
    ];

    $form['slots'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'doctor-booking-slots'],
    ];
    if ($day = $this->selectedDay($form_state)) {
      $free = $this->slots->freeSlots($doctor, $day);
      if ($free) {
        $form['slots']['slot'] = [
          '#type' => 'radios',
          '#title' => $this->t('Available times'),
          '#options' => array_map(static fn(\DateTimeImmutable $s) => $s->format('g:i A'), $free),
          '#required' => TRUE,
        ];
      }
      else {
        $form['slots']['none'] = ['#markup' => '<p>' . $this->t('No free times on this day. Please choose another date.') . '</p>'];
      }
    }

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reason for visit (optional)'),
      '#description' => $this->t('Keep it short. Please do not enter sensitive medical details here.'),
      '#rows' => 3,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Book appointment'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * AJAX callback: returns the refreshed slot list.
   */
  public function refreshSlots(array &$form, FormStateInterface $form_state): array {
    return $form['slots'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // The date field refreshes the slot list over AJAX; only the Book button
    // needs a chosen slot.
    if (($form_state->getTriggeringElement()['#type'] ?? '') !== 'submit') {
      return;
    }
    if ($form_state->getValue('slot') === NULL || $form_state->getValue('slot') === '') {
      $form_state->setErrorByName('date', $this->t('Please choose a date and one of the available times.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $doctor = $this->loadDoctor($form_state);
    $day = $this->selectedDay($form_state);
    $time = (string) $form_state->getValue('slot');
    $start = $day ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day->format('Y-m-d') . ' ' . $time, $this->slots->getClinicTimeZone()) : FALSE;
    if (!$start) {
      $this->messenger()->addError($this->t('That time is not valid.'));
      $form_state->setRebuild();
      return;
    }

    try {
      $this->bookingManager->book($doctor, $this->currentUser(), $start, trim((string) $form_state->getValue('reason')));
      $this->messenger()->addStatus($this->t('Your appointment with @doctor on @when has been requested. You will receive an email.', [
        '@doctor' => $doctor->label(),
        '@when' => $start->format('l, j F Y \a\t g:i A'),
      ]));
      $form_state->setRedirect('view.my_appointments.page_1');
    }
    catch (SlotUnavailableException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild();
    }
  }

  /**
   * Loads the doctor node the form was opened for.
   */
  protected function loadDoctor(FormStateInterface $form_state): NodeInterface {
    return $this->entityTypeManager->getStorage('node')->load($form_state->get('doctor_nid'));
  }

  /**
   * The chosen date in the clinic time zone, if valid.
   */
  protected function selectedDay(FormStateInterface $form_state): ?\DateTimeImmutable {
    $value = $form_state->getValue('date');
    if (!is_string($value) || $value === '') {
      return NULL;
    }
    return \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->slots->getClinicTimeZone()) ?: NULL;
  }

}
