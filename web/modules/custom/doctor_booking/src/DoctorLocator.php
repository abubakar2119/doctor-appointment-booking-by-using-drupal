<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Finds the doctor profile that belongs to a login account.
 */
class DoctorLocator {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * The doctor profile whose "login account" is the given user, if any.
   *
   * If several profiles point at the same account, the oldest one wins.
   */
  public function forAccount(AccountInterface $account): ?NodeInterface {
    if ($account->isAnonymous()) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'doctor')
      ->condition('field_user', $account->id())
      ->sort('nid')
      ->range(0, 1)
      ->execute();
    $doctor = $ids ? $storage->load(reset($ids)) : NULL;
    return $doctor instanceof NodeInterface ? $doctor : NULL;
  }

}
