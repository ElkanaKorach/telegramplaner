<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Bible\BibleService;
use OCA\TelegramPlaner\Bible\RefLinker;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Service\ActionService;
use OCA\TelegramPlaner\Service\AgentKeyService;
use OCA\TelegramPlaner\Service\BlockService;
use OCA\TelegramPlaner\Service\ImageService;
use OCA\TelegramPlaner\Service\PlaceholderService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private IInitialState $initialState,
		private IGroupManager $groupManager,
		private AgentKeyService $agentKeys,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$placeholders = [];
		foreach (PlaceholderService::LIST as $key => $label) {
			$placeholders[] = ['key' => $key, 'label' => $label];
		}
		$this->initialState->provideInitialState('placeholders', $placeholders);
		$this->initialState->provideInitialState('blocks', [
			'verseModes' => BlockService::VERSE_MODES,
			'poolModes' => BlockService::POOL_MODES,
			'bible' => BibleService::label(BibleService::DEFAULT),
		]);
		$this->initialState->provideInitialState('is-admin', $this->userId !== null && $this->groupManager->isAdmin($this->userId));
		$this->initialState->provideInitialState('agents', $this->userId !== null && $this->agentKeys->mayUse($this->userId));
		$this->initialState->provideInitialState('features', [
			'translations' => RefLinker::TRANSLATIONS,
			'imageFormats' => array_map(static fn ($f) => $f[2], ImageService::FORMATS),
			'positions' => ImageService::POSITIONS,
			'imagesAvailable' => ImageService::available(),
			'crescentLabels' => CrescentVisibility::LABELS,
			'maxDeleteMinutes' => ActionService::MAX_DELETE_MINUTES,
		]);

		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		return new TemplateResponse(Application::APP_ID, 'main');
	}
}
