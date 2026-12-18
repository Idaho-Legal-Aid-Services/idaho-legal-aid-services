<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Access to assistant passages.
 *
 * A passage holds text of a published, approved page and nothing else, and a
 * row is removed when its page stops qualifying, so anyone may view one: the
 * search backend checks view access for every match of a visitor's query.
 * Rows are written only by PassageBuilder; changing one by hand needs the
 * assistant's administer permission.
 */
class AssistantPassageAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResult {
    if ($operation === 'view') {
      return AccessResult::allowed()->addCacheableDependency($entity);
    }

    return AccessResult::allowedIfHasPermission($account, 'administer ilas site assistant');
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResult {
    return AccessResult::allowedIfHasPermission($account, 'administer ilas site assistant');
  }

}
