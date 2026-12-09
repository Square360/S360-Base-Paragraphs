<?php

declare(strict_types=1);

namespace Drupal\Tests\s360_placeable_node_field\Unit\Plugin\Field\FieldFormatter;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\s360_placeable_node_field\Plugin\Field\FieldFormatter\S360PlaceableNodeFieldFormatter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rendered node field formatter.
 */
#[Group('s360_placeable_node_field')]
#[CoversClass(S360PlaceableNodeFieldFormatter::class)]
class S360PlaceableNodeFieldFormatterTest extends UnitTestCase {

  /**
   * Builds the formatter.
   */
  private function createFormatter(): S360PlaceableNodeFieldFormatter {
    $formatter = new S360PlaceableNodeFieldFormatter(
      's360_placeable_node_field_rendered',
      [],
      $this->createMock(FieldDefinitionInterface::class),
      [],
      '',
      'default',
      [],
    );
    $formatter->setStringTranslation($this->getStringTranslationStub());
    return $formatter;
  }

  /**
   * Builds a field item list on a paragraph whose parent is the given node.
   */
  private function createItems(string $value, ?NodeInterface $node): FieldItemListInterface {
    $paragraph = $this->createMock(ParagraphInterface::class);
    $paragraph->method('getParentEntity')->willReturn($node);

    $item = new \stdClass();
    $item->value = $value;

    $items = $this->createMock(FieldItemList::class);
    $items->method('isEmpty')->willReturn(FALSE);
    $items->method('getEntity')->willReturn($paragraph);
    $items->method('getIterator')->willReturn(new \ArrayIterator([0 => $item]));
    return $items;
  }

  /**
   * Builds a node mock exposing one field.
   */
  private function createNode(array $definitions, bool $can_edit, ?FieldItemListInterface $field = NULL): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(1);
    $node->method('getEntityTypeId')->willReturn('node');
    $node->method('getFieldDefinitions')->willReturn($definitions);
    $node->method('access')->willReturnCallback(
      fn (string $operation, $account = NULL, bool $as_object = FALSE) => AccessResult::allowedIf($operation === 'view' || $can_edit)
    );
    if ($field) {
      $node->method('get')->willReturn($field);
    }
    return $node;
  }

  /**
   * Creates a field config mock.
   */
  private function createFieldConfig(bool $placeable): FieldConfigInterface {
    $definition = $this->createMock(FieldConfigInterface::class);
    $definition->method('getThirdPartySetting')->willReturn($placeable ? TRUE : NULL);
    return $definition;
  }

  /**
   * Missing fields show a notice to editors only.
   */
  public function testMissingFieldNoticeOnlyForEditors(): void {
    $items = $this->createItems('field_missing', $this->createNode([], TRUE));
    $element = $this->createFormatter()->viewElements($items, 'en')[0];
    $this->assertSame('inline_template', $element['#type']);
    $this->assertSame('field_missing', $element['#context']['field_machine_name']);

    $items = $this->createItems('field_missing', $this->createNode([], FALSE));
    $element = $this->createFormatter()->viewElements($items, 'en')[0];
    $this->assertArrayNotHasKey('#type', $element);
  }

  /**
   * Fields no longer marked placeable (or base fields) are not rendered.
   */
  public function testNonPlaceableFieldIsNotRendered(): void {
    $field = $this->createMock(FieldItemList::class);
    $field->expects($this->never())->method('view');

    $node = $this->createNode(['field_a' => $this->createFieldConfig(FALSE)], FALSE, $field);
    $element = $this->createFormatter()->viewElements($this->createItems('field_a', $node), 'en')[0];
    $this->assertArrayNotHasKey('child', $element);

    $node = $this->createNode(['uid' => $this->createMock(FieldDefinitionInterface::class)], FALSE, $field);
    $element = $this->createFormatter()->viewElements($this->createItems('uid', $node), 'en')[0];
    $this->assertArrayNotHasKey('child', $element);
  }

  /**
   * A placeable, non-empty, accessible field is wrapped and rendered.
   */
  public function testPlaceableFieldIsRendered(): void {
    $field = $this->createMock(FieldItemList::class);
    $field->method('isEmpty')->willReturn(FALSE);
    $field->method('access')->willReturn(AccessResult::allowed());
    $field->method('view')->with('default')->willReturn(['#markup' => 'rendered']);

    $node = $this->createNode(['field_node_text' => $this->createFieldConfig(TRUE)], FALSE, $field);
    $element = $this->createFormatter()->viewElements($this->createItems('field_node_text', $node), 'en')[0];

    $this->assertSame('html_tag', $element['#type']);
    $this->assertSame(['node__node-text'], $element['#attributes']['class']);
    $this->assertSame(['#markup' => 'rendered'], $element['child'][0]);
  }

  /**
   * A field without view access renders nothing and no notice.
   */
  public function testFieldWithoutAccessRendersNothing(): void {
    $field = $this->createMock(FieldItemList::class);
    $field->method('access')->willReturn(AccessResult::forbidden());
    $field->expects($this->never())->method('view');

    $node = $this->createNode(['field_a' => $this->createFieldConfig(TRUE)], TRUE, $field);
    $element = $this->createFormatter()->viewElements($this->createItems('field_a', $node), 'en')[0];
    $this->assertArrayNotHasKey('#type', $element);
    $this->assertArrayNotHasKey('child', $element);
  }

  /**
   * A field that renders itself is rendered only once.
   */
  public function testRecursionIsStopped(): void {
    $formatter = $this->createFormatter();
    $inner = NULL;

    $field = $this->createMock(FieldItemList::class);
    $field->method('isEmpty')->willReturn(FALSE);
    $field->method('access')->willReturn(AccessResult::allowed());
    $node = $this->createNode(['field_a' => $this->createFieldConfig(TRUE)], FALSE, $field);
    $items = $this->createItems('field_a', $node);

    $field->method('view')->willReturnCallback(function () use ($formatter, $items, &$inner) {
      $inner = $formatter->viewElements($items, 'en')[0];
      return ['#markup' => 'outer'];
    });

    $outer = $formatter->viewElements($items, 'en')[0];

    $this->assertSame(['#markup' => 'outer'], $outer['child'][0]);
    $this->assertArrayNotHasKey('child', $inner);
  }

  /**
   * Nothing is rendered when the paragraph has no node parent.
   */
  public function testNoParentNodeRendersNothing(): void {
    $this->assertSame([], $this->createFormatter()->viewElements($this->createItems('field_a', NULL), 'en'));
  }

}
