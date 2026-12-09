<?php

declare(strict_types=1);

namespace Drupal\Tests\doctor_booking\Kernel;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Cancel link of "My appointments" only shows when it can be used.
 */
#[Group('doctor_booking')]
#[RunTestsInSeparateProcesses]
class CancelLinkTest extends DoctorBookingKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests only appointments that can still be cancelled get a link.
   */
  public function testOnlyCancellableAppointmentsGetLink(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $omar = $this->createUser('omar', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');

    $pending = $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $confirmed = $manager->book($doctor, $sara, $monday->setTime(9, 30));
    $confirmed->set('field_status', 'confirmed')->save();
    $cancelled = $manager->book($doctor, $sara, $monday->setTime(10, 0));
    $manager->cancel($cancelled);
    $completed = $this->storedAppointment($doctor, $sara, '-3 days', 'completed');
    $noShow = $this->storedAppointment($doctor, $sara, '-2 days', 'no_show');
    $startedEarlierToday = $this->storedAppointment($doctor, $sara, '-1 hour', 'confirmed');
    $others = $manager->book($doctor, $omar, $monday->setTime(10, 30));

    $this->container->get('current_user')->setAccount($sara);
    $html = $this->myAppointments();

    $this->assertSame(
      [(int) $pending->id(), (int) $confirmed->id()],
      $this->nidsWithCancelLink($html),
      'pending and confirmed future appointments can be cancelled, nothing else',
    );
    // The others are listed (so the missing link is not just a missing row).
    foreach ([$completed, $noShow, $startedEarlierToday] as $appointment) {
      $this->assertStringContainsString('/node/' . $appointment->id(), $html, 'listed: ' . $appointment->id());
    }
    $this->assertStringNotContainsString('/node/' . $others->id(), $html, "someone else's appointment is not shown");
    $this->assertStringNotContainsString('/appointment/' . $others->id() . '/cancel', $html);
  }

  /**
   * Tests the link follows the cancel cut-off, like the cancel page does.
   */
  public function testNoLinkInsideTheCancelCutOff(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '10:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $appointment = $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 0));
    $this->container->get('current_user')->setAccount($sara);

    $this->assertSame([(int) $appointment->id()], $this->nidsWithCancelLink($this->myAppointments()));

    // The Monday is more than 8 days away; with a 30-day cut-off it is too
    // late for the patient. The cancel page would refuse it, so no link.
    $this->config('doctor_booking.settings')->set('cancel_cutoff_hours', 720)->save();
    $this->assertFalse($this->container->get('doctor_booking.booking_manager')->canCancel($appointment, $sara));
    $this->assertSame([], $this->nidsWithCancelLink($this->myAppointments()));
    $this->assertStringContainsString('/node/' . $appointment->id(), $this->myAppointments());
  }

  /**
   * Tests a link is shown exactly when the cancel rule says so.
   */
  public function testLinkAgreesWithTheCancelRule(): void {
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $manager = $this->container->get('doctor_booking.booking_manager');
    $future = $manager->book($doctor, $sara, $monday->setTime(9, 0));
    $past = $this->storedAppointment($doctor, $sara, '-4 days', 'confirmed');
    $done = $this->storedAppointment($doctor, $sara, '-5 days', 'completed');
    $this->container->get('current_user')->setAccount($sara);

    $withLink = $this->nidsWithCancelLink($this->myAppointments());
    foreach ([$future, $past, $done] as $appointment) {
      $this->assertSame(
        $manager->canCancel($appointment, $sara),
        in_array((int) $appointment->id(), $withLink, TRUE),
        'appointment ' . $appointment->id(),
      );
    }
  }

  /**
   * Tests the field is cacheable per user and for a short time only.
   */
  public function testFieldCacheability(): void {
    $this->createUser('sara', ['patient']);
    $view = Views::getView('my_appointments');
    $view->setDisplay('page_1');
    $metadata = $view->display_handler->getCacheMetadata();

    $this->assertContains('user', $metadata->getCacheContexts());
    $this->assertContains('config:doctor_booking.settings', $metadata->getCacheTags());
    $this->assertSame(60, $metadata->getCacheMaxAge(), 'the cut-off depends on the clock');
  }

  /**
   * Tests the shipped view uses the field and no plain "Cancel" text field.
   */
  public function testShippedViewUsesTheField(): void {
    $fields = View::load('my_appointments')->get('display')['default']['display_options']['fields'];
    $this->assertArrayHasKey('doctor_booking_cancel_link', $fields);
    $this->assertArrayNotHasKey('nothing', $fields);
    $this->assertSame('doctor_booking_cancel_link', $fields['doctor_booking_cancel_link']['plugin_id']);
    $style = View::load('my_appointments')->get('display')['default']['display_options']['style']['options'];
    $this->assertSame('doctor_booking_cancel_link', $style['columns']['doctor_booking_cancel_link']);
    $this->assertArrayHasKey('doctor_booking_cancel_link', $style['info']);
  }

  /**
   * Tests the update hook converts a site that still has the old text field.
   */
  public function testUpdateHookReplacesTheOldCancelField(): void {
    $this->useOldCancelField();
    $this->runUpdate();

    $display = View::load('my_appointments')->get('display')['default']['display_options'];
    $this->assertArrayNotHasKey('nothing', $display['fields']);
    $this->assertSame(
      ['nid', 'field_start', 'field_doctor', 'field_status', 'view_node', 'doctor_booking_cancel_link'],
      array_keys($display['fields']),
      'the link keeps its place after "Details"',
    );
    $this->assertSame('doctor_booking_cancel_link', $display['fields']['doctor_booking_cancel_link']['plugin_id']);
    $this->assertSame('doctor_booking_cancel_link', $display['style']['options']['columns']['doctor_booking_cancel_link']);
    $this->assertArrayNotHasKey('nothing', $display['style']['options']['columns']);
    $this->assertArrayHasKey('doctor_booking_cancel_link', $display['style']['options']['info']);
    $this->assertArrayNotHasKey('nothing', $display['style']['options']['info']);

    // The converted view works.
    $monday = $this->futureMonday();
    $doctor = $this->createDoctor([[1, '09:00', '12:00']]);
    $sara = $this->createUser('sara', ['patient']);
    $future = $this->container->get('doctor_booking.booking_manager')->book($doctor, $sara, $monday->setTime(9, 0));
    $this->storedAppointment($doctor, $sara, '-3 days', 'completed');
    $this->container->get('current_user')->setAccount($sara);
    $this->assertSame([(int) $future->id()], $this->nidsWithCancelLink($this->myAppointments()));

    // Running it again changes nothing.
    $before = View::load('my_appointments')->get('display');
    $this->runUpdate();
    $this->assertSame($before, View::load('my_appointments')->get('display'));
  }

  /**
   * Tests a site that removed the old field does not get the link back.
   */
  public function testUpdateHookRespectsRemovedField(): void {
    $view = View::load('my_appointments');
    $displays = $view->get('display');
    unset($displays['default']['display_options']['fields']['doctor_booking_cancel_link']);
    unset($displays['default']['display_options']['style']['options']['columns']['doctor_booking_cancel_link']);
    unset($displays['default']['display_options']['style']['options']['info']['doctor_booking_cancel_link']);
    $view->set('display', $displays)->save();

    $this->runUpdate();

    $fields = View::load('my_appointments')->get('display')['default']['display_options']['fields'];
    $this->assertSame(['nid', 'field_start', 'field_doctor', 'field_status', 'view_node'], array_keys($fields));
  }

  /**
   * Tests the update hook does nothing when the view is gone.
   */
  public function testUpdateHookWithoutTheView(): void {
    View::load('my_appointments')->delete();
    $this->runUpdate();
    $this->assertNull(View::load('my_appointments'));
  }

  /**
   * Renders "My appointments" for the current user.
   */
  protected function myAppointments(): string {
    $view = Views::getView('my_appointments');
    $build = $view->buildRenderable('page_1');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * The appointments with a Cancel link in the HTML, as sorted node IDs.
   *
   * @return int[]
   *   Node IDs.
   */
  protected function nidsWithCancelLink(string $html): array {
    preg_match_all('~/appointment/(\d+)/cancel~', $html, $matches);
    $nids = array_map('intval', array_unique($matches[1]));
    sort($nids);
    return $nids;
  }

  /**
   * Stores an appointment directly, bypassing the booking rules.
   *
   * @param \Drupal\node\NodeInterface $doctor
   *   The doctor profile.
   * @param \Drupal\user\UserInterface $patient
   *   The patient.
   * @param string $when
   *   The start relative to now, e.g. "-3 days" or "-1 hour".
   * @param string $status
   *   The appointment status.
   */
  protected function storedAppointment(NodeInterface $doctor, UserInterface $patient, string $when, string $status): NodeInterface {
    $slots = $this->container->get('doctor_booking.slot_generator');
    $start = $slots->now()->modify($when);
    $appointment = Node::create([
      'type' => 'appointment',
      'title' => 'Stored',
      'field_doctor' => $doctor->id(),
      'field_patient' => $patient->id(),
      'field_start' => $slots->toStorage($start),
      'field_end' => $slots->toStorage($start->modify('+30 minutes')),
      'field_status' => $status,
    ]);
    $appointment->save();
    return $appointment;
  }

  /**
   * Puts the view back into the state it had before the update.
   */
  protected function useOldCancelField(): void {
    $view = View::load('my_appointments');
    $displays = $view->get('display');
    $options = &$displays['default']['display_options'];

    $old = [
      'id' => 'nothing',
      'table' => 'views',
      'field' => 'nothing',
      'relationship' => 'none',
      'group_type' => 'group',
      'admin_label' => '',
      'plugin_id' => 'custom',
      'label' => '',
      'exclude' => FALSE,
      'alter' => [
        'alter_text' => TRUE,
        'text' => 'Cancel',
        'make_link' => TRUE,
        'path' => '/appointment/{{ nid }}/cancel',
      ],
    ];
    $fields = [];
    foreach ($options['fields'] as $id => $definition) {
      if ($id === 'doctor_booking_cancel_link') {
        $fields['nothing'] = $old;
      }
      else {
        $fields[$id] = $definition;
      }
    }
    $options['fields'] = $fields;

    $style = &$options['style']['options'];
    foreach (['columns', 'info'] as $key) {
      $renamed = [];
      foreach ($style[$key] as $id => $value) {
        if ($id === 'doctor_booking_cancel_link') {
          $id = 'nothing';
          $value = $key === 'columns' ? 'nothing' : $value;
        }
        $renamed[$id] = $value;
      }
      $style[$key] = $renamed;
    }
    unset($style, $options);
    $view->set('display', $displays)->save();
    $this->assertArrayHasKey('nothing', View::load('my_appointments')->get('display')['default']['display_options']['fields']);
  }

  /**
   * Runs doctor_booking_update_10002().
   */
  protected function runUpdate(): void {
    $this->container->get('module_handler')->loadInclude('doctor_booking', 'install');
    doctor_booking_update_10002();
  }

}
