<?php

declare(strict_types=1);

namespace Drupal\x402_pay\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * The reconciler changed a row of the payment log.
 *
 * PaymentEvent says how a sale ended when the request did; this says what the
 * chain showed afterwards: a pending settlement that mined, reverted or
 * lapsed, an authorization spent by someone else. Dispatched once per row
 * changed. A listener that throws is logged and does not stop the run.
 */
final class ReconcileEvent extends Event {

  /**
   * Builds the event.
   *
   * @param int $id
   *   The log row.
   * @param string $outcome
   *   What the chain showed: settled, authorization_used, reverted, dropped
   *   or expired.
   * @param array $entry
   *   The row as it is now.
   * @param array $previous
   *   The row as it was.
   */
  public function __construct(
    public readonly int $id,
    public readonly string $outcome,
    public readonly array $entry,
    public readonly array $previous,
  ) {}

}
