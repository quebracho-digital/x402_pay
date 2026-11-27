<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10011 on a site that has price fields from before multicurrency.
 *
 * Found on Ombú's development database: commerce_product declares no
 * storage_schema handler, and the update asked every entity type for one.
 * entity_test declares none either, so this test runs the same path.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class UpdateAmountEurTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'x402_pay',
    'key',
    'entity_test',
    'field',
    'user',
    'system',
    'text',
    'filter',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    $this->installSchema('x402_pay', ['x402_pay_log', 'x402_pay_claim']);
    $this->installConfig(['system', 'x402_pay']);
    FieldStorageConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'type' => 'x402_price',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => ['amount' => '0.01'],
    ])->save();
    EntityTest::create(['name' => 'Old', 'field_price' => ['enabled' => 1, 'amount' => '5']])->save();

    // As the previous release left it: no amount_eur column, no currencies.
    $schema = \Drupal::database()->schema();
    foreach (['entity_test__field_price'] as $table) {
      $schema->dropField($table, 'field_price_amount_eur');
    }
    $config = \Drupal::configFactory()->getEditable('field.field.entity_test.entity_test.field_price');
    $settings = $config->get('settings');
    unset($settings['currencies'], $settings['amounts']);
    $config->set('settings', $settings)->save();
    \Drupal::moduleHandler()->loadInclude('x402_pay', 'install');
  }

  /**
   * The update adds the column, keeps the data and sets the defaults.
   */
  public function testTheUpdateRunsOnAnEntityTypeWithoutSchemaHandler(): void {
    x402_pay_update_10011();
    $this->assertTrue(\Drupal::database()->schema()->fieldExists('entity_test__field_price', 'field_price_amount_eur'));
    $settings = \Drupal::config('field.field.entity_test.entity_test.field_price')->get('settings');
    $this->assertSame(['USD'], $settings['currencies']);
    $this->assertSame([], $settings['amounts']);
    \Drupal::entityTypeManager()->getStorage('entity_test')->resetCache();
    $entity = EntityTest::load(1);
    $this->assertSame('5', $entity->get('field_price')->amount);
    $entity->set('field_price', ['enabled' => 1, 'amount' => '5', 'amount_eur' => '4.60'])->save();
    \Drupal::entityTypeManager()->getStorage('entity_test')->resetCache();
    $this->assertSame('4.60', EntityTest::load(1)->get('field_price')->amount_eur);
  }

  /**
   * Running it twice changes nothing and fails nothing.
   */
  public function testTheUpdateIsIdempotent(): void {
    x402_pay_update_10011();
    x402_pay_update_10011();
    $this->assertTrue(\Drupal::database()->schema()->fieldExists('entity_test__field_price', 'field_price_amount_eur'));
  }

  /**
   * After the update Drupal sees no pending entity or field change.
   */
  public function testNoEntityUpdateIsLeftPending(): void {
    x402_pay_update_10011();
    // A kernel test leaves unrelated entity types uninstalled; only the
    // type that holds the price field must have nothing pending.
    $summary = \Drupal::entityDefinitionUpdateManager()->getChangeSummary();
    $this->assertArrayNotHasKey('entity_test', $summary, json_encode($summary['entity_test'] ?? []));
  }

}
