<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Settings;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Service\SelfUpdateService;
use OCA\TelegramPlaner\Service\SettingsService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private SettingsService $settings,
		private SelfUpdateService $updater,
		private IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin-settings', $this->settings->getAdminSettings());
		$this->initialState->provideInitialState('update-status', $this->updater->status(false));
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 50;
	}
}
