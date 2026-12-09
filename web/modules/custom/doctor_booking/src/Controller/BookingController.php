<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\doctor_booking\BookingManager;
use Drupal\doctor_booking\Form\BookingForm;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Booking entry points: /doctor/{node}/book and the cancel access check.
 */
class BookingController extends ControllerBase {

  public function __construct(protected BookingManager $bookingManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('doctor_booking.booking_manager'));
  }

  /**
   * Shows the booking form; anonymous visitors are sent to log in first.
   */
  public function book(NodeInterface $node): array|RedirectResponse {
    if ($this->currentUser()->isAnonymous()) {
      $this->messenger()->addStatus($this->t('Please log in or register to book an appointment.'));
      $login = Url::fromRoute('user.login', [], [
        'query' => ['destination' => Url::fromRoute('doctor_booking.book', ['node' => $node->id()])->toString()],
      ]);
      return new RedirectResponse($login->toString());
    }
    return $this->formBuilder()->getForm(BookingForm::class, $node);
  }

  /**
   * Title callback of the booking page.
   */
  public function bookTitle(NodeInterface $node): string {
    return (string) $this->t('Book an appointment with @doctor', ['@doctor' => $node->label()]);
  }

  /**
   * Only published doctor profiles can be booked, by users allowed to book.
   */
  public function bookAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    $isDoctor = $node->bundle() === 'doctor' && $node->isPublished();
    // Anonymous users pass here and are redirected to the login form.
    $mayBook = $account->isAnonymous() || $account->hasPermission('book appointments');
    return AccessResult::allowedIf($isDoctor && $mayBook)
      ->addCacheableDependency($node)
      ->cachePerPermissions();
  }

  /**
   * Cancel link access: own appointment, doctor or staff; rules in the manager.
   */
  public function cancelAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    return AccessResult::allowedIf($this->bookingManager->canCancel($node, $account))
      ->addCacheableDependency($node)
      ->cachePerUser()
      ->cachePerPermissions()
      // Depends on the current time (cut-off hours): do not cache for long.
      ->setCacheMaxAge(60);
  }

}
