<?php

declare(strict_types=1);

namespace Drupal\s360_base_paragraphs;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\InstallStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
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
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private LoggerInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ConfigManagerInterface $configManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ModuleExtensionList $moduleExtensionList,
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
   * Imports config files shipped with this module into the active config.
   *
   * Intended for hook_update_N() so existing sites receive config that new
   * installs already get. Config is imported in the order given, so list
   * dependencies (e.g. field storage, paragraph type) before dependents.
   * Config that already exists is skipped and never overwritten. This never
   * throws; failures are logged and reported in the returned message so the
   * update itself does not fail.
   *
   * @param string[] $config_names
   *   Config names (file names without .yml), e.g.
   *   'paragraphs.paragraphs_type.faq'.
   * @param string $module
   *   The module providing the config files.
   *
   * @return string
   *   A summary of imported, skipped and failed config, suitable as the
   *   return value of hook_update_N().
   */
  public function importConfig(array $config_names, string $module = 's360_base_paragraphs'): string {
    $imported = [];
    $skipped = [];
    $failed = [];

    try {
      $module_path = $this->moduleExtensionList->getPath($module);
    }
    catch (\Throwable $e) {
      $this->logger->error('Config import failed: @message', ['@message' => $e->getMessage()]);
      return sprintf('Config import failed: %s', $e->getMessage());
    }

    $storages = [
      new FileStorage($module_path . '/' . InstallStorage::CONFIG_INSTALL_DIRECTORY, StorageInterface::DEFAULT_COLLECTION),
      new FileStorage($module_path . '/' . InstallStorage::CONFIG_OPTIONAL_DIRECTORY, StorageInterface::DEFAULT_COLLECTION),
    ];

    foreach ($config_names as $name) {
      try {
        if (!$this->configFactory->get($name)->isNew()) {
          $skipped[] = $name;
          continue;
        }

        $data = NULL;
        foreach ($storages as $storage) {
          if ($storage->exists($name)) {
            $data = $storage->read($name);
            break;
          }
        }

        if (!is_array($data)) {
          throw new \RuntimeException('config file not found');
        }

        $missing = $this->getMissingDependencies($name, $data);
        if ($missing) {
          throw new \RuntimeException('missing dependencies: ' . implode(', ', $missing));
        }

        $entity_type_id = $this->configManager->getEntityTypeIdByName($name);
        if ($entity_type_id) {
          $entity_storage = $this->entityTypeManager->getStorage($entity_type_id);
          if (!$entity_storage instanceof ConfigEntityStorageInterface) {
            throw new \RuntimeException(sprintf('%s is not a config entity type', $entity_type_id));
          }
          $entity_storage->createFromStorageRecord($data)->save();
        }
        else {
          $this->configFactory->getEditable($name)->setData($data)->save();
        }

        $imported[] = $name;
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
    if ($skipped) {
      $summary[] = 'Skipped (already exists): ' . implode(', ', $skipped) . '.';
    }
    if ($failed) {
      $summary[] = 'FAILED: ' . implode('; ', $failed) . '.';
    }

    return $summary ? implode(' ', $summary) : 'No config to import.';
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
