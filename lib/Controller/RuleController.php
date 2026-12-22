<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Controller;

use OCA\Watchdog\Model\Rule;
use OCA\Watchdog\Service\RuleEditor;
use OCA\Watchdog\Service\RuleStore;
use OCA\Watchdog\Service\UserFiles;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/** @psalm-suppress UnusedClass */
class RuleController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $session,
		private RuleStore $rules,
		private UserFiles $files,
		private ITimeFactory $time,
		private IURLGenerator $urls,
		private IL10N $l,
	) {
		parent::__construct($appName, $request);
	}

	/** All rules of the current account. A rule whose file is out of reach has no path. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/rules')]
	public function index(): DataResponse {
		$userId = $this->userId();
		return new DataResponse(array_map(function (Rule $rule) use ($userId): array {
			try {
				$node = $this->files->find($userId, $rule->fileId);
			} catch (\Throwable) {
				$node = null;
			}
			return $rule->toApi() + ['file' => $node === null ? null : $this->describe($node)];
		}, $this->rules->forUser($userId)));
	}

	/** The rule for one file, or the defaults with "exists" set to false. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/rules/{fileId}', requirements: ['fileId' => '\d+'])]
	public function show(string $fileId): DataResponse {
		$userId = $this->userId();
		$node = $this->files->find($userId, (int)$fileId);
		if ($node === null) {
			return $this->error($this->l->t('File or folder not found'), Http::STATUS_NOT_FOUND);
		}
		$rule = $this->rules->find($userId, (int)$fileId);
		return new DataResponse(
			($rule ?? new Rule($userId, (int)$fileId))->toApi()
			+ ['exists' => $rule !== null, 'hasEmail' => $this->hasEmail(), 'file' => $this->describe($node)],
		);
	}

	/**
	 * Create or change a rule. Settings that are not sent keep their value.
	 * The settings have the names that the other routes return.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/rules/{fileId}', requirements: ['fileId' => '\d+'])]
	public function save(string $fileId): DataResponse {
		$userId = $this->userId();
		$node = $this->files->find($userId, (int)$fileId);
		if ($node === null) {
			return $this->error($this->l->t('File or folder not found'), Http::STATUS_NOT_FOUND);
		}
		return $this->store($node, $this->request->getParams());
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/rules/{fileId}', requirements: ['fileId' => '\d+'])]
	public function delete(string $fileId): DataResponse {
		$this->rules->delete($this->userId(), (int)$fileId);
		return new DataResponse([]);
	}

	protected function store(Node $node, array $input): DataResponse {
		$userId = $this->userId();
		$fileId = (int)$node->getId();
		$current = $this->rules->find($userId, $fileId) ?? new Rule($userId, $fileId);
		try {
			$rule = RuleEditor::apply($current, $input, $node instanceof Folder, $this->time->getTime());
		} catch (\InvalidArgumentException $e) {
			return $this->error($this->l->t($e->getMessage()), Http::STATUS_BAD_REQUEST);
		}
		if ($rule->wantsEmail() && !$this->hasEmail()) {
			return $this->error($this->l->t('Your account has no email address. Add one in your personal settings.'), Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->rules->save($rule)->toApi() + ['exists' => true, 'hasEmail' => $this->hasEmail(), 'file' => $this->describe($node)]);
	}

	protected function error(string $message, int $status): DataResponse {
		return new DataResponse(['message' => $message], $status);
	}

	protected function userId(): string {
		return $this->session->getUser()?->getUID() ?? throw new \RuntimeException('No account is signed in');
	}

	private function hasEmail(): bool {
		return (string)$this->session->getUser()?->getEMailAddress() !== '';
	}

	private function describe(Node $node): array {
		return [
			'path' => UserFiles::path($node),
			'folder' => $node instanceof Folder,
			'url' => $this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $node->getId()]),
		];
	}
}
