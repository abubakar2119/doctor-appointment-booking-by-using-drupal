<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Plugin\views\field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\doctor_booking\BookingManager;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A "Cancel" link for an appointment, shown only while it can be cancelled.
 *
 * The decision is BookingManager::canCancel(), the same rule the cancel page
 * enforces: the appointment must be active and in the future, and a patient
 * must still be before the cancel cut-off. So completed, past, cancelled and
 * too-late appointments get no link instead of a link that is refused.
 */
#[ViewsField('doctor_booking_cancel_link')]
class CancelLink extends FieldPluginBase implements CacheableDependencyInterface {

  /**
   * The link depends on the clock (cancel cut-off), so cache it only briefly.
   */
  const MAX_AGE = 60;

  /**
   * Constructs the field handler.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\doctor_booking\BookingManager $bookingManager
   *   Knows the cancel rules.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The viewer.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected BookingManager $bookingManager,
    protected AccountInterface $currentUser,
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
      $container->get('doctor_booking.booking_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    // Computed from the appointment: nothing to add to the query.
  }

  /**
   * {@inheritdoc}
   */
  public function clickSortable(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function usesGroupBy(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    // No link means no output: do not print an empty wrapper.
    $options['hide_empty']['default'] = TRUE;
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $appointment = $this->getEntity($values);
    if (!$appointment || !$this->bookingManager->canCancel($appointment, $this->currentUser)) {
      return '';
    }
    return [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('doctor_booking.cancel', ['node' => $appointment->id()]),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    // Who may cancel depends on who is looking.
    return ['user'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    // The cancel cut-off is a setting.
    return ['config:doctor_booking.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return self::MAX_AGE;
  }

}
