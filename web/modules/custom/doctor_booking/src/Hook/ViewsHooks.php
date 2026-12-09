<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Makes the module's own Views field available.
 */
class ViewsHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_views_data_alter().
   *
   * Adds the "Cancel link" field to content (nodes), see
   * Plugin\views\field\CancelLink.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    $data['node_field_data']['doctor_booking_cancel_link'] = [
      'title' => $this->t('Cancel link (appointment)'),
      'help' => $this->t('A link to cancel an appointment, shown only while the viewer may still cancel it.'),
      'field' => ['id' => 'doctor_booking_cancel_link'],
    ];
  }

}
