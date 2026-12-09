<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\SlotGenerator;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirmation form shown before an appointment is cancelled.
 */
class CancelAppointmentForm extends ConfirmFormBase {

  /**
   * The appointment being cancelled.
   */
  protected ?NodeInterface $appointment = NULL;

  public function __construct(
    protected BookingManager $bookingManager,
    protected SlotGenerator $slots,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('doctor_booking.booking_manager'),
      $container->get('doctor_booking.slot_generator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'doctor_booking_cancel_appointment';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $this->appointment = $node;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    $when = $this->slots->fromStorage((string) $this->appointment->get('field_start')->value)->format('l, j F Y \a\t g:i A');
    return $this->t('Cancel the appointment on @when?', ['@when' => $when]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The slot becomes available to other patients and the doctor is notified. This cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Cancel appointment');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText() {
    return $this->t('Keep appointment');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('view.my_appointments.page_1');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->bookingManager->cancel($this->appointment);
    $this->messenger()->addStatus($this->t('The appointment has been cancelled.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
