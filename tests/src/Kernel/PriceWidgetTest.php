<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The form an editor sees on an entity that agents can pay to read.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class PriceWidgetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['x402_pay', 'key', 'entity_test', 'field', 'user', 'system', 'text', 'filter'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'x402_pay']);
  }

  /**
   * The widget's form element for a new entity, with these field settings.
   */
  private function element(array $settings): array {
    FieldStorageConfig::create(['field_name' => 'field_price', 'entity_type' => 'entity_test', 'type' => 'x402_price'])->save();
    $field = FieldConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => $settings,
    ]);
    $field->save();
    $items = EntityTest::create(['type' => 'entity_test'])->get('field_price');
    // The form builder gives every delta an item before the widget runs.
    $items->appendItem();
    $widget = $this->container->get('plugin.manager.field.widget')->createInstance('x402_price_default', [
      'field_definition' => $field,
      'settings' => [],
      'third_party_settings' => [],
    ]);
    $form = [];
    return $widget->formElement($items, 0, [], $form, new FormState());
  }

  /**
   * New entities are charged by default: the field exists to sell them.
   */
  public function testNewEntitiesAreChargedByDefault(): void {
    $this->assertTrue($this->element([])['enabled']['#default_value']);
  }

  /**
   * Without permission to override, the editor only sees the switch.
   */
  public function testNoOwnPriceUnlessTheFieldAllowsIt(): void {
    $element = $this->element(['allow_override' => FALSE]);
    $this->assertArrayHasKey('enabled', $element);
    $this->assertArrayNotHasKey('amount', $element);
    $this->assertArrayNotHasKey('amount_eur', $element);
  }

  /**
   * When allowed, the editor may set a price in dollars.
   */
  public function testOwnPriceInDollarsWhenAllowed(): void {
    $element = $this->element(['allow_override' => TRUE]);
    $this->assertArrayHasKey('amount', $element);
    $this->assertArrayNotHasKey('amount_eur', $element, 'No euro price on a field that sells in dollars only.');
  }

  /**
   * A field that also sells in euros offers an own euro price.
   */
  public function testOwnPriceInEurosWhenTheFieldSellsInEuros(): void {
    $element = $this->element(['allow_override' => TRUE, 'currencies' => ['USD', 'EUR'], 'amounts' => ['EUR' => '0.92']]);
    $this->assertArrayHasKey('amount_eur', $element);
  }

  /**
   * The switch says what an agent pays by default, in every currency sold.
   */
  public function testSwitchNamesTheDefaultPrices(): void {
    $element = $this->element(['amount' => '1.00', 'currencies' => ['USD', 'EUR'], 'amounts' => ['EUR' => '0.92']]);
    $title = (string) $element['enabled']['#title'];
    $this->assertStringContainsString('USD 1.00', $title);
    $this->assertStringContainsString('EUR 0.92', $title);
  }

}
