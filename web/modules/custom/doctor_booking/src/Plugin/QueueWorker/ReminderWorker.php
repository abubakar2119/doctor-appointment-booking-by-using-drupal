<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\doctor_booking\AppointmentStatus;
use Drupal\doctor_booking\Notifier;
use Drupal\doctor_booking\SlotGenerator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends one appointment reminder per queue item (filled by hook_cron()).
 */
#[QueueWorker(
  id: 'doctor_booking_reminders',
  title: new TranslatableMarkup('Appointment reminders'),
  cron: ['time' => 30],
)]
class ReminderWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Notifier $notifier,
    protected SlotGenerator $slots,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('doctor_booking.notifier'),
      $container->get('doctor_booking.slot_generator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $appointment = $this->entityTypeManager->getStorage('node')->load($data['nid'] ?? 0);
    if (!$appointment || $appointment->bundle() !== 'appointment') {
      return;
    }
    // Re-check: it may be cancelled, already reminded, or in the past by now.
    $confirmed = $appointment->get('field_status')->value === AppointmentStatus::Confirmed->value;
    $start = $this->slots->fromStorage((string) $appointment->get('field_start')->value);
    if (!$confirmed || $appointment->get('field_reminder_sent')->value || $start <= $this->slots->now()) {
      return;
    }
    if ($this->notifier->reminder($appointment)) {
      $appointment->set('field_reminder_sent', TRUE)->save();
    }
  }

}
