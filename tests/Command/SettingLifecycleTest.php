<?php
namespace Civi\Cv\Command;

use Civi\Cv\Util\Process;

/**
 * @group std
 */
class SettingLifecycleTest extends \Civi\Cv\CivilTestCase {

  public function setUp(): void {
    parent::setUp();
    $this->cvOk('vdel /^dummy/');
  }

  public function testScalar() {
    $civiVersion = json_decode($this->cvOk('ev \'return \CRM_Utils_System::version();\''), TRUE);

    $vset = $this->cvOk('vset dummy_scalar_1=100 dummy_scalar_2="More text" dummy_blank= dummy_zero=0');
    $this->assertTableHasRow(['domain', 'dummy_scalar_1', 100, 'explicit'], $vset);
    $this->assertTableHasRow(['domain', 'dummy_scalar_2', '"More text"', 'explicit'], $vset);
    // Before 6.9, there was a sync-bug between SQL and Civi::settings(). The 6.9+ behavior is more
    // representative of how the commands actually work.
    if (version_compare($civiVersion, "6.9.alpha1", ">=")) {
      $this->assertTableHasRow(['domain', 'dummy_blank', 'null', 'default'], $vset);
    }
    else {
      $this->assertTableHasRow(['domain', 'dummy_blank', '""', 'explicit'], $vset);
    }
    $this->assertTableHasRow(['domain', 'dummy_zero', 0, 'explicit'], $vset);

    $vget = $this->cvOk('vget dummy_scalar_1 dummy_scalar_2');
    $this->assertTableHasRow(['domain', 'dummy_scalar_1', 100, 'explicit'], $vget);
    $this->assertTableHasRow(['domain', 'dummy_scalar_2', '"More text"', 'explicit'], $vget);

    $vgetRegex = $this->cvOk('vget /^dummy/');
    $this->assertTableHasRow(['domain', 'dummy_scalar_1', 100, 'explicit'], $vgetRegex);
    $this->assertTableHasRow(['domain', 'dummy_scalar_2', '"More text"', 'explicit'], $vgetRegex);

    $this->cvOk('vdel dummy_scalar_1 dummy_scalar_2');
    $this->assertDoesNotMatchRegularExpression('/dummy_scalar/', $this->cvOk('vget /dummy/'));
  }

  public function testList() {
    $vset = $this->cvOk('vset dummy_list=\'[1, 2, 3]\'');
    $this->assertTableHasRow(['domain', 'dummy_list', '\[1,2,3\]', 'explicit'], $vset);
    $this->assertTableHasRow(['domain', 'dummy_list', '\[1,2,3\]', 'explicit'], $this->cvOk('vget dummy_list'));
    $this->assertTableHasRow(['domain', 'dummy_list', '\[1,2,3\]', 'explicit'], $this->cvOk('vget /^dummy/'));

    $vsetAppend = $this->cvOk('vset +l dummy_list+=4 +l "dummy_list[]=foo bar"');
    $this->assertTableHasRow(['domain', 'dummy_list', '\[1,2,3,4,"foo bar"\]', 'explicit'], $vsetAppend);
    $this->assertTableHasRow(['domain', 'dummy_list', '\[1,2,3,4,"foo bar"\]', 'explicit'], $this->cvOk('vget dummy_list'));

    $vsetDel = $this->cvOk('vset +l !dummy_list.0');
    $this->assertTableHasRow(['domain', 'dummy_list', '\[2,3,4,"foo bar"\]', 'explicit'], $vsetDel);
    $this->assertTableHasRow(['domain', 'dummy_list', '\[2,3,4,"foo bar"\]', 'explicit'], $this->cvOk('vget dummy_list'));

    $vsetDel2 = $this->cvOk('vset +l "dummy_list-=foo bar"');
    $this->assertTableHasRow(['domain', 'dummy_list', '\[2,3,4\]', 'explicit'], $vsetDel2);
    $this->assertTableHasRow(['domain', 'dummy_list', '\[2,3,4\]', 'explicit'], $this->cvOk('vget dummy_list'));

    Process::runOk($this->cv('vdel dummy_list'));

    $this->assertDoesNotMatchRegularExpression('/dummy_list/', $this->cvOk('vget /dummy/'));
  }

  public function testObject() {
    $vset = $this->cvOk('vset dummy_obj=\'{"a": 10}\'');
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"a":10\}', 'explicit'], $vset);
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"a":10\}', 'explicit'], $this->cvOk('vget dummy_obj'));
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"a":10\}', 'explicit'], $this->cvOk('vget /^dummy/'));

    $vsetMerge = $this->cvOk('vset +o dummy_obj.b=20 +o dummy_obj.deep.x=30');
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"a":10,"b":20,"deep":\{"x":30\}\}', 'explicit'], $vsetMerge);
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"a":10,"b":20,"deep":\{"x":30\}\}', 'explicit'], $this->cvOk('vget /^dummy/'));

    $vsetDel = $this->cvOk('vset +o !dummy_obj.a');
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"b":20,"deep":\{"x":30\}\}', 'explicit'], $vsetDel);
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"b":20,"deep":\{"x":30\}\}', 'explicit'], $this->cvOk('vget /^dummy/'));

    $vsetDel2 = $this->cvOk('vset +o !dummy_obj.deep.x');
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"b":20,"deep":\[\]\}', 'explicit'], $vsetDel2);
    $this->assertTableHasRow(['domain', 'dummy_obj', '\{"b":20,"deep":\[\]\}', 'explicit'], $this->cvOk('vget /^dummy/'));
    // We leave an empty object. For PHP-JSON, there's an ambiguity between `[]` and `{}`.

    Process::runOk($this->cv('vdel dummy_obj'));
    $this->assertDoesNotMatchRegularExpression('/dummy_obj/', $this->cvOk('vget /dummy/'));
  }

  public function testRevertAllRequiresConfirmation() {
    $this->cvOk('vset dummy_guard=123');

    // Without a name filter, in non-interactive mode, reverting
    // everything must abort instead of resetting all settings.
    $aborted = $this->cvFail('vdel --no-interaction');
    $this->assertMatchesRegularExpression('/Aborted/', $aborted);
    $this->assertTableHasRow(['domain', 'dummy_guard', 123, 'explicit'], $this->cvOk('vget dummy_guard'));

    // A dry run may preview settings, but must not revert them. Scope it
    // to the dummy setting: previewing *every* setting also exercises the
    // decoding of every registered setting, which is unrelated to this
    // guard and varies between CiviCRM versions.
    $this->cvOk('vdel --dry-run /^dummy_guard/');
    $this->assertTableHasRow(['domain', 'dummy_guard', 123, 'explicit'], $this->cvOk('vget dummy_guard'));

    // "--all" is explicit, so it cannot be combined with names.
    $this->assertMatchesRegularExpression('/cannot be combined/', $this->cvFail('vdel --all dummy_guard'));

    $this->cvOk('vdel dummy_guard');
  }

  protected function assertTableHasRow($expectRow, $actualTable) {
    $vr = '\s*\|\s*';
    $regex = '/' . $vr . implode($vr, $expectRow) . $vr . '/';
    $this->assertMatchesRegularExpression($regex, $actualTable);
  }

}
