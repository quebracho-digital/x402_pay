<?php

declare(strict_types=1);

namespace Drupal\x402_pay\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Quebracho\X402\Networks;

/**
 * The prices agents pay, e.g. "USD 1.00 · EUR 0.92 · Arc (USDC)".
 */
#[FieldFormatter(
  id: 'x402_price_default',
  label: new TranslatableMarkup('Price for agents'),
  field_types: ['x402_price'],
)]
class X402PriceFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      if ($item->isPayable()) {
        $network = Networks::all()[$this->getFieldSetting('network')]['label'] ?? $this->getFieldSetting('network');
        $prices = [];
        foreach ($item->prices() as $currency => $amount) {
          $prices[] = "$currency $amount";
        }
        $elements[$delta] = ['#plain_text' => implode(' · ', [...$prices, $network])];
      }
    }
    return $elements;
  }

}
