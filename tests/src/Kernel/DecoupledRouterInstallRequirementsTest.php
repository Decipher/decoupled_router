<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_router\Kernel;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the install time Redirect check the way core runs it.
 *
 * Core checks a module before it is installed, so decoupled_router is not
 * enabled here.
 *
 * @group decoupled_router
 */
#[Group('decoupled_router')]
#[RunTestsInSeparateProcesses]
final class DecoupledRouterInstallRequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'path',
    'path_alias',
    'link',
    'views',
    'redirect',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!interface_exists('Drupal\\Core\\Extension\\InstallRequirementsInterface')) {
      self::markTestSkipped('Install requirements classes arrived in Drupal 11.2.');
    }
    require_once $this->root . '/core/includes/install.inc';
  }

  /**
   * Makes the extension.list.module service report a Redirect version.
   */
  protected function mockRedirectVersion(string $version): void {
    $module_list = $this->container->get('extension.list.module');
    $redirect = clone $module_list->get('redirect');
    $redirect->info['version'] = $version;

    $mock = $this->createMock(ModuleExtensionList::class);
    $mock->method('get')->willReturnCallback(
      fn(string $name) => $name === 'redirect' ? $redirect : $module_list->get($name)
    );
    $this->container->set('extension.list.module', $mock);
  }

  /**
   * Tests that an old Redirect release stops the module installing.
   */
  public function testOldRedirectBlocksInstall(): void {
    $this->mockRedirectVersion('8.x-1.10');

    self::assertFalse(drupal_check_module('decoupled_router'));
    self::assertSame(
      ['The Redirect module must be version 1.12 or greater.'],
      array_map(strval(...), $this->container->get('messenger')->messagesByType('error'))
    );
  }

  /**
   * Tests that a current Redirect release lets the module install.
   */
  public function testCurrentRedirectAllowsInstall(): void {
    $this->mockRedirectVersion('8.x-1.12');

    self::assertTrue(drupal_check_module('decoupled_router'));
  }

}
