<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Controller;

use OCA\Watchdog\Model\FileEvent;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\Folder;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Container\ContainerInterface;

/**
 * Lets clients that create shares, such as NextcloudShare, subscribe the owner of
 * a share in one step. Same parameters and answer as the API of Abonnieren.
 *
 * @psalm-suppress UnusedClass
 */
class ShareController extends RuleController {
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/share-notifications')]
	public function subscribe(ContainerInterface $container, string $shareId = '', string $eventMask = ''): DataResponse {
		$mask = ctype_digit($eventMask) ? (int)$eventMask : 0;
		if (!ctype_digit($shareId) || $mask < 1 || $mask > FileEvent::ALL) {
			return $this->error('Invalid share ID or event mask', Http::STATUS_BAD_REQUEST);
		}
		try {
			$share = $container->get(IManager::class)->getShareById('ocinternal:' . $shareId, $this->userId());
		} catch (ShareNotFound) {
			return $this->error('Share not found', Http::STATUS_NOT_FOUND);
		}
		// The same answer as for a missing share, so that ids reveal nothing.
		if ($share->getSharedBy() !== $this->userId()) {
			return $this->error('Share not found', Http::STATUS_NOT_FOUND);
		}
		if (!in_array($share->getShareType(), [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_LINK, IShare::TYPE_EMAIL], true)) {
			return $this->error('This type of share is not supported', Http::STATUS_BAD_REQUEST);
		}

		$node = $share->getNode();
		$response = $this->store($node, ['events' => FileEvent::keysFromMask($mask)]);
		if ($response->getStatus() !== Http::STATUS_OK) {
			return $response;
		}
		return new DataResponse([
			'enabled' => true,
			'shareId' => (int)$shareId,
			'nodeId' => (int)$node->getId(),
			'eventMask' => $node instanceof Folder ? $mask : $mask & ~FileEvent::Upload->value,
		]);
	}
}
