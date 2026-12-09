<?php

declare(strict_types=1);

namespace Drupal\s360_base_paragraphs\Drush\Commands;

use Drupal\s360_base_paragraphs\S360BaseParagraphsConfigHelper;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Utils\FsUtils;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Drush commands for reviewing config updates queued by update hooks.
 */
final class S360BaseParagraphsConfigUpdateCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a S360BaseParagraphsConfigUpdateCommands object.
   *
   * @param \Drupal\s360_base_paragraphs\S360BaseParagraphsConfigHelper $configHelper
   *   The S360 Base Paragraphs config helper service.
   */
  public function __construct(
    private readonly S360BaseParagraphsConfigHelper $configHelper,
  ) {
    parent::__construct();
  }

  /**
   * The backup directory for this run, created on first write.
   */
  private ?string $backupDir = NULL;

  /**
   * Reviews config updates that would overwrite local changes.
   *
   * For each pending update, shows the instructions and a diff (active vs
   * shipped), then asks whether to pick individual changes to apply,
   * overwrite everything, configure it manually, or decide later. Before
   * anything is written, the active config is backed up. Non-interactive
   * runs (-y / -n) never change anything.
   *
   * @param array $options
   *   The command options.
   *
   * @return int
   *   The command exit code.
   */
  #[CLI\Command(name: 's360-base-paragraphs:config-updates', aliases: ['s360:config-updates'])]
  #[CLI\Option(name: 'only', description: 'Comma-separated config names to review. Defaults to all pending updates.')]
  #[CLI\Option(name: 'list', description: 'Only list pending updates.')]
  #[CLI\Option(name: 'no-diff', description: 'Do not show the full diff before asking.')]
  #[CLI\Option(name: 'backup-dir', description: 'Directory for backups of config before it is changed. Defaults to a timestamped directory in the Drush backup directory (~/drush-backups).')]
  #[CLI\Usage(name: 'drush s360:config-updates', description: 'Review all pending config updates.')]
  #[CLI\Usage(name: 'drush s360:config-updates --list', description: 'List pending config updates.')]
  #[CLI\Usage(name: 'drush s360:config-updates --only=core.entity_form_display.paragraph.image.default', description: 'Review a single pending config update.')]
  public function configUpdates(array $options = ['only' => '', 'list' => FALSE, 'no-diff' => FALSE, 'backup-dir' => '']): int {
    $pending = array_filter(
      $this->configHelper->getPendingConfigUpdates(),
      fn (string $name): bool => $this->configHelper->isConfigUpdateNeeded($name),
      ARRAY_FILTER_USE_KEY,
    );
    $only = array_filter(array_map('trim', explode(',', (string) $options['only'])));
    if ($only) {
      $pending = array_intersect_key($pending, array_flip($only));
    }

    if (!$pending) {
      $this->logger()->success(dt('No pending config updates.'));
      return self::EXIT_SUCCESS;
    }

    if ($options['list']) {
      foreach ($pending as $name => $info) {
        $this->io()->writeln(sprintf('<info>%s</info>%s', $name, $info['instructions'] !== '' ? ': ' . $info['instructions'] : ''));
      }
      return self::EXIT_SUCCESS;
    }

    $failed = FALSE;
    foreach ($pending as $name => $info) {
      $this->io()->section($name);
      if ($info['instructions'] !== '') {
        $this->io()->writeln($info['instructions']);
      }

      if (!$options['no-diff']) {
        try {
          $this->io()->newLine();
          $this->io()->writeln('<comment>Diff (- active, + shipped):</comment>');
          $this->io()->writeln($this->configHelper->getConfigUpdateDiff($name), OutputInterface::OUTPUT_RAW);
        }
        catch (\Throwable $e) {
          $this->logger()->warning(dt('Unable to diff @name: @message', [
            '@name' => $name,
            '@message' => $e->getMessage(),
          ]));
        }
      }

      $choice = $this->io()->choice(dt('What would you like to do with @name?', ['@name' => $name]), [
        'later' => dt('Decide later (keep in queue)'),
        'merge' => dt('Choose which changes to apply (keeps everything else)'),
        'apply' => dt('Overwrite with the shipped version (local changes are lost)'),
        'manual' => dt('Do not apply; I will configure it manually'),
      ], 'later');

      try {
        switch ($choice) {
          case 'merge':
            $this->mergeChanges($name, $info['instructions'], $options);
            break;

          case 'apply':
            $this->backup($name, $options);
            $this->configHelper->applyConfigUpdate($name);
            $this->logger()->success(dt('Updated @name.', ['@name' => $name]));
            break;

          case 'manual':
            $this->configHelper->dismissConfigUpdate($name);
            $this->logger()->warning(dt('@name was not updated. You will need to: @instructions', [
              '@name' => $name,
              '@instructions' => $info['instructions'] !== '' ? $info['instructions'] : dt('apply the changes shown in the diff above manually.'),
            ]));
            break;

          default:
            $this->logger()->notice(dt('@name left in the queue.', ['@name' => $name]));
        }
      }
      catch (\Throwable $e) {
        $failed = TRUE;
        $this->logger()->error(dt('Failed to update @name: @message', [
          '@name' => $name,
          '@message' => $e->getMessage(),
        ]));
      }
    }

    if ($this->backupDir) {
      $this->logger()->notice(dt('Previous config was backed up to @dir. To restore it, run: drush config:import --partial --source=@dir', [
        '@dir' => $this->backupDir,
      ]));
    }

    return $failed ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Asks which changes to apply for a config item, then applies them.
   *
   * @param string $name
   *   The config name.
   * @param string $instructions
   *   Manual instructions for the update, if any.
   * @param array $options
   *   The command options.
   */
  private function mergeChanges(string $name, string $instructions, array $options): void {
    $changes = $this->configHelper->getConfigUpdateChanges($name);
    if (!$changes) {
      $this->configHelper->dismissConfigUpdate($name);
      $this->logger()->notice(dt('@name has no changes left to apply.', ['@name' => $name]));
      return;
    }

    $selected = [];
    $declined = [];
    foreach ($changes as $label => $change) {
      $this->io()->newLine();
      $this->io()->writeln(sprintf('<info>%s</info>', $label));
      $this->io()->writeln($change['diff'], OutputInterface::OUTPUT_RAW);
      if ($this->io()->confirm(dt('Apply this change?'), FALSE)) {
        $selected[] = $label;
      }
      else {
        $declined[] = $label;
      }
    }

    if (!$selected) {
      $this->logger()->notice(dt('No changes selected; @name left in the queue.', ['@name' => $name]));
      return;
    }

    $this->backup($name, $options);
    $this->configHelper->applyConfigUpdateChanges($name, $selected);
    $this->logger()->success(dt('Updated @name: @changes.', [
      '@name' => $name,
      '@changes' => implode(', ', $selected),
    ]));

    if ($declined) {
      $this->logger()->warning(dt('Not applied to @name: @changes. @instructions', [
        '@name' => $name,
        '@changes' => implode(', ', $declined),
        '@instructions' => $instructions,
      ]));
    }
  }

  /**
   * Backs up the active version of a config item before it is changed.
   *
   * @param string $name
   *   The config name.
   * @param array $options
   *   The command options.
   */
  private function backup(string $name, array $options): void {
    $this->backupDir ??= $options['backup-dir']
      ? (string) $options['backup-dir']
      : Path::join(FsUtils::prepareBackupDir(), 's360-config-updates');

    $this->configHelper->backupConfig([$name], $this->backupDir);
    $this->logger()->info(dt('Backed up @name to @dir.', ['@name' => $name, '@dir' => $this->backupDir]));
  }

}
