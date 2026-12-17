<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

final class Location {
	public function __construct(
		public readonly float $latitude,
		public readonly float $longitude,
		public readonly string $name = '',
	) {
	}

	public static function fromValues(mixed $lat, mixed $lon, string $name = ''): ?self {
		if ($lat === null || $lon === null || $lat === '' || $lon === '') {
			return null;
		}
		if (!is_numeric($lat) || !is_numeric($lon)) {
			return null;
		}
		$lat = (float)$lat;
		$lon = (float)$lon;
		if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
			return null;
		}
		return new self($lat, $lon, $name);
	}
}
