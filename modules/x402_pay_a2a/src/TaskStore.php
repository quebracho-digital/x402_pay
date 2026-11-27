<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Quebracho\X402\A2aTaskStore;
use Quebracho\X402\LedgerUnavailableException;

/**
 * The A2A tasks, in Drupal's expirable key-value store.
 *
 * One record per task id, as JSON (never PHP serialization), expiring on its
 * own. The id is hashed: it is whatever the buyer sent, and a key is short.
 */
final class TaskStore implements A2aTaskStore {

  private const COLLECTION = 'x402_pay_a2a_tasks';

  public function __construct(private readonly KeyValueExpirableFactoryInterface $keyValue) {}

  /**
   * {@inheritdoc}
   */
  public function get(string $id): ?array {
    try {
      $json = $this->keyValue->get(self::COLLECTION)->get(self::key($id));
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The task store cannot be read.', 0, $e);
    }
    if (!is_string($json)) {
      return NULL;
    }
    try {
      $record = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      // A record that cannot be read is no record: the task is unknown.
      return NULL;
    }
    return is_array($record) ? $record : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function put(string $id, array $record, int $ttl): void {
    if ($ttl < 1) {
      throw new \InvalidArgumentException('A task lives at least one second.');
    }
    try {
      $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $this->keyValue->get(self::COLLECTION)->setWithExpire(self::key($id), $json, $ttl);
    }
    catch (\Exception $e) {
      throw new LedgerUnavailableException('The task store cannot keep the task.', 0, $e);
    }
  }

  /**
   * The key of a task id.
   */
  private static function key(string $id): string {
    return hash('sha256', $id);
  }

}
