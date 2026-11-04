<?php

declare(strict_types=1);

namespace Drupal\s360_base_paragraphs;

use Drupal\Component\Diff\Diff;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\InstallStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Update\UpdateHookRegistry;
use Psr\Log\LoggerInterface;

/**
 * Helper class for s360 base paragraphs operations.
 */
final class S360BaseParagraphsHelper {

  /**
   * Construct an S360BaseParagraphsHelper service.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The route match service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Core\Config\ConfigManagerInterface $configManager
   *   The config manager service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler service.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleExtensionList
   *   The module extension list service.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Component\Plugin\PluginManagerInterface $widgetPluginManager
   *   The field widget plugin manager.
   * @param \Drupal\Component\Plugin\PluginManagerInterface $formatterPluginManager
   *   The field formatter plugin manager.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValueFactory
   *   The key value factory.
   * @param \Drupal\Core\Update\UpdateHookRegistry $updateHookRegistry
   *   The update hook registry.
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private LoggerInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ConfigManagerInterface $configManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ModuleExtensionList $moduleExtensionList,
    private readonly StateInterface $state,
    private readonly PluginManagerInterface $widgetPluginManager,
    private readonly PluginManagerInterface $formatterPluginManager,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly UpdateHookRegistry $updateHookRegistry,
  ) {}

  /**
   * Checks if the current route is an edit context.
   *
   * This includes any entity edit form or layout_paragraphs route where
   * layout paragraph content may be edited.
   *
   * @return bool
   *   TRUE if on an entity edit form or layout_paragraphs route.
   */
  public function isEditContext(): bool {
    $route_name = $this->routeMatch->getRouteName();

    if (empty($route_name)) {
      return FALSE;
    }

    return (
      str_contains($route_name, 'edit_form') ||
      str_contains($route_name, 'layout_paragraphs')
    );
  }

  /**
   * Gets the logger service.
   *
   * @return \Psr\Log\LoggerInterface
   *   The logger service.
   */
  public function getLogger(): LoggerInterface {
    return $this->logger;
  }

  /**
   * State key holding config updates awaiting review.
   */
  public const PENDING_CONFIG_STATE_KEY = 's360_base_paragraphs.pending_config_updates';

