<?php

declare(strict_types=1);

namespace Drupal\s360_placeable_node_field;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Psr\Log\LoggerInterface;

/**
 * Helper class for s360_placeable_node_field operations.
 */
final class S360PlaceableNodeFieldHelper {

  /**
   * Construct an S360PlaceableNodeFieldHelper service.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend service.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   */
  public function __construct(
    private readonly CacheBackendInterface $cache,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private LoggerInterface $logger,
  ) {}

  /**
   * Allowed values callback for field_node_field.
   *
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface $definition
   *   The field storage definition.
   * @param \Drupal\paragraphs\ParagraphInterface|null $entity
   *   The entity being created if applicable.
   * @param bool $cacheable
   *   Boolean indicating if the results are cacheable.
   *
   * @return array
   *   An associative array of field names and labels.
   */
  public static function nodeFieldAllowedValuesFunction(FieldStorageDefinitionInterface $definition, ?ParagraphInterface $entity = NULL, &$cacheable = TRUE) {
    if (!$entity instanceof ParagraphInterface) {
      return [];
    }

    // layout_paragraphs sets this dynamic property only while building its
    // forms; elsewhere (validation, API, migrations) use the parent entity.
    $node = isset($entity->_layoutParagraphsLayout)
      ? $entity->_layoutParagraphsLayout->getEntity()
      : $entity->getParentEntity();

    if (!$node instanceof NodeInterface) {
      return [];
    }

    // Allowed values callbacks are invoked statically, so there is no instance
    // with the injected services; fetch the service to reach the instance
    // method.
    return \Drupal::service('s360_placeable_node_field.helper')
      ->getPlaceableNodeFields($node->bundle());
  }

  /**
   * Form builder for the field config edit form.
   *
   * Saving the field config invalidates the config:field_config_list cache
   * tag, which the cached placeable fields depend on.
   */
  public function fieldConfigEditFormBuilder(string $entity_type, FieldConfigInterface $field_config, array &$form, FormStateInterface $form_state) {
    if ($form_state->getValue('is_placeable')) {
      $field_config->setThirdPartySetting('s360_placeable_node_field', 'is_placeable', TRUE);
    }
    else {
      $field_config->unsetThirdPartySetting('s360_placeable_node_field', 'is_placeable');
    }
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
   * Gets all placeable fields of a node bundle.
   *
   * @param string $node_bundle
   *   The target bundle to get the placeable fields from.
   *
   * @return array
   *   An array of valid values in the form:
   *   - field_name => "Field Label"
   */
  public function getPlaceableNodeFields(string $node_bundle): array {
    $cache_key = "s360_placeable_node_field:{$node_bundle}";

    if ($cached = $this->cache->get($cache_key)) {
      return $cached->data;
    }

    $fields = [];
    foreach ($this->entityFieldManager->getFieldDefinitions('node', $node_bundle) as $field_name => $field_definition) {
      // Base fields are not FieldConfig, so only user-added fields qualify.
      if (
        $field_definition instanceof FieldConfigInterface
        && $field_definition->getThirdPartySetting('s360_placeable_node_field', 'is_placeable')
      ) {
        $fields[$field_name] = (string) $field_definition->getLabel();
      }
    }

    // Any field config change (including config import) invalidates the list.
    $this->cache->set($cache_key, $fields, CacheBackendInterface::CACHE_PERMANENT, [
      "node_type:$node_bundle",
      'config:field_config_list',
      'entity_field_info',
    ]);

    return $fields;
  }

}
