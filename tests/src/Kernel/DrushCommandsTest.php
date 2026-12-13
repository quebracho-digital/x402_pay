<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Drupal\KernelTests\KernelTestBase;
use Drupal\x402_pay\Drush\Commands\X402Commands;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The commands an operator runs: the stop switch, the reconciler, the buyer.
 *
 * Run as the command object Drush would build, with its output and log
 * captured, so the test needs neither the Drush binary nor an installed site.
 * Skipped where Drush is not installed.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
#[IgnoreDeprecations]
final class DrushCommandsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['x402_pay', 'key', 'system', 'user'];

  /**
   * What the command wrote to its output.
   */
  private BufferedOutput $output;

  /**
   * What the command logged, as "level: message" lines.
   */
  private \ArrayObject $log;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists('Drush\Commands\DrushCommands')) {
      $this->markTestSkipped('Drush is not installed.');
    }
    parent::setUp();
    $this->installSchema('x402_pay', ['x402_pay_log', 'x402_pay_claim']);
    $this->installConfig(['x402_pay']);
  }

  /**
   * The command object, wired to capture what it says.
   */
  private function commands(): X402Commands {
    $this->output = new BufferedOutput();
    $this->log = new \ArrayObject();
    $log = $this->log;
    $commands = X402Commands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $commands->setOutput($this->output);
    $logger = new DrushLoggerManager();
    $logger->add('test', new class ($log) extends AbstractLogger {

      public function __construct(private readonly \ArrayObject $log) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->log[] = "$level: $message";
      }

    });
    $commands->setLogger($logger);
    return $commands;
  }

  /**
   * Pause, ask, resume: status exits 1 only while paused.
   */
  public function testStopSwitch(): void {
    $this->assertSame(0, $this->commands()->stop('status'));
    $this->assertSame(0, $this->commands()->stop('on', 'facilitator incident'));
    $this->assertSame(1, $this->commands()->stop('status'));
    $this->assertSame(0, $this->commands()->stop('off'));
    $this->assertSame(0, $this->commands()->stop('status'));
  }

  /**
   * The reason is kept for whoever reads the status.
   */
  public function testStatusSaysWhyItIsPaused(): void {
    $this->commands()->stop('on', 'key rotated by mistake');
    $commands = $this->commands();
    $this->assertSame(1, $commands->stop('status'));
    $this->assertStringContainsString('key rotated by mistake', $this->output->fetch());
  }

  /**
   * An action that is not on, off or status fails and says so.
   */
  public function testUnknownActionFails(): void {
    $commands = $this->commands();
    $this->assertSame(1, $commands->stop('maybe'));
    $this->assertStringContainsString('Unknown action', implode("\n", $this->log->getArrayCopy()));
  }

  /**
   * An empty log has nothing the chain can disagree with: exit 0.
   */
  public function testReconcileWithNothingLoggedExitsClean(): void {
    $this->assertSame(0, $this->commands()->reconcile());
  }

  /**
   * The buyer without a key signs nothing and fails.
   */
  public function testBuyWithoutKeyFails(): void {
    putenv('BUYER_PRIVATE_KEY=');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/BUYER_PRIVATE_KEY/');
    $this->commands()->buy('https://example.invalid/paid');
  }

  /**
   * While payments are paused the buyer signs nothing either.
   */
  public function testBuyIsRefusedWhilePaused(): void {
    $this->commands()->stop('on', 'incident');
    putenv('BUYER_PRIVATE_KEY=0x' . str_repeat('11', 32));
    try {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessageMatches('/paused/');
      $this->commands()->buy('https://example.invalid/paid');
    }
    finally {
      putenv('BUYER_PRIVATE_KEY');
    }
  }

}
