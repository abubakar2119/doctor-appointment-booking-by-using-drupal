<?php

declare(strict_types=1);

namespace Drupal\doctor_booking\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\doctor_booking\DoctorLocator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Sends a doctor to the edit form of their own profile.
 *
 * The doctor does not need to know the node ID: /my-doctor-profile finds the
 * doctor profile whose login account is the current user.
 */
class ProfileController extends ControllerBase {

  public function __construct(protected DoctorLocator $doctorLocator) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('doctor_booking.doctor_locator'));
  }

  /**
   * Redirects to the edit form of the current user's doctor profile.
   */
  public function myProfile(): RedirectResponse {
    $doctor = $this->doctorLocator->forAccount($this->currentUser());

    if (!$doctor) {
      $this->messenger()->addWarning($this->t('No doctor profile is linked to your account yet. Please ask reception to link it.'));
      return new RedirectResponse(Url::fromRoute('view.doctor_dashboard.page_1')->toString());
    }

    $nid = (int) $doctor->id();
    $edit = Url::fromRoute('entity.node.edit_form', ['node' => $nid], [
      // After saving, show the public profile so the doctor sees the result.
      'query' => ['destination' => Url::fromRoute('entity.node.canonical', ['node' => $nid])->toString()],
    ]);
    return new RedirectResponse($edit->toString());
  }

}
