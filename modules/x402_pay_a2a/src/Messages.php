<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

/**
 * Reads what an agent put in the data part of its message.
 */
final class Messages {

  /**
   * The first data part of a canonical message: an object, or [] if none.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   *
   * @return array<string, mixed>
   *   The part's data.
   */
  public static function data(array $message): array {
    foreach ((array) ($message['parts'] ?? []) as $part) {
      if (is_array($part) && is_array($part['data'] ?? NULL)) {
        return $part['data'];
      }
    }
    return [];
  }

  /**
   * The same message with its data part replaced.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   * @param array<string, mixed> $data
   *   The data the first data part takes.
   *
   * @return array<string, mixed>
   *   The message.
   */
  public static function withData(array $message, array $data): array {
    $parts = (array) ($message['parts'] ?? []);
    foreach ($parts as $i => $part) {
      if (is_array($part) && is_array($part['data'] ?? NULL)) {
        $parts[$i] = ['data' => $data];
        return ['parts' => $parts] + $message;
      }
    }
    return ['parts' => [['data' => $data]]] + $message;
  }

}
