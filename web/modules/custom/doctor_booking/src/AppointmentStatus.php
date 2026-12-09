<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

/**
 * Allowed values of the appointment "field_status" field.
 */
enum AppointmentStatus: string {

  case Pending = 'pending';
  case Confirmed = 'confirmed';
  case Cancelled = 'cancelled';
  case Completed = 'completed';
  case NoShow = 'no_show';

  /**
   * Whether the appointment still counts as upcoming (can be cancelled).
   */
  public function isActive(): bool {
    return match ($this) {
      self::Pending, self::Confirmed => TRUE,
      default => FALSE,
    };
  }

  /**
   * Human-readable label (same as the field's allowed values).
   */
  public function label(): string {
    return match ($this) {
      self::Pending => 'Pending',
      self::Confirmed => 'Confirmed',
      self::Cancelled => 'Cancelled',
      self::Completed => 'Completed',
      self::NoShow => 'No-show',
    };
  }

}
