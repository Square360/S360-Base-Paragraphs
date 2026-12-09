<?php

declare(strict_types=1);

namespace Drupal\Tests\s360_placeable_node_field\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\s360_placeable_node_field\S360PlaceableNodeFieldHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the placeable node field helper.
 */
#[Group('s360_placeable_node_field')]
#[CoversClass(S360PlaceableNodeFieldHelper::class)]
class S360PlaceableNodeFieldHelperTest extends UnitTestCase {

  /**
   * The cache backend mock.
   */
  private CacheBackendInterface $cache;

  /**
   * The entity field manager mock.
   */
  private EntityFieldManagerInterface $entityFieldManager;

  /**
   * The helper under test.
   */
  private S360PlaceableNodeFieldHelper $helper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->cache = $this->createMock(CacheBackendInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->helper = new S360PlaceableNodeFieldHelper(
      $this->cache,
      $this->entityFieldManager,
      $this->createMock(LoggerInterface::class),
    );

    $container = new ContainerBuilder();
    $container->set('s360_placeable_node_field.helper', $this->helper);
    \Drupal::setContainer($container);
  }

  /**
   * Creates a field config mock.
   */
  private function createFieldConfig(string $label, bool $placeable): FieldConfigInterface {
    $field = $this->createMock(FieldConfigInterface::class);
    $field->method('getLabel')->willReturn($label);
    $field->method('getThirdPartySetting')
      ->with('s360_placeable_node_field', 'is_placeable')
      ->willReturn($placeable ? TRUE : NULL);
    return $field;
  }

  /**
   * Only configurable fields marked placeable are returned and cached.
   */
  public function testGetPlaceableNodeFieldsFiltersAndCaches(): void {
    $this->cache->method('get')->willReturn(FALSE);
    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'page')
      ->willReturn([
        'title' => $this->createMock(FieldDefinitionInterface::class),
        'field_yes' => $this->createFieldConfig('Yes', TRUE),
        'field_no' => $this->createFieldConfig('No', FALSE),
      ]);

    $this->cache->expects($this->once())
      ->method('set')
      ->with(
        's360_placeable_node_field:page',
        ['field_yes' => 'Yes'],
        CacheBackendInterface::CACHE_PERMANENT,
        ['node_type:page', 'config:field_config_list', 'entity_field_info'],
      );

    $this->assertSame(['field_yes' => 'Yes'], $this->helper->getPlaceableNodeFields('page'));
  }

  /**
   * A cache hit skips building the list.
   */
  public function testGetPlaceableNodeFieldsUsesCache(): void {
    $this->cache->method('get')->willReturn((object) ['data' => ['field_a' => 'A']]);
    $this->entityFieldManager->expects($this->never())->method('getFieldDefinitions');
    $this->cache->expects($this->never())->method('set');

    $this->assertSame(['field_a' => 'A'], $this->helper->getPlaceableNodeFields('page'));
  }

  /**
   * The allowed values come from the paragraph's parent node bundle.
   */
  public function testAllowedValuesUsesParentNode(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('page');
    $paragraph = $this->createMock(ParagraphInterface::class);
    $paragraph->method('getParentEntity')->willReturn($node);

    $this->cache->method('get')->willReturn((object) ['data' => ['field_a' => 'A']]);

    $this->assertSame(['field_a' => 'A'], S360PlaceableNodeFieldHelper::nodeFieldAllowedValuesFunction(
      $this->createMock(FieldStorageDefinitionInterface::class),
      $paragraph,
    ));
  }

  /**
   * No paragraph or no node parent yields no allowed values.
   */
  public function testAllowedValuesEmptyWithoutNode(): void {
    $definition = $this->createMock(FieldStorageDefinitionInterface::class);
    $this->assertSame([], S360PlaceableNodeFieldHelper::nodeFieldAllowedValuesFunction($definition, NULL));

    $paragraph = $this->createMock(ParagraphInterface::class);
    $paragraph->method('getParentEntity')->willReturn(NULL);
    $this->assertSame([], S360PlaceableNodeFieldHelper::nodeFieldAllowedValuesFunction($definition, $paragraph));
  }

  /**
   * The edit form builder sets or removes the third-party setting.
   */
  public function testFieldConfigEditFormBuilder(): void {
    $form = [];
    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->method('getValue')->with('is_placeable')->willReturnOnConsecutiveCalls(1, 0);

    $field_config = $this->createMock(FieldConfigInterface::class);
    $field_config->expects($this->once())
      ->method('setThirdPartySetting')
      ->with('s360_placeable_node_field', 'is_placeable', TRUE);
    $field_config->expects($this->once())
      ->method('unsetThirdPartySetting')
      ->with('s360_placeable_node_field', 'is_placeable');

    $this->helper->fieldConfigEditFormBuilder('node', $field_config, $form, $form_state);
    $this->helper->fieldConfigEditFormBuilder('node', $field_config, $form, $form_state);
  }

}
