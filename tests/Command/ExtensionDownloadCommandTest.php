<?php
namespace Civi\Cv\Command;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @group std
 * @group ext
 */
class ExtensionDownloadCommandTest extends \PHPUnit\Framework\TestCase {

  /**
   * @return array
   */
  public function dataIncompatibleUpgradeOptions(): array {
    return [
      'upgrade with force' => [['ext:download', '--upgrade', '--force', 'foobar']],
      'upgrade with keep' => [['ext:download', '--upgrade', '--keep', 'foobar']],
      'upgrade with bare and to' => [['ext:download', '--upgrade', '--bare', '--to=/tmp/ext', 'foobar']],
      'upgrade with to' => [['ext:download', '--upgrade', '--to=/tmp/ext', 'foobar']],
      'short -u with -f' => [['ext:download', '-u', '-f', 'foobar']],
      'short -u with -k' => [['ext:download', '-u', '-k', 'foobar']],
      'short -u with -b' => [['ext:download', '-u', '-b', '--to=/tmp/ext', 'foobar']],
    ];
  }

  /**
   * @param array $argv
   * @dataProvider dataIncompatibleUpgradeOptions
   */
  public function testIncompatibleUpgradeOptionsThrow(array $argv): void {
    $cmd = new class() extends ExtensionDownloadCommand {

      public function runInitialize($input, $output): void {
        $this->initialize($input, $output);
      }

    };

    $input = new ArgvInput($argv, $cmd->getDefinition());
    $this->expectException(\LogicException::class);
    $cmd->runInitialize($input, new NullOutput());
  }

  /**
   * @return array
   */
  public function dataUpgradeStatusByVersion(): array {
    return [
      'missing local version' => [NULL, '1.2', '/ext/foo', TRUE, 'unknown'],
      'empty local version' => ['', '1.2', '/ext/foo', TRUE, 'unknown'],
      'missing remote version' => ['1.0', NULL, '/ext/foo', TRUE, 'unknown'],
      'empty remote version' => ['1.0', '', '/ext/foo', TRUE, 'unknown'],
      'same version' => ['1.2.0', '1.2.0', '/ext/foo', TRUE, 'current'],
      'local newer than remote' => ['2.0.0', '1.9.9', '/ext/foo', TRUE, 'current'],
      'local newer outside default container' => ['2.0.0', '1.9.9', '/core/ext/foo', FALSE, 'current'],
      'upgrade available in default container' => ['1.0.0', '1.1.0', '/ext/foo', TRUE, 'available'],
      'upgrade available outside default container' => ['1.0.0', '1.1.0', '/core/ext/foo', FALSE, 'manual'],
      'upgrade available with empty local path' => ['1.0.0', '1.1.0', NULL, TRUE, 'manual'],
    ];
  }

  /**
   * @param string|null $localVersion
   * @param string|null $remoteVersion
   * @param string|null $localPath
   * @param bool $inDefaultContainer
   * @param string $expectedStatus
   * @dataProvider dataUpgradeStatusByVersion
   */
  public function testGetUpgradeStatusByVersion(?string $localVersion, ?string $remoteVersion, ?string $localPath, bool $inDefaultContainer, string $expectedStatus): void {
    $cmd = new class($inDefaultContainer) extends ExtensionDownloadCommand {

      /**
       * @var bool
       */
      private $inDefault;

      public function __construct(bool $inDefault) {
        parent::__construct();
        $this->inDefault = $inDefault;
      }

      protected function isInDefaultExtensionContainer(string $localPath): bool {
        return $this->inDefault;
      }

      public function checkUpgradeStatus(?string $localVersion, ?string $remoteVersion, ?string $localPath): string {
        return $this->getUpgradeStatusByVersion($localVersion, $remoteVersion, $localPath);
      }

    };

    $this->assertEquals($expectedStatus, $cmd->checkUpgradeStatus($localVersion, $remoteVersion, $localPath));
  }

  /**
   * @return array
   */
  public function dataResolveUpgradeAction(): array {
    return [
      'available installed' => ['available', TRUE, FALSE, 'download', ''],
      'available uninstalled' => ['available', FALSE, FALSE, 'download', ''],
      'available no-install' => ['available', TRUE, TRUE, 'download', ''],
      'current installed' => ['current', TRUE, FALSE, 'skip', ''],
      'current installed no-install' => ['current', TRUE, TRUE, 'skip', ''],
      'current disabled needs install' => ['current', FALSE, FALSE, 'install', ''],
      'current disabled with no-install' => ['current', FALSE, TRUE, 'skip', ''],
      'manual skips with warning' => ['manual', TRUE, FALSE, 'skip', 'outside the default extension directory'],
      'unknown skips with warning' => ['unknown', TRUE, FALSE, 'skip', 'missing version metadata'],
      'empty skips with warning' => ['', TRUE, FALSE, 'skip', 'missing version metadata'],
    ];
  }

  /**
   * @param string $upgradeStatus
   * @param bool $isInstalled
   * @param bool $noInstall
   * @param string $expectedAction
   * @param string $expectedWarningSubstring
   * @dataProvider dataResolveUpgradeAction
   */
  public function testResolveUpgradeAction(string $upgradeStatus, bool $isInstalled, bool $noInstall, string $expectedAction, string $expectedWarningSubstring): void {
    $cmd = new class() extends ExtensionDownloadCommand {

      public function checkResolveUpgradeAction(string $key, string $upgradeStatus, bool $isInstalled, bool $noInstall, $output): string {
        return $this->resolveUpgradeAction($key, $upgradeStatus, $isInstalled, $noInstall, $output);
      }

    };

    $output = new BufferedOutput();
    $action = $cmd->checkResolveUpgradeAction('org.example.foobar', $upgradeStatus, $isInstalled, $noInstall, $output);
    $this->assertEquals($expectedAction, $action);

    if ($expectedWarningSubstring === '') {
      $this->assertEquals('', $output->fetch());
    }
    else {
      $this->assertStringContainsString($expectedWarningSubstring, $output->fetch());
    }
  }

  public function testParseDownloadsTracksRemoteVersions(): void {
    $cmd = new class() extends ExtensionDownloadCommand {

      protected function isBooted() {
        return FALSE;
      }

      public function runParseDownloads($input): array {
        return $this->parseDownloads($input);
      }

      public function getTrackedRemoteVersions(): array {
        return $this->downloadRemoteVersions;
      }

    };

    $origXml = file_get_contents(dirname(__DIR__) . '/fixtures/org.example.cvtest/info.xml');
    $xml = simplexml_load_string($origXml);
    $xml->addChild('downloadUrl', 'https://example.org/org.example.cvtest-1.0.zip');
    $manifestPath = sys_get_temp_dir() . '/cv-test-manifest-' . uniqid() . '.xml';
    file_put_contents($manifestPath, $xml->saveXML());

    try {
      $input = new ArgvInput([
        'ext:download',
        '@' . $manifestPath,
        'org.example.explicit@https://example.org/explicit.zip',
      ], $cmd->getDefinition());

      [$downloads, $errors] = $cmd->runParseDownloads($input);
      $this->assertEquals([], $errors);
      $this->assertEquals([
        'org.example.cvtest' => 'https://example.org/org.example.cvtest-1.0.zip',
        'org.example.explicit' => 'https://example.org/explicit.zip',
      ], $downloads);
      $this->assertEquals([
        'org.example.cvtest' => '1.0',
        'org.example.explicit' => NULL,
      ], $cmd->getTrackedRemoteVersions());
    }
    finally {
      if (file_exists($manifestPath)) {
        unlink($manifestPath);
      }
    }
  }

}
