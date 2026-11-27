<?php

declare(strict_types=1);

namespace Drupal\x402_pay\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A checkbox to charge for this entity, and its own price when allowed.
 */
#[FieldWidget(
  id: 'x402_price_default',
  label: new TranslatableMarkup('Charge over x402'),
  field_types: ['x402_price'],
)]
class X402PriceWidget extends WidgetBase {

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $element += ['#type' => 'fieldset'];
    $element['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Charge AI agents for this (@prices by default)', ['@prices' => $this->defaultPrices()]),
      // New entities are charged: the field exists to sell them.
      '#default_value' => $items[$delta]->enabled ?? TRUE,
    ];
    if ($this->getFieldSetting('allow_override')) {
      $element['amount'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Own price in USD'),
        '#description' => $this->t('Empty: the default price in dollars.'),
        '#default_value' => $items[$delta]->amount,
        '#size' => 12,
      ];
    }
    if ($this->getFieldSetting('allow_override') && in_array('EUR', (array) $this->getFieldSetting('currencies'), TRUE)) {
      $element['amount_eur'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Own price in EUR'),
        '#description' => $this->t('Empty: the default price in euros.'),
        '#default_value' => $items[$delta]->amount_eur,
        '#size' => 12,
      ];
    }
    return $element;
  }

  /**
   * The field's own prices, as "USD 1.00 · EUR 0.92".
   */
  private function defaultPrices(): string {
    $amounts = ['USD' => (string) $this->getFieldSetting('amount')] + (array) $this->getFieldSetting('amounts');
    $prices = [];
    foreach ((array) $this->getFieldSetting('currencies') as $currency) {
      $prices[] = $currency . ' ' . ($amounts[$currency] ?? '');
    }
    return implode(' · ', $prices);
  }

}
