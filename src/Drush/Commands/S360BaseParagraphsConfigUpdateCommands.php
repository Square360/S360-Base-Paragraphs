<?php

declare(strict_types=1);

namespace Drupal\s360_base_paragraphs\Drush\Commands;

use Drupal\s360_base_paragraphs\S360BaseParagraphsHelper;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Drush commands for reviewing config updates queued by update hooks.
 */
final class S360BaseParagraphsConfigUpdateCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a S360BaseParagraphsConfigUpdateCommands object.
   *
   * @param \Drupal\s360_base_paragraphs\S360BaseParagraphsHelper $helper
   *   The S360 Base Paragraphs helper service.
   */
  public function __construct(
    private readonly S360BaseParagraphsHelper $helper,
  ) {
    parent::__construct();
  }

  /**
   * Reviews config updates that would overwrite local changes.
   *
   * For each pending update, shows the instructions and a diff (active vs
   * shipped), then asks whether to overwrite, configure it manually, or decide
   * later. Non-interactive runs (-y / -n) never overwrite anything.
   *
   * @param array $names
   *   Optional config names to limit the review to.
   * @param array $options
   *   The command options.
   *
   * @return int
   *   The command exit code.
   */
  #[CLI\Command(name: 's360-base-paragraphs:config-updates', aliases: ['s360:config-updates'])]
  #[CLI\Argument(name: 'names', description: 'Config names to review. Defaults to all pending updates.')]
  #[CLI\Option(name: 'list', description: 'Only list pending updates.')]
  #[CLI\Option(name: 'no-diff', description: 'Do not show the diff.')]
  #[CLI\Usage(name: 'drush s360:config-updates', description: 'Review all pending config updates.')]
  #[CLI\Usage(name: 'drush s360:config-updates --list', description: 'List pending config updates.')]
  public function configUpdates(array $names = [], array $options = ['list' => FALSE, 'no-diff' => FALSE]): int {
    $pending = array_filter(
      $this->helper->getPendingConfigUpdates(),
      fn (string $name): bool => $this->helper->isConfigUpdateNeeded($name),
      ARRAY_FILTER_USE_KEY,
    );
    if ($names) {
      $pending = array_intersect_key($pending, array_flip($names));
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
          $this->io()->writeln($this->helper->getConfigUpdateDiff($name), OutputInterface::OUTPUT_RAW);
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
        'apply' => dt('Overwrite with the shipped version (local changes are lost)'),
        'manual' => dt('Do not apply; I will configure it manually'),
      ], 'later');

      switch ($choice) {
        case 'apply':
          try {
            $this->helper->applyConfigUpdate($name);
            $this->logger()->success(dt('Updated @name.', ['@name' => $name]));
          }
          catch (\Throwable $e) {
            $failed = TRUE;
            $this->logger()->error(dt('Failed to update @name: @message', [
              '@name' => $name,
              '@message' => $e->getMessage(),
            ]));
          }
          break;

        case 'manual':
          $this->helper->dismissConfigUpdate($name);
          $this->logger()->warning(dt('@name was not updated. You will need to: @instructions', [
            '@name' => $name,
            '@instructions' => $info['instructions'] !== '' ? $info['instructions'] : dt('apply the changes shown in the diff above manually.'),
          ]));
          break;

        default:
          $this->logger()->notice(dt('@name left in the queue.', ['@name' => $name]));
      }
    }

    return $failed ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

}
