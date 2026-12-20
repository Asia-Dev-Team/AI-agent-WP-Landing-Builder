<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/** Meta Pixel: fbevents.js from connect.facebook.net, fbq("init", id); events — fbq("trackSingle" | "trackSingleCustom", id, name, params). */
final class MetaPixel extends Adapter
{
	public const STANDARD = ['AddPaymentInfo', 'AddToCart', 'AddToWishlist', 'CompleteRegistration', 'Contact', 'CustomizeProduct', 'Donate', 'FindLocation', 'InitiateCheckout', 'Lead', 'Purchase', 'Schedule', 'Search', 'StartTrial', 'SubmitApplication', 'Subscribe', 'ViewContent'];

	public function id(): string
	{
		return 'meta_pixel';
	}

	public function title(): string
	{
		return 'Meta Pixel';
	}

	public function idPattern(): string
	{
		return '/^\d{8,20}$/D';
	}

	public function idExample(): string
	{
		return '123456789012345';
	}

	public function initSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'page_view' => ['type' => 'boolean', 'description' => 'PageView on load (default true).'],
			'autoconfig' => ['type' => 'boolean', 'description' => 'Automatic events of the pixel (default true).'],
		]];
	}

	public function hosts(): array
	{
		return ['connect.facebook.net'];
	}

	public function events(): string
	{
		return 'fbq("trackSingle", <public_id>, <event_name>, <params>) for standard events (' . implode(', ', self::STANDARD) . '), else fbq("trackSingleCustom", …) — only this pixel gets it.';
	}

	public function noscript(array $connection): ?string
	{
		$id = (string) ($connection['public_id'] ?? '');
		if (!$this->validId($id) || ($connection['init']['page_view'] ?? true) === false) {
			return null;
		}
		return '<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id=' . self::esc($id) . '&amp;ev=PageView&amp;noscript=1"></noscript>';
	}
}
