<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests registration setting defaults, persistence and updates.
 *
 * @group openid_connect
 */
#[Group('openid_connect')]
class RegistrationSettingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['externalauth', 'file', 'openid_connect', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['openid_connect', 'system']);
    require_once DRUPAL_ROOT . '/' . $this->container->get('extension.list.module')->getPath('openid_connect') . '/openid_connect.post_update.php';
  }

  /**
   * Tests the default and form round trip, including config export.
   */
  public function testFormAndExport(): void {
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('openid_connect_client');
    $entity = $storage->create(['id' => 'test', 'label' => 'Test', 'plugin' => 'generic']);
    $this->assertTrue($entity->get('allow_registration'));
    $entity->save();

    $form_object = $manager->getFormObject('openid_connect_client', 'edit')->setEntity($entity);
    $state = new FormState();
    $form = $this->container->get('form_builder')->buildForm($form_object, $state);
    $this->assertSame('checkbox', $form['allow_registration']['#type']);
    $this->assertTrue($form['allow_registration']['#default_value']);

    // EntityForm copies the top-level checkbox value into the config entity.
    $state->setValue('allow_registration', 0);
    $edited = $form_object->buildEntity($form, $state);
    $edited->save();
    $loaded = $storage->loadUnchanged('test');
    $this->assertFalse($loaded->get('allow_registration'));
    $this->assertFalse($loaded->toArray()['allow_registration']);
    $this->assertFalse($this->config('openid_connect.client.test')->get('allow_registration'));

    $form_object = $manager->getFormObject('openid_connect_client', 'edit')->setEntity($loaded);
    $state = new FormState();
    $form = $this->container->get('form_builder')->buildForm($form_object, $state);
    $this->assertFalse($form['allow_registration']['#default_value']);
    $state->setValue('allow_registration', 1);
    $form_object->buildEntity($form, $state)->save();
    $this->assertTrue($storage->loadUnchanged('test')->get('allow_registration'));
  }

  /**
   * Tests idempotent updates, retaining explicit settings and missing plugins.
   */
  public function testUpdate(): void {
    foreach (['legacy' => NULL, 'enabled' => TRUE, 'disabled' => FALSE] as $id => $allow) {
      $config = $this->config('openid_connect.client.' . $id)->setData([
        'id' => $id,
        'label' => $id,
        'plugin' => 'missing_plugin',
        'settings' => ['client_id' => 'preserved-client-id'],
      ]);
      if ($allow !== NULL) {
        $config->set('allow_registration', $allow);
      }
      $config->save();
    }
    $before = $this->config('openid_connect.client.legacy')->getRawData();
    openid_connect_post_update_add_allow_registration();
    $expected = $before + ['allow_registration' => TRUE];
    $actual = $this->config('openid_connect.client.legacy')->getRawData();
    ksort($expected);
    ksort($actual);
    $this->assertSame($expected, $actual);
    $this->assertTrue($this->config('openid_connect.client.enabled')->get('allow_registration'));
    $this->assertFalse($this->config('openid_connect.client.disabled')->get('allow_registration'));

    $after = $this->config('openid_connect.client.legacy')->getRawData();
    openid_connect_post_update_add_allow_registration();
    $this->assertSame($after, $this->config('openid_connect.client.legacy')->getRawData());
    $this->assertFalse($this->config('openid_connect.client.disabled')->get('allow_registration'));
  }

}
