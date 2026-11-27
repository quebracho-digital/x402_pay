<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

/**
 * What happened while one payment ran: filled by the facilitator steps.
 */
final class PaymentRun {

  /**
   * The facilitator's settle receipt, once it was asked.
   *
   * @var array<string, mixed>|null
   */
  public ?array $settlement = NULL;

  /**
   * Who the facilitator says paid, once it verified.
   */
  public ?string $payer = NULL;

}
