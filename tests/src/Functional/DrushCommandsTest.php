<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The commands an operator runs: the stop switch, the reconciler, the buyer.
 *
 * Needs Drush; skipped where it is not installed.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['x402_pay'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!trait_exists('Drush\TestTraits\DrushTestTrait')) {
      $this->markTestSkipped('Drush is not installed.');
    }
    parent::setUp();
  }

  /**
   * Run a Drush command against the test site.
   */
  private function drushRun(string $command, array $args = [], array $options = [], int $expected = 0, array $env = []): string {
    $drush = new class () {
      use \Drush\TestTraits\DrushTestTrait;

      /**
       * Expose the trait's drush() without its test-case plumbing.
       */
      public function call(string $command, array $args, array $options, int $expected, array $env): array {
        $this->drush($command, $args, $options + ['uri' => getenv('SIMPLETEST_BASE_URL')], NULL, NULL, $expected, NULL, $env);
        return [$this->getOutput(), $this->getErrorOutput()];
      }

    };
    [$out, $err] = $drush->call($command, $args, $options, $expected, $env);
    return $out . $err;
  }

  /**
   * Pause, ask, resume: status exits 1 only while paused.
   */
  public function testStopSwitchFromTheCommandLine(): void {
    $this->drushRun('x402:stop', ['status'], [], 0);
    $this->drushRun('x402:stop', ['on', 'facilitator incident'], [], 0);
    $this->drushRun('x402:stop', ['status'], [], 1);
    $this->drushRun('x402:stop', ['off'], [], 0);
    $this->drushRun('x402:stop', ['status'], [], 0);
  }

  /**
   * The reason is kept for whoever reads the status.
   */
  public function testStatusSaysWhyItIsPaused(): void {
    $this->drushRun('x402:stop', ['on', 'key rotated by mistake'], [], 0);
    $this->assertStringContainsString('key rotated by mistake', $this->drushRun('x402:stop', ['status'], [], 1));
    $this->drushRun('x402:stop', ['off'], [], 0);
  }

  /**
   * An empty log has nothing the chain can disagree with: exit 0.
   */
  public function testReconcileWithNothingLoggedExitsClean(): void {
    $this->drushRun('x402:reconcile', [], [], 0);
  }

  /**
   * The buyer without a key signs nothing and fails.
   */
  public function testBuyWithoutKeyFails(): void {
    $this->drushRun('x402:buy', ['https://example.invalid/paid'], [], 1, ['BUYER_PRIVATE_KEY' => '']);
  }

  /**
   * While payments are paused the buyer signs nothing either.
   */
  public function testBuyIsRefusedWhilePaused(): void {
    $this->drushRun('x402:stop', ['on', 'incident'], [], 0);
    $key = '0x' . str_repeat('11', 32);
    $out = $this->drushRun('x402:buy', ['https://example.invalid/paid'], [], 1, ['BUYER_PRIVATE_KEY' => $key]);
    $this->assertMatchesRegularExpression('/paused|pausing|pause/i', $out);
    $this->drushRun('x402:stop', ['off'], [], 0);
  }

}
