<?php

/**
 * @file
 * Minimal PHPUnit bootstrap for running unit tests outside a Drupal site.
 *
 * Registers the namespaces unit tests need from the composer-installed core
 * and contrib modules plus the modules in this repository.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = require $root . '/vendor/autoload.php';

$loader->addPsr4('Drupal\\Tests\\', $root . '/vendor/drupal/core/tests/Drupal/Tests');
$loader->addPsr4('Drupal\\TestTools\\', $root . '/vendor/drupal/core/tests/Drupal/TestTools');

$core_modules = ['field', 'node', 'options', 'user'];
foreach ($core_modules as $module) {
  $loader->addPsr4("Drupal\\$module\\", "$root/vendor/drupal/core/modules/$module/src");
}

$modules = [
  's360_base_paragraphs' => $root,
  's360_placeable_node_field' => $root . '/modules/s360_placeable_node_field',
  'paragraphs' => $root . '/vendor/drupal/paragraphs',
  'entity_reference_revisions' => $root . '/vendor/drupal/entity_reference_revisions',
];
foreach ($modules as $module => $path) {
  $loader->addPsr4("Drupal\\$module\\", "$path/src");
  $loader->addPsr4("Drupal\\Tests\\$module\\", "$path/tests/src");
}
