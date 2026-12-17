<?php
namespace Civi\Cv\Command;

/**
 * @group std
 * @group util
 */
class UpgradeDbCommandTest extends \PHPUnit\Framework\TestCase {

  public function testShouldDropTriggersUsesHasIncrementalRevisions(): void {
    $withRevs = new class() {

      public function hasIncrementalRevisions(string $currentVer): bool {
        return $currentVer === '6.20.3';
      }

      public function getRevisionSequence(): array {
        throw new \RuntimeException('Should not fall back to getRevisionSequence() when hasIncrementalRevisions() exists');
      }

    };

    $this->assertTrue(UpgradeDbCommand::shouldDropTriggers($withRevs, '6.20.3'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($withRevs, '6.21.1'));
  }

  public function testShouldDropTriggersFallsBackToGetRevisionSequence(): void {
    $pointReleaseForm = new class() {

      public function getRevisionSequence(): array {
        return ['6.21.alpha1', '6.21.beta1'];
      }

    };

    $this->assertTrue(UpgradeDbCommand::shouldDropTriggers($pointReleaseForm, '6.20.3'));
    $this->assertTrue(UpgradeDbCommand::shouldDropTriggers($pointReleaseForm, '6.21.alpha1'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($pointReleaseForm, '6.21.beta1'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($pointReleaseForm, '6.21.0'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($pointReleaseForm, '6.21.1'));

    $pointReleaseWithSqlForm = new class() {

      public function getRevisionSequence(): array {
        return ['6.21.alpha1', '6.21.beta1', '6.21.2'];
      }

    };

    $this->assertTrue(UpgradeDbCommand::shouldDropTriggers($pointReleaseWithSqlForm, '6.21.1'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($pointReleaseWithSqlForm, '6.21.2'));
    $this->assertFalse(UpgradeDbCommand::shouldDropTriggers($pointReleaseWithSqlForm, '6.21.3'));
  }

  public function testShouldDropTriggersDefaultsTrueForLegacyUpgrader(): void {
    $legacyForm = new \stdClass();
    $this->assertTrue(UpgradeDbCommand::shouldDropTriggers($legacyForm, '6.21.1'));
  }

}
