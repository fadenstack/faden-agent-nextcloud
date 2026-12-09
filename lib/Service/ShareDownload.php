<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;

/**
 * Nextcloud's "Allow download" share permission, read through the public API the way Nextcloud's own DAV and download
 * checks read it: from the share of the storage a node is mounted from. This covers every share that Nextcloud mounts
 * into the recipient's files (user, group, Teams and Talk-room shares among them), whatever its type.
 *
 * The agent treats a file whose share has download turned off as metadata only. It never reads, returns, searches or
 * copies the file's contents, older versions included. Nextcloud's PHP file API does not apply this rule itself: only
 * its DAV and download paths do.
 */
final class ShareDownload {
	public const MESSAGE = 'This file is shared with you without download permission. The agent can see its name and details, not its contents.';

	/**
	 * False when the node, or any folder above it up to the person's home folder, is mounted from a share whose download
	 * permission is off. A share whose attributes cannot be read, or a folder above the node that cannot be found, counts
	 * as off.
	 */
	public static function allowed(Node $node, string $homePath): bool {
		$home = rtrim($homePath, '/');
		$seen = [];
		$current = $node;
		while (true) {
			$storage = $current->getStorage();
			$id = $storage->getId();
			if (!isset($seen[$id])) {
				$seen[$id] = true;
				if ($storage->instanceOfStorage(ISharedStorage::class)) {
					try {
						/** @var ISharedStorage $storage Wrapped share storages pass this call on to the share storage. */
						$attributes = $storage->getShare()->getAttributes();
					} catch (\Throwable) {
						return false;
					}
					if ($attributes?->getAttribute('permissions', 'download') === false) {
						return false;
					}
				}
			}
			$path = rtrim($current->getPath(), '/');
			if ($path === $home || !str_starts_with($path, $home . '/')) {
				return true;
			}
			try {
				$current = $current->getParent();
			} catch (NotFoundException) {
				return false;
			}
		}
	}
}
