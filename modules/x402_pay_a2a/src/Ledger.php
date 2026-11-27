<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Quebracho\X402\LedgerUnavailableException;
use Quebracho\X402\PaymentLedger;

/**
 * What each A2A payment has become, kept across requests and processes.
 *
 * The claim is x402_pay's table (x402_pay_claim): a unique key, so of any
 * number of concurrent requests exactly one inserts it. Here its `created`
 * column holds the claim's expiry, and an expired claim is taken over by one
 * UPDATE that only the first to run can win. The state (settled, receipt,
 * the answer to replay) lives in the expirable key-value store as JSON. The
 * keys are in a namespace of their own ("a2a:"), so an HTTP claim is never
 * mistaken for an A2A one; the chain's nonce stops the same payment being
 * spent on both.
 */
final class Ledger implements PaymentLedger {

  private const TABLE = 'x402_pay_claim';

  private const STATES = 'x402_pay_a2a_ledger';

  private const OPEN = 'x402_pay_a2a_open';

  /**
   * The expiry this process wrote on each claim it holds, by row key.
   *
   * @var array<string, int>
   */
  private array $owned = [];

  public function __construct(
    private readonly Connection $database,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function claim(string $key, int $ttl): bool {
    $id = self::id($key);
    $now = $this->time->getCurrentTime();
    $until = $now + max(1, $ttl);
    try {
      $this->database->insert(self::TABLE)->fields(['claim_key' => $id, 'created' => $until])->execute();
      $this->owned[$id] = $until;
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      // Taken: unless its time is up, and this is the first to say so.
    }
    catch (\Exception $e) {
      // Not recorded, so not proven fresh.
      throw new LedgerUnavailableException('The ledger cannot claim.', 0, $e);
    }
    try {
      $taken = $this->database->update(self::TABLE)
        ->fields(['created' => $until])
        ->condition('claim_key', $id)
        ->condition('created', $now, '<=')
        ->execute();
      if ($taken === 1) {
        // The old state belonged to the old claim.
        $this->keyValue->get(self::STATES)->delete($id);
        $this->owned[$id] = $until;
      }
      return $taken === 1;
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The ledger cannot claim.', 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $key): ?array {
    $id = self::id($key);
    try {
      $json = $this->keyValue->get(self::STATES)->get($id);
      if (is_string($json)) {
        $state = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
        return is_array($state) ? $state : NULL;
      }
      $expiry = $this->database->select(self::TABLE, 'c')
        ->fields('c', ['created'])
        ->condition('claim_key', $id)
        ->execute()
        ->fetchField();
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The ledger cannot be read.', 0, $e);
    }
    // A claim with no state yet: in progress.
    return $expiry !== FALSE && (int) $expiry > $this->time->getCurrentTime() ? ['status' => 'claimed'] : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function put(string $key, array $state, int $ttl): void {
    $id = self::id($key);
    try {
      $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $until = $this->time->getCurrentTime() + max(1, $ttl);
      $this->database->merge(self::TABLE)
        ->keys(['claim_key' => $id])
        ->fields(['created' => $until])
        ->execute();
      // Whoever puts the state holds the claim from here on.
      $this->owned[$id] = $until;
      $this->keyValue->get(self::STATES)->setWithExpire($id, $json, max(1, $ttl));
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The ledger cannot keep the state.', 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function release(string $key): void {
    $id = self::id($key);
    // Only a claim this process still holds: one that expired and was taken
    // over by another request is that request's, and stays.
    if (!isset($this->owned[$id])) {
      return;
    }
    $until = $this->owned[$id];
    unset($this->owned[$id]);
    try {
      $released = $this->database->delete(self::TABLE)
        ->condition('claim_key', $id)
        ->condition('created', $until)
        ->execute();
      if ($released === 1) {
        $this->keyValue->get(self::STATES)->delete($id);
        $this->keyValue->get(self::OPEN)->delete($id);
      }
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The ledger cannot release.', 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function open(string $key, array $ref, int $ttl): void {
    $id = self::id($key);
    try {
      $open = $this->keyValue->get(self::OPEN);
      $before = $open->get($id);
      $opened = is_array($before) && is_int($before['ref']['opened'] ?? NULL)
        ? $before['ref']['opened']
        : (is_int($ref['opened'] ?? NULL) ? $ref['opened'] : $this->time->getCurrentTime());
      $open->setWithExpire($id, ['key' => $key, 'ref' => ['opened' => $opened] + $ref], max(1, $ttl));
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The ledger cannot list the payment.', 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function openKeys(int $limit): array {
    $keys = [];
    if ($limit < 1) {
      return $keys;
    }
    foreach ($this->openEntries($limit) as $entry) {
      if (is_array($entry) && is_string($entry['key'] ?? NULL) && is_array($entry['ref'] ?? NULL)) {
        $keys[$entry['key']] = $entry['ref'];
      }
    }
    return $keys;
  }

  /**
   * At most $limit entries of the open payments, without loading them all.
   *
   * @return iterable<mixed>
   *   The stored entries.
   */
  private function openEntries(int $limit): iterable {
    $open = $this->keyValue->get(self::OPEN);
    try {
      // The names first (the expirable store keeps them in this table), then
      // only those entries.
      $names = $this->database->select('key_value_expire', 'k')
        ->fields('k', ['name'])
        ->condition('collection', self::OPEN)
        ->condition('expire', $this->time->getCurrentTime(), '>')
        ->range(0, $limit)
        ->execute()
        ->fetchCol();
      return $open->getMultiple($names);
    }
    catch (\Exception) {
      // Another backend: read it all, and use $limit of it.
      return array_slice($open->getAll(), 0, $limit);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function close(string $key): void {
    $this->keyValue->get(self::OPEN)->delete(self::id($key));
  }

  /**
   * The row key of a ledger key: namespaced, and short enough for the column.
   */
  private static function id(string $key): string {
    return 'a2a:' . substr(hash('sha256', $key), 0, 60);
  }

}
