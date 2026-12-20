<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Service\FeedService;
use OCA\TelegramPlaner\Service\LinkService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\NoSameSiteCookieRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\ICacheFactory;
use OCP\IRequest;

/**
 * Öffentliche Adressen: Weiterleitung der Knöpfe (Klickzählung) und der Feed für die Website.
 */
class PublicController extends Controller {
	public function __construct(
		IRequest $request,
		private LinkService $links,
		private FeedService $feeds,
		private ICacheFactory $cacheFactory,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoSameSiteCookieRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function click(string $token): Response {
		// Dieselbe Person zählt innerhalb von 10 Minuten nur einmal (ohne die Adresse zu speichern)
		$count = true;
		try {
			$cache = $this->cacheFactory->createDistributed('telegramplaner-clicks');
			$key = hash('sha256', $this->request->getRemoteAddress() . '|' . (string)$this->request->getHeader('User-Agent') . '|' . $token);
			if ($cache->get($key) !== null) {
				$count = false;
			} else {
				$cache->set($key, 1, 600);
			}
		} catch (\Throwable) {
		}
		$url = $this->links->click($token, $count);
		if ($url === null) {
			$response = new DataDisplayResponse('Dieser Link ist nicht mehr gültig.', Http::STATUS_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
			return $response;
		}
		$response = new RedirectResponse($url);
		$response->addHeader('Cache-Control', 'no-store');
		$response->addHeader('Referrer-Policy', 'no-referrer');
		return $response;
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoSameSiteCookieRequired]
	#[BruteForceProtection(action: 'telegramplaner_feed')]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function feedJson(string $token, int $limit = 0, string $thema = ''): Response {
		$channel = $this->feeds->byToken($token);
		if ($channel === null) {
			$response = new JSONResponse(['message' => 'Feed nicht gefunden.'], Http::STATUS_NOT_FOUND);
			$response->throttle(['action' => 'telegramplaner_feed']);
			return $this->open($response);
		}
		$items = $this->feeds->items($channel, $limit > 0 ? $limit : null, $thema !== '' ? $thema : null);
		$response = new JSONResponse([
			'channel' => [
				'name' => (string)($channel->getChatTitle() ?: $channel->getName()),
				'link' => FeedService::channelLink($channel),
			],
			'updated' => date(DATE_ATOM),
			'items' => $items,
		]);
		$response->addHeader('Cache-Control', 'public, max-age=300');
		return $this->open($response);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoSameSiteCookieRequired]
	#[BruteForceProtection(action: 'telegramplaner_feed')]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function feedRss(string $token, string $thema = ''): Response {
		$channel = $this->feeds->byToken($token);
		if ($channel === null) {
			$response = new DataDisplayResponse('Feed nicht gefunden.', Http::STATUS_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
			$response->throttle(['action' => 'telegramplaner_feed']);
			return $response;
		}
		$self = $this->request->getServerProtocol() . '://' . $this->request->getServerHost() . $this->request->getRequestUri();
		$xml = $this->feeds->rss($channel, $this->feeds->items($channel, null, $thema !== '' ? $thema : null), $self);
		$response = new DataDisplayResponse($xml, Http::STATUS_OK, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
		$response->addHeader('Cache-Control', 'public, max-age=300');
		return $this->open($response);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoSameSiteCookieRequired]
	#[BruteForceProtection(action: 'telegramplaner_feed')]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function feedImage(string $token, int $id): Response {
		$channel = $this->feeds->byToken($token);
		$image = $channel !== null ? $this->feeds->image($channel, $id) : null;
		if ($image === null) {
			$response = new DataDisplayResponse('', Http::STATUS_NOT_FOUND);
			if ($channel === null) {
				$response->throttle(['action' => 'telegramplaner_feed']);
			}
			return $response;
		}
		$response = new DataDisplayResponse($image[0], Http::STATUS_OK, ['Content-Type' => $image[1]]);
		$response->addHeader('Cache-Control', 'public, max-age=86400');
		return $this->open($response);
	}

	/** Skript für das Element <nj-telegram-feed> auf der Website. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoSameSiteCookieRequired]
	public function embed(): Response {
		$js = (string)file_get_contents(dirname(__DIR__, 2) . '/embed/nj-telegram-feed.js');
		$response = new DataDisplayResponse($js, Http::STATUS_OK, ['Content-Type' => 'application/javascript; charset=utf-8']);
		$response->addHeader('Cache-Control', 'public, max-age=3600');
		return $this->open($response);
	}

	/** Abrufbar von anderen Websites (ohne Anmeldedaten). */
	private function open(Response $response): Response {
		$response->addHeader('Access-Control-Allow-Origin', '*');
		$response->addHeader('Cross-Origin-Resource-Policy', 'cross-origin');
		$response->addHeader('X-Robots-Tag', 'noindex');
		return $response;
	}
}
