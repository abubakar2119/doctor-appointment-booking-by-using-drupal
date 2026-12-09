<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Admin settings: /admin/config/services/doctor-booking.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'doctor_booking_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['doctor_booking.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('doctor_booking.settings');
    $form['booking_window_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Booking window (days)'),
      '#description' => $this->t('How many days ahead patients can book.'),
      '#min' => 1,
      '#default_value' => $config->get('booking_window_days'),
      '#required' => TRUE,
    ];
    $form['min_notice_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum notice (hours)'),
      '#description' => $this->t('A slot cannot be booked closer than this to its start time.'),
      '#min' => 0,
      '#default_value' => $config->get('min_notice_hours'),
      '#required' => TRUE,
    ];
    $form['cancel_cutoff_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Cancellation cut-off (hours)'),
      '#description' => $this->t('Patients cannot cancel closer than this to the start time (staff and doctors always can).'),
      '#min' => 0,
      '#default_value' => $config->get('cancel_cutoff_hours'),
      '#required' => TRUE,
    ];
    $form['reminder_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Reminder (hours before)'),
      '#description' => $this->t('Email confirmed patients this many hours before the visit. 0 turns reminders off. Needs cron to run regularly.'),
      '#min' => 0,
      '#default_value' => $config->get('reminder_hours'),
      '#required' => TRUE,
    ];
    $form['auto_confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Confirm new appointments automatically'),
      '#description' => $this->t('If off, new appointments are "Pending" until the doctor or staff confirms them.'),
      '#default_value' => $config->get('auto_confirm'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('doctor_booking.settings')
      ->set('booking_window_days', (int) $form_state->getValue('booking_window_days'))
      ->set('min_notice_hours', (int) $form_state->getValue('min_notice_hours'))
      ->set('cancel_cutoff_hours', (int) $form_state->getValue('cancel_cutoff_hours'))
      ->set('reminder_hours', (int) $form_state->getValue('reminder_hours'))
      ->set('auto_confirm', (bool) $form_state->getValue('auto_confirm'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
