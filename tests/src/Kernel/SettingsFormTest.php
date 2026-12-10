<?php

namespace Drupal\Tests\pulse_analytics\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\pulse_analytics\Form\SettingsForm;

/**
 * Submits the settings form and reads back what it refuses and stores.
 *
 * Test metadata is doc-comment only, for the reason TagRenderTest gives.
 *
 * @group pulse_analytics
 */
class SettingsFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'pulse_analytics'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['pulse_analytics']);
  }

  /**
   * Submits the form with the given self-hosted server and nothing else.
   *
   * @param string $server
   *   The value typed into "Self-hosted server".
   *
   * @return \Drupal\Core\Form\FormState
   *   The form state after validation and, if it passed, submission.
   */
  protected function submitServer($server) {
    $form_state = (new FormState())->setValues([
      'domain' => '',
      'track_admin' => FALSE,
      'api' => '',
      'server' => $server,
    ]);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $form_state);
    return $form_state;
  }

  /**
   * An address that is not an https origin is refused, with a message.
   */
  public function testRefusesServerThatIsNotHttpsOrigin() {
    foreach (['http://analytics.example.com', 'https://analytics.example.com/pulse', 'analytics.example.com'] as $value) {
      $errors = $this->submitServer($value)->getErrors();
      $this->assertArrayHasKey('server', $errors, $value);
      $this->assertStringContainsString('Enter an https address such as https://analytics.example.com.', (string) $errors['server']);
      $this->assertSame('', $this->config('pulse_analytics.settings')->get('server'), $value);
    }
  }

  /**
   * A valid address is stored as a clean origin.
   */
  public function testStoresTheServerAsAnOrigin() {
    $this->assertSame([], $this->submitServer('  HTTPS://Analytics.Example.com:8443/  ')->getErrors());
    $this->assertSame('https://analytics.example.com:8443', $this->config('pulse_analytics.settings')->get('server'));
  }

  /**
   * Emptying the field goes back to Pulse Cloud.
   */
  public function testStoresAnEmptyServer() {
    $this->config('pulse_analytics.settings')->set('server', 'https://analytics.example.com')->save();
    $this->assertSame([], $this->submitServer('')->getErrors());
    $this->assertSame('', $this->config('pulse_analytics.settings')->get('server'));
  }

  /**
   * The update adds the setting, empty, to a site installed before it.
   */
  public function testUpdateAddsAnEmptyServerSetting() {
    $this->config('pulse_analytics.settings')->clear('server')->save();
    $this->assertNull($this->config('pulse_analytics.settings')->get('server'));

    $this->container->get('module_handler')->loadInclude('pulse_analytics', 'install');
    pulse_analytics_update_10103();
    $this->assertSame('', $this->config('pulse_analytics.settings')->get('server'));

    // A second run leaves a stored address alone.
    $this->config('pulse_analytics.settings')->set('server', 'https://analytics.example.com')->save();
    pulse_analytics_update_10103();
    $this->assertSame('https://analytics.example.com', $this->config('pulse_analytics.settings')->get('server'));
  }

}
