<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\SlotGenerator;
use Drupal\doctor_booking\SlotUnavailableException;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirmation step of a booking: the chosen slot, an optional reason, confirm.
 *
 * The patient picks the slot in the list (BookingController), so the doctor and
 * the start time arrive as arguments and are never taken from submitted values.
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
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\node\NodeInterface|null $doctor
   *   The "doctor" node being booked.
   * @param \DateTimeImmutable|null $start
   *   The chosen slot start, in the clinic time zone.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $doctor = NULL, ?\DateTimeImmutable $start = NULL): array {
    if ($doctor && $start) {
      $form_state->set('doctor_nid', $doctor->id());
      $form_state->set('start', $start->getTimestamp());
    }
    $doctor = $this->loadDoctor($form_state);
    $start = $this->chosenStart($form_state);
    $end = $this->slots->computeEnd($doctor, $start);

    $details = [
      $this->t('Doctor: @doctor', ['@doctor' => $doctor->label()]),
      $this->t('When: @when', ['@when' => $start->format('l, j F Y') . ', ' . $start->format('g:i A') . ' - ' . $end->format('g:i A')]),
    ];
    if (!$doctor->get('field_clinic')->isEmpty()) {
      $details[] = $this->t('Clinic: @clinic', ['@clinic' => $doctor->get('field_clinic')->value]);
    }
    if (!$doctor->get('field_fee')->isEmpty()) {
      $details[] = $this->t('Fee: @fee', ['@fee' => $doctor->get('field_fee')->value]);
    }
    $details[] = $this->t('Times are shown in @tz.', ['@tz' => $this->slots->getClinicTimeZone()->getName()]);
    $form['info'] = [
      '#theme' => 'item_list',
      '#items' => $details,
    ];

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
    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Choose another time'),
      '#url' => $this->listUrl($doctor, $start),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $doctor = $this->loadDoctor($form_state);
    $start = $this->chosenStart($form_state);

    try {
      $this->bookingManager->book($doctor, $this->currentUser(), $start, trim((string) $form_state->getValue('reason')));
      $this->messenger()->addStatus($this->t('Your appointment with @doctor on @when has been requested. You will receive an email.', [
        '@doctor' => $doctor->label(),
        '@when' => $start->format('l, j F Y \a\t g:i A'),
      ]));
      $form_state->setRedirect('view.my_appointments.page_1');
    }
    catch (SlotUnavailableException $e) {
      // Taken by someone else in the meantime: back to the list of that week.
      $this->messenger()->addError($e->getMessage());
      $form_state->setRedirectUrl($this->listUrl($doctor, $start));
    }
  }

  /**
   * Loads the doctor node the form was opened for.
   */
  protected function loadDoctor(FormStateInterface $form_state): NodeInterface {
    return $this->entityTypeManager->getStorage('node')->load($form_state->get('doctor_nid'));
  }

  /**
   * The chosen slot start, in the clinic time zone.
   */
  protected function chosenStart(FormStateInterface $form_state): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . (int) $form_state->get('start')))
      ->setTimezone($this->slots->getClinicTimeZone());
  }

  /**
   * The slot list of the week containing the chosen slot.
   */
  protected function listUrl(NodeInterface $doctor, \DateTimeImmutable $start): Url {
    return Url::fromRoute('doctor_booking.book', ['node' => $doctor->id()], [
      'query' => ['date' => $start->format('Y-m-d')],
    ]);
  }

}
