<?php
namespace Civi\Cv\Command;

use Civi\Core\SettingsBag;
use Civi\Cv\Util\SettingTrait;
use Civi\Cv\Util\StructuredOutputTrait;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

class SettingRevertCommand extends CvCommand {

  use StructuredOutputTrait;
  use SettingTrait;

  protected function configure() {
    $C = '<comment>';
    $_C = '</comment>';
    $I = '<info>';
    $_I = '</info>';

    $this
      ->setName('setting:revert')
      ->setAliases(['vdel'])
      ->setDescription('Revert CiviCRM settings')
      ->addOption('in', NULL, InputOption::VALUE_REQUIRED, 'Input format (args,json)', 'args')
      ->configureOutputOptions([
        'tabular' => TRUE,
        'shortcuts' => TRUE,
        'fallback' => 'table',
        'availColumns' => 'scope,key,value,default,explicit,mandatory,layer',
        'defaultColumns' => 'scope,key,value,layer',
      ])
      ->addOption('dry-run', 'N', InputOption::VALUE_NONE, 'Preview the API call. Do not execute.')
      ->addOption('all', NULL, InputOption::VALUE_NONE, 'Revert all settings in the scope (required for non-interactive use without a name filter)')
      ->addOption('scope', NULL, InputOption::VALUE_REQUIRED, 'Domain to configure', 'domain')
      ->addArgument('name', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'An setting name or regex')
      ->setHelp("Revert CiviCRM settings

{$C}Name Filter{$_C}

    Revert specific settings by name or by regular expression. Reverting
    every setting in the scope requires confirmation (or \"--all\" for
    non-interactive use); \"--dry-run\" previews without reverting.

    {$C}cv setting:revert {$_C}{$I}mailerJobSize{$_I}                    (specific settings)
    {$C}cv setting:revert {$_C}{$I}mailerJobSize mailerJobsMax{$_I}      (specific settings)
    {$C}cv setting:revert /{$_C}{$I}mail{$_I}{$C}/{$_C}                           (any settings that involve \"mail\")
    {$C}cv setting:revert --all {$_C}                                      (all settings in the scope)

{$C}Setting Scope{$_C}

    All CiviCRM settings are formally attached to a scope, such as a {$I}Contact{$_I} or {$I}Domain{$_I}.
    For most tasks in most deployments, there is only one important scope ({$I}domain #1{$_I}).
    In some edge-cases, you may need to target a specific scope Here are some example scopes:

    {$C}cv setting:revert --scope={$_C}{$I}domain{$_I}                   (default domain)
    {$C}cv setting:revert --scope={$_C}{$I}domain:*{$_I}                 (all domains)
    {$C}cv setting:revert --scope={$_C}{$I}domain:12{$_I}                (domain #12)
    {$C}cv setting:revert --scope={$_C}{$I}contact{$_I}{$C} --user={$_C}{$I}admin{$_I}     (admin's contact)
    {$C}cv setting:revert --scope={$_C}{$I}contact:201{$_I}              (contact #201)
");
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $hasExplicit = method_exists(SettingsBag::class, 'hasExplicit') /* v6.4 */ ? 'hasExplicit' : 'hasExplict';
    $errorOutput = is_callable([$output, 'getErrorOutput']) ? $output->getErrorOutput() : $output;

    $names = $input->getArgument('name');

    if ($input->getOption('all') && !empty($names)) {
      $errorOutput->writeln('<error>The "--all" option cannot be combined with setting names.</error>');
      return 1;
    }

    // Without a name filter this would revert every setting in the scope,
    // which is easy to trigger by accident (e.g. pressing enter too early).
    // Require an explicit "--all" or an interactive confirmation, except
    // for a dry run which does not change anything.
    if (empty($names) && !$input->getOption('all') && !$input->getOption('dry-run')) {
      // Only prompt on a real terminal. In non-interactive runs (scripts,
      // tests, pipes) stdin may be EOF or carry unrelated data, and the
      // question helper's behaviour then varies by environment -- abort
      // deterministically instead of relying on it.
      $isTty = defined('STDIN') && function_exists('stream_isatty') && stream_isatty(STDIN);
      $confirmed = FALSE;
      if ($input->isInteractive() && $isTty) {
        $helper = $this->getHelper('question');
        $question = new ConfirmationQuestion(sprintf(
          '<comment>Revert ALL settings in scope "%s" to their defaults?</comment> (y/N) ',
          $input->getOption('scope')
        ), FALSE);
        try {
          $confirmed = $helper->ask($input, $output, $question);
        }
        catch (\RuntimeException $e) {
          // EOF / Ctrl-D at the prompt.
          $confirmed = FALSE;
        }
      }
      if (!$confirmed) {
        $errorOutput->writeln('<comment>Aborted. Specify setting names, use "--dry-run" to preview, or pass "--all" to revert every setting.</comment>');
        return 1;
      }
    }

    $filter = $this->createSettingFilter($names);

    $result = [];
    foreach ($this->findSettings($input->getOption('scope')) as $settingScope => $settingBag) {
      /** @var \Civi\Core\SettingsBag $settingBag */
      $meta = $this->getMetadata($settingScope);

      foreach ($settingBag->all() as $settingKey => $settingValue) {
        if (!$filter($settingKey)) {
          continue;
        }

        if (!$settingBag->$hasExplicit($settingKey)) {
          $errorOutput->writeln("<comment>Skip \"$settingKey\" (no value found)</comment>");
        }
        elseif ($input->getOption('dry-run')) {
          $errorOutput->writeln("<comment>Revert \"$settingKey\" (dry run)</comment>");
        }
        else {
          $errorOutput->writeln("<comment>Revert \"$settingKey\"</comment>");
          $settingBag->revert($settingKey);
        }

        [$encode, $decode] = $this->codec($meta, $settingKey);
        $row = [
          'scope' => $settingScope,
          'key' => $settingKey,
          'value' => $decode($settingBag->get($settingKey)),
          'default' => $decode($settingBag->getDefault($settingKey)),
          'explicit' => $decode($settingBag->getExplicit($settingKey)),
          'mandatory' => $decode($settingBag->getMandatory($settingKey)),
          'layer' => $settingBag->getMandatory($settingKey) !== NULL ? 'mandatory' : ($settingBag->$hasExplicit($settingKey) ? 'explicit' : 'default'),
        ];
        $result[] = $row;
      }
    }

    $this->sendSettings($input, $output, $result);
    return 0;
  }

}
