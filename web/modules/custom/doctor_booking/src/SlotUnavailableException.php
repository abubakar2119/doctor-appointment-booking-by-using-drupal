<?php

declare(strict_types=1);

namespace Drupal\doctor_booking;

/**
 * Thrown when a requested time slot cannot be booked (taken, closed, past).
 */
class SlotUnavailableException extends \RuntimeException {}
