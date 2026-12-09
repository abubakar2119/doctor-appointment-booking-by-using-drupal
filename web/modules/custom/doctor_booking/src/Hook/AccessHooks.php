<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Access rules for appointments and doctor profiles.
 *
 * Appointments are health data, so they are private by default. They use node
 * grants rather than hook_node_access() so the restriction also applies inside
 * Views and entity queries, not just on /node/ID.
 *
 *  - patient: view own appointments.
 *  - doctor:  view + update appointments booked with them.
 *  - staff:   ("manage all appointments") view, update, delete everything.
 *
 * Doctor profiles are public to view. A doctor may update only the profile
 * their login account is linked to ("edit own doctor profile"), which also
 * covers its schedule and time-off rows (Paragraphs follow the host node).
 */
class AccessHooks {

  const REALM_PATIENT = 'doctor_booking_patient';
  const REALM_DOCTOR = 'doctor_booking_doctor';
  const REALM_STAFF = 'doctor_booking_staff';

  /**
   * Implements hook_node_grants().
   */
  #[Hook('node_grants')]
  public function nodeGrants(AccountInterface $account, string $operation): array {
    $grants = [];
    if ($account->isAuthenticated()) {
      $grants[self::REALM_PATIENT] = [(int) $account->id()];
      $grants[self::REALM_DOCTOR] = [(int) $account->id()];
      if ($account->hasPermission('manage all appointments')) {
        $grants[self::REALM_STAFF] = [1];
      }
    }
    return $grants;
  }

  /**
   * Implements hook_node_access_records().
   */
  #[Hook('node_access_records')]
  public function nodeAccessRecords(NodeInterface $node): array {
    if ($node->bundle() !== 'appointment') {
      return [];
    }
    $grants = [[
      'realm' => self::REALM_STAFF,
      'gid' => 1,
      'grant_view' => 1,
      'grant_update' => 1,
      'grant_delete' => 1,
      'priority' => 0,
    ],
    ];
    if ($patientId = $node->get('field_patient')->target_id) {
      $grants[] = [
        'realm' => self::REALM_PATIENT,
        'gid' => (int) $patientId,
        'grant_view' => 1,
        'grant_update' => 0,
        'grant_delete' => 0,
        'priority' => 0,
      ];
    }
    if ($doctorUid = self::doctorUserId($node)) {
      $grants[] = [
        'realm' => self::REALM_DOCTOR,
        'gid' => $doctorUid,
        'grant_view' => 1,
        'grant_update' => 1,
        'grant_delete' => 0,
        'priority' => 0,
      ];
    }
    return $grants;
  }

  /**
   * Implements hook_ENTITY_TYPE_access() for nodes.
   *
   * Lets a doctor update the doctor profile linked to their own account.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $op, AccountInterface $account): AccessResultInterface {
    if ($node->bundle() !== 'doctor' || $op !== 'update') {
      return AccessResult::neutral();
    }
    $isOwnProfile = $account->isAuthenticated()
      && $account->hasPermission('edit own doctor profile')
      && (int) $node->get('field_user')->target_id === (int) $account->id();
    return AccessResult::allowedIf($isOwnProfile)
      ->addCacheableDependency($node)
      ->cachePerUser()
      ->cachePerPermissions();
  }

  /**
   * Internal notes are for the doctor and clinic staff only.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($field_definition->getTargetEntityTypeId() !== 'node') {
      return AccessResult::neutral();
    }
    // The login account of a doctor profile decides who controls it, so only
    // staff may change it; a doctor editing their own profile cannot.
    if ($field_definition->getName() === 'field_user') {
      $isStaff = $account->hasPermission('manage all appointments') || $account->hasPermission('bypass node access');
      if ($operation === 'edit' && !$isStaff) {
        return AccessResult::forbidden()->cachePerPermissions();
      }
      return AccessResult::neutral()->cachePerPermissions();
    }
    if ($field_definition->getName() !== 'field_internal_notes') {
      return AccessResult::neutral();
    }
    if ($account->hasPermission('manage all appointments') || $account->hasPermission('bypass node access')) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    $node = $items?->getEntity();
    if ($node instanceof NodeInterface && $account->isAuthenticated() && self::doctorUserId($node) === (int) $account->id()) {
      return AccessResult::allowed()->cachePerPermissions()->cachePerUser()->addCacheableDependency($node);
    }
    return AccessResult::forbidden()->cachePerPermissions()->cachePerUser();
  }

  /**
   * The user account that belongs to the appointment's doctor profile.
   */
  public static function doctorUserId(NodeInterface $appointment): int {
    if (!$appointment->hasField('field_doctor')) {
      return 0;
    }
    $doctor = $appointment->get('field_doctor')->entity;
    return $doctor && $doctor->hasField('field_user') ? (int) $doctor->get('field_user')->target_id : 0;
  }

}
