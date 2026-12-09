<?php

declare(strict_types=1);

namespace Drupal\s360_placeable_node_field\Plugin\Field\FieldFormatter;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Plugin implementation of the 'placeable node field' formatter.
 */
#[FieldFormatter(
  id: 's360_placeable_node_field_rendered',
  label: new TranslatableMarkup('Rendered Node Field'),
  field_types: ['list_string'],
)]
class S360PlaceableNodeFieldFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getName() === 'field_node_field';
  }

  /**
   * Node/field pairs currently being rendered, to stop infinite recursion.
   *
   * @var bool[]
   */
  private static array $rendering = [];

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    if ($items->isEmpty()) {
      return [];
    }

    $paragraph = $items->getEntity();
    $node = $paragraph instanceof ParagraphInterface ? $paragraph->getParentEntity() : NULL;

    if (!$node instanceof NodeInterface) {
      return [];
    }

    // The output depends on the viewer's access, so bubble that cacheability
    // even when nothing is rendered.
    $node_access = $node->access('view', NULL, TRUE);
    if (!$node_access->isAllowed()) {
      return [$this->withCacheability([], $node_access)];
    }

    $node_fields = $node->getFieldDefinitions();
    $edit_access = $node->access('update', NULL, TRUE);

    $elements = [];
    foreach ($items as $delta => $item) {
      $element = $this->viewElement((string) $item->value, $node, $node_fields, $edit_access);
      $elements[$delta] = $this->withCacheability($element, $node_access);
    }

    return $elements;
  }

  /**
   * Render a single field item.
   */
  protected function viewElement(string $field_machine_name, NodeInterface $node, array $node_fields, AccessResultInterface $edit_access): array {
    $definition = $node_fields[$field_machine_name] ?? NULL;

    // Only fields currently marked as placeable may be rendered, so stale
    // values can never expose base fields or fields that were unmarked.
    if (
      !$definition instanceof FieldConfigInterface
      || !$definition->getThirdPartySetting('s360_placeable_node_field', 'is_placeable')
    ) {
      return $this->buildErrorElement($field_machine_name, $edit_access);
    }

    $field = $node->get($field_machine_name);

    $field_access = $field->access('view', NULL, TRUE);
    if (!$field_access->isAllowed()) {
      return $this->withCacheability([], $field_access);
    }

    if ($field->isEmpty()) {
      return $this->withCacheability($this->buildErrorElement($field_machine_name, $edit_access), $field_access);
    }

    // A placeable field that (indirectly) contains this paragraph would
    // otherwise render itself forever.
    $key = $node->getEntityTypeId() . ':' . $node->id() . ':' . $field_machine_name;
    if (isset(self::$rendering[$key])) {
      return [];
    }

    self::$rendering[$key] = TRUE;
    try {
      $view = $field->view('default');
    }
    finally {
      unset(self::$rendering[$key]);
    }

    $element = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => [
        'class' => [
          'node__' . str_replace(['field_', '_'], ['', '-'], $field_machine_name),
        ],
      ],
      'child' => [$view],
    ];

    return $this->withCacheability($element, $field_access);
  }

  /**
   * Build a notice for missing/empty fields, shown only to content editors.
   */
  private function buildErrorElement(string $field_machine_name, AccessResultInterface $edit_access): array {
    $element = [];
    if ($edit_access->isAllowed()) {
      $element = [
        '#type' => 'inline_template',
        '#template' => '<strong>{{ field_machine_name }}</strong> {{ reason }}.',
        '#context' => [
          'field_machine_name' => $field_machine_name,
          'reason' => $this->t('is not a placeable field, does not exist, or its value is empty'),
        ],
      ];
    }

    return $this->withCacheability($element, $edit_access);
  }

  /**
   * Adds the cacheability of an access result to a render array.
   */
  private function withCacheability(array $element, AccessResultInterface $access): array {
    CacheableMetadata::createFromRenderArray($element)
      ->merge(CacheableMetadata::createFromObject($access))
      ->applyTo($element);

    return $element;
  }

}
