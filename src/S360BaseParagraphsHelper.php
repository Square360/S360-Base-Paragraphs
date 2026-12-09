<?php

declare(strict_types=1);

namespace Drupal\s360_base_paragraphs;

use Drupal\Component\Diff\Diff;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Serialization\Yaml;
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
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private LoggerInterface $logger,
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
  public function getChangedPaths(mixed $a, mixed $b, array $path = []): array {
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
  public function copyPath(array $source, array &$target, array $path): void {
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
  public function formatDiff(array $from, array $to): string {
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
   * Removes site-specific keys and sorts config for comparison.
   *
   * @param array $data
   *   The config data.
   *
   * @return array
   *   The normalized data.
   */
  public function normalizeConfig(array $data): array {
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
   * Checks whether a config name is an entity form or view display.
   *
   * @param string $name
   *   The config name.
   *
   * @return bool
   *   TRUE for core.entity_form_display.* and core.entity_view_display.*.
   */
  public function isEntityDisplay(string $name): bool {
    return str_starts_with($name, 'core.entity_form_display.') || str_starts_with($name, 'core.entity_view_display.');
  }

}