  /**
   * Imports config shipped with a module into the active config.
   *
   * Intended for hook_update_N() so existing sites receive config that new
   * installs already get. Never overwrites anything during the update:
   *
   * - $config: created if missing, otherwise left untouched.
   * - $review: config the update would like to change, typically form/view
   *   displays. Either a config name, or a config name keyed to optional
   *   instructions shown if the user declines to overwrite it in
   *   `drush s360:config-updates`. Missing items are created.
   *   Items already matching the shipped file are ignored. Otherwise:
   *   - Form/view displays are merged: components (fields, extra fields) and
   *     field groups in the shipped file that the site has neither configured
   *     nor hidden are added, and new items are placed in their shipped field
   *     group. Existing components, hidden components and groups keep the
   *     site's settings.
   *   - Anything still different afterwards (e.g. a changed setting on an
   *     existing component, or any non-display config) is queued for review
   *     with `drush s360:config-updates`, where individual changes can be
   *     picked, everything overwritten, or the update declined.
   *
   * Either list may be empty. To only ship a changed setting, pass just
   * $review, e.g. importConfig(review: ['core.entity_view_display.…']).
   *
   * Both lists are processed in order (all of $config, then $review), so list
   * dependencies (e.g. field storage before field) first. This never throws;
   * failures are logged and reported in the returned message so the update
   * itself does not fail.
   *
   * @code
   * return \Drupal::service('s360_base_paragraphs.helper')->importConfig(
   *   [
   *     'field.storage.paragraph.field_example',
   *     'field.field.paragraph.image.field_example',
   *   ],
   *   [
   *     'core.entity_form_display.paragraph.image.default',
   *     'core.entity_view_display.paragraph.image.default',
   *   ],
   * );
   * @endcode
   *
   * @param string[] $config
   *   Config names (file names without .yml) to create if missing.
   *   Optional.
   * @param array<int|string, string> $review
   *   Config names to update, optionally keyed by name with manual
   *   instructions as the value.
   * @param string $module
   *   The module providing the config files.
   *
   * @return string
   *   A summary suitable as the return value of hook_update_N().
   */
  public function importConfig(array $config = [], array $review = [], string $module = 's360_base_paragraphs'): string {
    $imported = [];
    $merged = [];
    $skipped = [];
    $queued = [];
    $failed = [];

    $items = array_fill_keys($config, NULL);
    foreach ($review as $key => $value) {
      [$name, $instructions] = is_int($key) ? [$value, ''] : [$key, (string) $value];
      $items[$name] = $instructions;
    }

    foreach ($items as $name => $instructions) {
      $name = (string) $name;
      try {
        if ($this->configFactory->get($name)->isNew()) {
          $this->writeConfig($name, $this->readShippedConfig($name, $module));
          $imported[] = $name;
        }
        elseif ($instructions !== NULL && !$this->configMatchesShipped($name, $module)) {
          $added = $this->isEntityDisplay($name)
            ? $this->mergeEntityDisplay($name, $this->readShippedConfig($name, $module))
            : [];
          if ($added) {
            $merged[] = sprintf('%s (added %s)', $name, implode(', ', $added));
          }
          // Anything the merge could not add (e.g. a changed setting) is left
          // for review.
          if (!$this->configMatchesShipped($name, $module)) {
            $this->queueConfigUpdate($name, $module, $instructions);
            $queued[] = $name;
          }
        }
        else {
          $skipped[] = $name;
        }
      }
      catch (\Throwable $e) {
        $failed[] = sprintf('%s (%s)', $name, $e->getMessage());
        $this->logger->warning('Failed to import config @name: @message', [
          '@name' => $name,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    $summary = [];
    if ($imported) {
      $summary[] = 'Imported: ' . implode(', ', $imported) . '.';
    }
    if ($merged) {
      $summary[] = 'Merged: ' . implode('; ', $merged) . '.';
    }
    if ($skipped) {
      $summary[] = 'Unchanged (already exists): ' . implode(', ', $skipped) . '.';
    }
    if ($failed) {
      $summary[] = 'FAILED: ' . implode('; ', $failed) . '.';
    }
    if ($queued) {
      $summary[] = sprintf(
        'Updates available that would overwrite local changes: %s. Run "drush s360:config-updates" to review and apply them.',
        implode(', ', $queued),
      );
    }

    return $summary ? implode(' ', $summary) : 'No config to import.';
  }

  /**
   * Removes a module whose code no longer exists from the database.
   *
   * Core's module installer cannot uninstall a module whose files are gone,
   * so this does the relevant parts by hand:
   *
   * - Config entities that depend on the module are re-saved so their
   *   dependencies are recalculated (stale references are dropped), and the
   *   module is removed from enforced dependencies. Nothing is deleted; any
   *   entity still depending on the module afterwards is reported.
   * - Simple config owned by the module (e.g. MODULE.settings) is deleted.
   * - The module is removed from core.extension, and its schema version and
   *   post-update records are deleted.
   *
   * Migrate anything the site still needs from the module (e.g. third party
   * settings or plugins) before calling this. This never throws; failures
   * are logged and reported in the returned message.
   *
   * @param string $module
   *   The machine name of the missing module.
   *
   * @return string
   *   A summary suitable as the return value of hook_update_N().
   */
  public function uninstallMissingModule(string $module): string {
    try {
      $extension = $this->configFactory->getEditable('core.extension');
      if ($extension->get('module.' . $module) === NULL) {
        return sprintf('%s is not installed; nothing to do.', $module);
      }
      if ($this->moduleExtensionList->exists($module)) {
        return sprintf('%s still exists in the codebase; uninstall it normally (drush pm:uninstall %s).', $module, $module);
      }

      $resaved = [];
      $still_depends = [];
      $failed = [];
      foreach ($this->configManager->findConfigEntityDependenciesAsEntities('module', [$module]) as $entity) {
        $config_name = $entity->getConfigDependencyName();
        $dependencies = $entity->get('dependencies') ?? [];
        if (!in_array($module, $dependencies['module'] ?? [], TRUE) && !in_array($module, $dependencies['enforced']['module'] ?? [], TRUE)) {
          // Only indirectly dependent; nothing to fix.
          continue;
        }
        try {
          if (isset($dependencies['enforced']['module'])) {
            $dependencies['enforced']['module'] = array_values(array_diff($dependencies['enforced']['module'], [$module]));
            $dependencies['enforced'] = array_filter($dependencies['enforced']);
            $dependencies = array_filter($dependencies);
            $entity->set('dependencies', $dependencies);
          }
          $entity->save();

          if (in_array($module, $entity->getDependencies()['module'] ?? [], TRUE)) {
            $still_depends[] = $config_name;
          }
          else {
            $resaved[] = $config_name;
          }
        }
        catch (\Throwable $e) {
          $failed[] = sprintf('%s (%s)', $config_name, $e->getMessage());
        }
      }

      $deleted = $this->configFactory->listAll($module . '.');
      foreach ($deleted as $config_name) {
        $this->configFactory->getEditable($config_name)->delete();
      }

      $extension->clear('module.' . $module)->save();
      $this->updateHookRegistry->deleteInstalledVersion($module);
      $post_update = $this->keyValueFactory->get('post_update');
      $post_update->set('existing_updates', array_values(array_filter(
        $post_update->get('existing_updates', []),
        static fn (string $update): bool => !str_starts_with($update, $module . '_post_update_'),
      )));
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to remove missing module @module: @message', [
        '@module' => $module,
        '@message' => $e->getMessage(),
      ]);
      return sprintf('FAILED to remove %s: %s', $module, $e->getMessage());
    }

    $summary = [sprintf('Removed %s from the database.', $module)];
    if ($resaved) {
      $summary[] = 'Removed stale dependencies from: ' . implode(', ', $resaved) . '.';
    }
    if ($deleted) {
      $summary[] = 'Deleted config: ' . implode(', ', $deleted) . '.';
    }
    if ($still_depends) {
      $summary[] = 'Still depends on it, review manually: ' . implode(', ', $still_depends) . '.';
    }
    if ($failed) {
      $summary[] = 'FAILED to update: ' . implode('; ', $failed) . '.';
      $this->logger->warning('Failed to update config while removing @module: @failed', [
        '@module' => $module,
        '@failed' => implode('; ', $failed),
      ]);
    }
    $summary[] = 'Run "drush config:export" to export the changes.';

    return implode(' ', $summary);
  }

  /**
   * Gets config updates awaiting review.
   *
   * @return array<string, array{module: string, instructions: string}>
   *   Pending updates keyed by config name.
   */
  public function getPendingConfigUpdates(): array {
    return $this->state->get(self::PENDING_CONFIG_STATE_KEY, []);
  }

  /**
   * Checks whether a pending update is still needed, clearing it if not.
   *
   * @param string $name
   *   The config name.
   *
   * @return bool
   *   TRUE if the active config still differs from the shipped file.
   */
  public function isConfigUpdateNeeded(string $name): bool {
    $pending = $this->getPendingConfigUpdates()[$name] ?? NULL;
    if (!$pending) {
      return FALSE;
    }

    try {
      if (!$this->configMatchesShipped($name, $pending['module'])) {
        return TRUE;
      }
    }
    catch (\Throwable) {
      // The shipped file is gone, so there is nothing left to apply.
    }

    $this->dismissConfigUpdate($name);
    return FALSE;
  }

  /**
   * Gets a diff between the active and shipped version of pending config.
   *
   * @param string $name
   *   The config name.
   *
   * @return string
   *   A unified-style diff, ignoring uuid and _core.
   */
  public function getConfigUpdateDiff(string $name): string {
    $module = $this->getPendingConfigUpdates()[$name]['module'] ?? 's360_base_paragraphs';
    $active = $this->normalizeConfig($this->configFactory->get($name)->getRawData());
    $shipped = $this->normalizeConfig($this->readShippedConfig($name, $module));

    return $this->formatDiff($active, $shipped);
  }

  /**
   * Overwrites active config with the shipped version and clears it.
   *
   * @param string $name
   *   The config name.
   *
   * @throws \RuntimeException
   *   When the update is not pending or cannot be applied.
   */
  public function applyConfigUpdate(string $name): void {
    $pending = $this->getPendingConfigUpdates()[$name] ?? NULL;
    if (!$pending) {
      throw new \RuntimeException(sprintf('No pending config update for %s.', $name));
    }

    $this->writeConfig($name, $this->readShippedConfig($name, $pending['module']));
    $this->dismissConfigUpdate($name);
  }

  /**
   * Splits the difference between active and shipped config into changes.
   *
   * Each change can be applied on its own. On form/view displays, a component
   * whose widget/formatter is the same on both sides is split per property
   * (weight, region, each setting); otherwise the whole component (content
   * and hidden) is one change. Field groups and other third party settings
   * are one change each. Other config is split by second-level key, e.g.
   * settings.handler. Calculated dependencies of config entities are left out
   * because they are recalculated on save.
   *
   * @param string $name
   *   The config name.
   *
   * @return array<string, array{roots: array<int, string[]>, diff: string}>
   *   Changes keyed by a readable label, with the config paths they replace
   *   and a diff (- active, + shipped).
   */
  public function getConfigUpdateChanges(string $name): array {
    $module = $this->getPendingConfigUpdates()[$name]['module'] ?? 's360_base_paragraphs';
    $active = $this->normalizeConfig($this->configFactory->get($name)->getRawData());
    $shipped = $this->normalizeConfig($this->readShippedConfig($name, $module));
    $is_entity = (bool) $this->configManager->getEntityTypeIdByName($name);
    $is_display = $this->isEntityDisplay($name);

    $changes = [];
    foreach ($this->getChangedPaths($active, $shipped) as $path) {
      $component = $path[1] ?? NULL;
      $same_plugin = $component !== NULL
        && isset($active['content'][$component]['type'], $shipped['content'][$component]['type'])
        && $active['content'][$component]['type'] === $shipped['content'][$component]['type'];

      if ($is_display && $path[0] === 'content' && $same_plugin && isset($path[2])) {
        // Same widget/formatter on both sides: each setting is its own change
        // (e.g. weight vs. a single setting).
        $depth = in_array($path[2], ['settings', 'third_party_settings'], TRUE) ? 4 : 3;
        $root = array_slice($path, 0, $depth);
        $label = $component . ': ' . implode('.', array_slice($root, 2));
        $roots = [$root];
      }
      elseif ($is_display && in_array($path[0], ['content', 'hidden'], TRUE) && $component !== NULL) {
        // Added, removed, hidden/shown or different plugin: the whole
        // component is one change, since its settings depend on the plugin.
        $label = $component;
        $roots = [['content', $component], ['hidden', $component]];
      }
      else {
        $depth = ($path[0] === 'third_party_settings') ? 3 : 2;
        $root = array_slice($path, 0, $depth);
        if ($is_entity && $root[0] === 'dependencies' && ($root[1] ?? NULL) !== 'enforced') {
          continue;
        }
        $label = implode('.', $root);
        $roots = [$root];
      }
      $changes[$label] ??= ['roots' => $roots];
    }

    foreach ($changes as &$change) {
      $from = $to = [];
      foreach ($change['roots'] as $root) {
        $this->copyPath($active, $from, $root);
        $this->copyPath($shipped, $to, $root);
      }
      $change['diff'] = $this->formatDiff($from, $to);
    }

    return $changes;
  }

  /**
   * Applies selected changes from the shipped config and clears the update.
   *
   * Everything else in the active config, including local changes not
   * selected, is kept.
   *
   * @param string $name
   *   The config name.
   * @param string[] $labels
   *   Labels of changes to apply, as returned by getConfigUpdateChanges().
   *
   * @throws \RuntimeException
   *   When the update is not pending or cannot be applied.
   */
  public function applyConfigUpdateChanges(string $name, array $labels): void {
    $pending = $this->getPendingConfigUpdates()[$name] ?? NULL;
    if (!$pending) {
      throw new \RuntimeException(sprintf('No pending config update for %s.', $name));
    }

    $changes = $this->getConfigUpdateChanges($name);
    $shipped = $this->readShippedConfig($name, $pending['module']);
    $data = $this->configFactory->get($name)->getRawData();

    foreach ($labels as $label) {
      if (!isset($changes[$label])) {
        throw new \RuntimeException(sprintf('Unknown change "%s" for %s.', $label, $name));
      }
      foreach ($changes[$label]['roots'] as $root) {
        $this->copyPath($shipped, $data, $root);
      }
    }

    $this->writeConfig($name, $data);
    $this->dismissConfigUpdate($name);
  }

  /**
   * Saves the active version of config items to a directory as YAML.
   *
   * The directory can be restored with
   * `drush config:import --partial --source=DIRECTORY`.
   *
   * @param string[] $names
   *   The config names.
   * @param string $directory
   *   The directory to write to; created if missing.
   *
   * @throws \RuntimeException
   *   When a file cannot be written.
   */
  public function backupConfig(array $names, string $directory): void {
    $storage = new FileStorage($directory);
    foreach ($names as $name) {
      $data = $this->configFactory->get($name)->getRawData();
      if ($data && !$storage->write($name, $data)) {
        throw new \RuntimeException(sprintf('Unable to write backup of %s to %s.', $name, $directory));
      }
    }
  }

  /**
   * Gets paths of leaf values that differ between two config arrays.
   *
   * Lists (e.g. field group children) are compared as a whole.
   *
   * @param mixed $a
   *   The first value.
   * @param mixed $b
   *   The second value.
   * @param string[] $path
   *   The path to the current values.
   *
   * @return array<int, string[]>
   *   The differing paths.
   */
  private function getChangedPaths(mixed $a, mixed $b, array $path = []): array {
    $is_map = static fn (mixed $value): bool => is_array($value) && $value !== [] && !array_is_list($value);
    if (!$is_map($a) || !$is_map($b)) {
      return $a === $b ? [] : [$path];
    }

    $paths = [];
    foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $key) {
      $key = (string) $key;
      $paths = [
        ...$paths,
        ...$this->getChangedPaths($a[$key] ?? NULL, $b[$key] ?? NULL, [...$path, $key]),
      ];
    }
    return $paths;
  }

  /**
   * Copies the value at a path from one array to another.
   *
   * If the path does not exist in the source, it is removed from the target.
   *
   * @param array $source
   *   The array to copy from.
   * @param array $target
   *   The array to copy to.
   * @param string[] $path
   *   The path to copy.
   */
  private function copyPath(array $source, array &$target, array $path): void {
    $exists = NULL;
    $value = NestedArray::getValue($source, $path, $exists);
    if ($exists) {
      NestedArray::setValue($target, $path, $value, TRUE);
    }
    else {
      NestedArray::unsetValue($target, $path);
    }
  }

  /**
   * Formats a line diff between two config arrays as YAML.
   *
   * @param array $from
   *   The old config.
   * @param array $to
   *   The new config.
   *
   * @return string
   *   The diff, with long unchanged runs collapsed.
   */
  private function formatDiff(array $from, array $to): string {
    $diff = new Diff(
      $from ? explode("\n", rtrim(Yaml::encode($from))) : [],
      $to ? explode("\n", rtrim(Yaml::encode($to))) : [],
    );

    $lines = [];
    foreach ($diff->getEdits() as $edit) {
      if ($edit->type === 'copy') {
        $context = $edit->orig;
        if (count($context) > 6) {
          $context = [...array_slice($context, 0, 3), '...', ...array_slice($context, -3)];
        }
        foreach ($context as $line) {
          $lines[] = '  ' . $line;
        }
        continue;
      }
      foreach ($edit->orig ?: [] as $line) {
        $lines[] = '- ' . $line;
      }
      foreach ($edit->closing ?: [] as $line) {
        $lines[] = '+ ' . $line;
      }
    }

    return implode("\n", $lines);
  }

  /**
   * Removes a config update from the review queue without applying it.
   *
   * @param string $name
   *   The config name.
   */
  public function dismissConfigUpdate(string $name): void {
    $pending = $this->getPendingConfigUpdates();
    unset($pending[$name]);
    $this->state->set(self::PENDING_CONFIG_STATE_KEY, $pending);
  }

  /**
   * Adds a config update to the review queue.
   *
   * @param string $name
   *   The config name.
   * @param string $module
   *   The module providing the config file.
   * @param string $instructions
   *   Instructions for doing the change by hand.
   */
  private function queueConfigUpdate(string $name, string $module, string $instructions): void {
    $pending = $this->getPendingConfigUpdates();
    $pending[$name] = ['module' => $module, 'instructions' => $instructions];
    $this->state->set(self::PENDING_CONFIG_STATE_KEY, $pending);
  }

  /**
   * Reads a config file from a module's config/install or config/optional.
   *
   * @param string $name
   *   The config name.
   * @param string $module
   *   The module providing the config file.
   *
   * @return array
   *   The config data.
   *
   * @throws \RuntimeException
   *   When the file cannot be found.
   */
  private function readShippedConfig(string $name, string $module): array {
    $module_path = $this->moduleExtensionList->getPath($module);
    foreach ([InstallStorage::CONFIG_INSTALL_DIRECTORY, InstallStorage::CONFIG_OPTIONAL_DIRECTORY] as $directory) {
      $storage = new FileStorage($module_path . '/' . $directory, StorageInterface::DEFAULT_COLLECTION);
      if ($storage->exists($name)) {
        $data = $storage->read($name);
        if (is_array($data)) {
          return $data;
        }
      }
    }

    throw new \RuntimeException('config file not found');
  }

  /**
   * Checks whether active config matches the shipped file.
   *
   * @param string $name
   *   The config name.
   * @param string $module
   *   The module providing the config file.
   *
   * @return bool
   *   TRUE if equal, ignoring uuid and _core.
   */
  private function configMatchesShipped(string $name, string $module): bool {
    return $this->normalizeConfig($this->configFactory->get($name)->getRawData())
      === $this->normalizeConfig($this->readShippedConfig($name, $module));
  }

  /**
   * Removes site-specific keys and sorts config for comparison.
   *
   * @param array $data
   *   The config data.
   *
   * @return array
   *   The normalized data.
   */
  private function normalizeConfig(array $data): array {
    unset($data['uuid'], $data['_core']);
    $sort = static function (array &$array) use (&$sort): void {
      ksort($array);
      foreach ($array as &$value) {
        if (is_array($value)) {
          $sort($value);
        }
      }
    };
    $sort($data);
    return $data;
  }

  /**
   * Creates or overwrites active config, keeping the site's UUID.
   *
   * @param string $name
   *   The config name.
   * @param array $data
   *   The config data.
   *
   * @throws \RuntimeException
   *   When dependencies are missing or the config cannot be saved.
   */
  private function writeConfig(string $name, array $data): void {
    $missing = $this->getMissingDependencies($name, $data);
    if ($missing) {
      throw new \RuntimeException('missing dependencies: ' . implode(', ', $missing));
    }

    $entity_type_id = $this->configManager->getEntityTypeIdByName($name);
    if (!$entity_type_id) {
      $editable = $this->configFactory->getEditable($name);
      if (!isset($data['_core']) && $editable->get('_core') !== NULL) {
        $data['_core'] = $editable->get('_core');
      }
      $editable->setData($data)->save();
      return;
    }

    $entity_storage = $this->entityTypeManager->getStorage($entity_type_id);
    if (!$entity_storage instanceof ConfigEntityStorageInterface) {
      throw new \RuntimeException(sprintf('%s is not a config entity type', $entity_type_id));
    }

    $id = substr($name, strlen($entity_storage->getEntityType()->getConfigPrefix()) + 1);
    $existing = $entity_storage->loadOverrideFree($id);
    if ($existing) {
      // Keep the site's UUID so references to this entity stay intact.
      $data['uuid'] = $existing->uuid();
      $entity_storage->updateFromStorageRecord($existing, $data)->save();
    }
    else {
      $entity_storage->createFromStorageRecord($data)->save();
    }
  }

  /**
   * Checks whether a config name is an entity form or view display.
   *
   * @param string $name
   *   The config name.
   *
   * @return bool
   *   TRUE for core.entity_form_display.* and core.entity_view_display.*.
   */
  private function isEntityDisplay(string $name): bool {
    return in_array($this->configManager->getEntityTypeIdByName($name), ['entity_form_display', 'entity_view_display'], TRUE);
  }

  /**
   * Adds components and field groups from shipped config to a display.
   *
   * Only items the site has neither configured nor hidden are added, so
   * existing settings and deliberate removals are preserved.
   *
   * @param string $name
   *   The display config name.
   * @param array $data
   *   The shipped display config.
   *
   * @return string[]
   *   The names of added components and field groups, empty if none.
   *
   * @throws \RuntimeException
   *   When a component cannot be added.
   */
  private function mergeEntityDisplay(string $name, array $data): array {
    $entity_type_id = $this->configManager->getEntityTypeIdByName($name);
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $id = substr($name, strlen($storage->getEntityType()->getConfigPrefix()) + 1);

    /** @var \Drupal\Core\Entity\Display\EntityDisplayInterface|null $display */
    $display = $storage->loadOverrideFree($id);
    if (!$display) {
      throw new \RuntimeException('display not found');
    }

    $plugin_manager = $entity_type_id === 'entity_form_display' ? $this->widgetPluginManager : $this->formatterPluginManager;
    $field_prefix = sprintf('field.field.%s.%s.', $display->getTargetEntityTypeId(), $display->getTargetBundle());
    // Use the stored config, not the loaded display: on load, core hides any
    // configurable field missing from the display, which would make a newly
    // added field look like one the site deliberately hid.
    $active = $this->configFactory->get($name)->getRawData();
    $added = [];

    foreach ($data['content'] ?? [] as $component => $options) {
      if (isset($active['content'][$component]) || isset($active['hidden'][$component])) {
        continue;
      }

      if ($this->configFactory->get($field_prefix . $component)->isNew() && str_starts_with($component, 'field_')) {
        throw new \RuntimeException(sprintf('field %s does not exist; import %s first', $component, $field_prefix . $component));
      }
      if (!empty($options['type']) && !$plugin_manager->hasDefinition($options['type'])) {
        throw new \RuntimeException(sprintf('plugin %s for %s is not available', $options['type'], $component));
      }

      $display->setComponent($component, $options);
      $added[] = $component;
    }

    $shipped_groups = $data['third_party_settings']['field_group'] ?? [];
    if ($shipped_groups && $this->moduleHandler->moduleExists('field_group')) {
      $active_groups = $display->getThirdPartySettings('field_group');
      $grouped = array_merge(...array_values(array_map(
        static fn (array $group): array => $group['children'] ?? [],
        $active_groups,
      )) ?: [[]]);

      foreach ($shipped_groups as $group_name => $group) {
        if (!isset($active_groups[$group_name])) {
          // Don't steal children the site already placed in another group.
          $group['children'] = array_values(array_diff($group['children'] ?? [], $grouped));
          $active_groups[$group_name] = $group;
          $added[] = $group_name;
        }
      }

      // Place newly added items in the group they belong to in the shipped
      // config, when that group exists on the site.
      foreach ($added as $item) {
        foreach ($shipped_groups as $group_name => $group) {
          if (in_array($item, $group['children'] ?? [], TRUE)
            && isset($active_groups[$group_name])
            && !in_array($item, $active_groups[$group_name]['children'] ?? [], TRUE)) {
            $active_groups[$group_name]['children'][] = $item;
          }
        }
      }

      foreach ($active_groups as $group_name => $group) {
        $display->setThirdPartySetting('field_group', $group_name, $group);
      }
    }

    if ($added) {
      $display->save();
    }

    return $added;
  }

  /**
   * Gets unmet module, theme and config dependencies for a config record.
   *
   * @param string $name
   *   The config name.
   * @param array $data
   *   The config data.
   *
   * @return string[]
   *   A list of unmet dependencies, empty if all are met.
   */
  private function getMissingDependencies(string $name, array $data): array {
    $missing = [];

    // Simple config (and config entities) require their provider.
    $provider = strstr($name, '.', TRUE) ?: $name;
    if ($provider !== 'core' && !$this->moduleHandler->moduleExists($provider) && !$this->configManager->getEntityTypeIdByName($name)) {
      $missing[] = 'module:' . $provider;
    }

    $dependencies = $data['dependencies'] ?? [];
    $enforced = $dependencies['enforced'] ?? [];
    foreach (['module', 'theme', 'config'] as $type) {
      $items = array_unique(array_merge($dependencies[$type] ?? [], $enforced[$type] ?? []));
      foreach ($items as $item) {
        $met = match ($type) {
          'module' => $item === 'core' || $this->moduleHandler->moduleExists($item),
          'theme' => array_key_exists($item, $this->configFactory->get('core.extension')->get('theme') ?? []),
          'config' => !$this->configFactory->get($item)->isNew(),
        };
        if (!$met) {
          $missing[] = $type . ':' . $item;
        }
      }
    }

    return $missing;
  }

}
