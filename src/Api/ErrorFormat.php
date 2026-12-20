<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Errors;

/**
 * Every error answer of the namespace ai-landing/v1 in the module format:
 * { code, message, data: { status, errors: [ { code, message, entity_id, path, reason, allowed, retryable } ] } }.
 * Errors produced by WordPress itself before a handler runs (invalid JSON, no route, invalid params,
 * authentication) and by the agent gate of AI-agent WP Access get data.errors[]; WordPress core codes are
 * mapped to module codes (the original is kept in data.wp_code), other codes stay as they are.
 * Only this namespace is touched (filter rest_post_dispatch).
 */
final class ErrorFormat
{
	/** @var array<string, array{0: string, 1: string}> WordPress code → [module code, reason] */
	private const MAP = [
		'rest_invalid_json' => ['trl_invalid_json', 'invalid_json'],
		'rest_no_route' => ['trl_not_found', 'no_route'],
		'rest_method_not_allowed' => ['trl_method_not_allowed', 'method_not_allowed'],
		'rest_invalid_param' => ['trl_validation_failed', 'invalid_param'],
		'rest_missing_callback_param' => ['trl_validation_failed', 'required'],
		'rest_forbidden' => ['trl_forbidden', 'forbidden'],
		'rest_not_logged_in' => ['trl_forbidden', 'not_logged_in'],
		'rest_cookie_invalid_nonce' => ['trl_forbidden', 'invalid_nonce'],
	];

	public static function boot(): void
	{
		add_filter('rest_post_dispatch', [self::class, 'filter'], 20, 3);
	}

	public static function filter(mixed $response, mixed $server = null, mixed $request = null): mixed
	{
		if (!$response instanceof \WP_HTTP_Response || !$request instanceof \WP_REST_Request) {
			return $response;
		}
		$ns = '/' . Controller::NS;
		$route = (string) $request->get_route();
		if ($route !== $ns && !str_starts_with($route, $ns . '/')) {
			return $response;
		}
		$status = (int) $response->get_status();
		$data = $response->get_data();
		if ($status < 400 || !is_array($data) || !is_string($data['code'] ?? null)) {
			return $response;
		}
		// Retry-After for "try again later" answers: the rate limit (per minute), busy database, a key in progress
		$retry = is_array($data['data'] ?? null) && is_numeric($data['data']['retry_after'] ?? null) ? (int) $data['data']['retry_after'] : null;
		if ($status === 429) {
			$retry ??= 60 - time() % 60;
		} elseif ($status === 503) {
			$retry ??= 2;
		}
		if ($retry !== null && !isset(array_change_key_case($response->get_headers())['retry-after'])) {
			$response->header('Retry-After', (string) max(1, $retry));
		}
		$extra = is_array($data['data'] ?? null) ? $data['data'] : [];
		if (isset($extra['errors']) && is_array($extra['errors'])) {
			return $response;
		}
		$response->set_data(self::convert($data, $status));
		return $response;
	}

	/** @return array{code:string, message:string, data:array} */
	public static function convert(array $data, int $status): array
	{
		$wpCode = (string) $data['code'];
		[$code, $reason] = self::MAP[$wpCode] ?? [$wpCode, $wpCode];
		$message = is_string($data['message'] ?? null) && $data['message'] !== '' ? $data['message'] : Errors::message($code);
		$extra = is_array($data['data'] ?? null) ? $data['data'] : [];
		$retryable = $status === 429 || $status >= 500 || (str_starts_with($code, 'trl_') && Errors::retryable($code));
		$items = [];
		$params = $extra['params'] ?? null;
		if (is_array($params)) {
			foreach ($params as $k => $v) {
				// rest_invalid_param: param => message; rest_missing_callback_param: list of names
				$name = is_int($k) && is_string($v) ? $v : (string) $k;
				$msg = is_int($k) ? 'Missing parameter: ' . $name : (is_string($v) ? $v : $message);
				$items[] = Errors::item($code, $msg, '/' . str_replace(['~', '/'], ['~0', '~1'], $name), null, $reason, null, false);
			}
		}
		if ($items === []) {
			$items[] = Errors::item($code, $message, null, null, $reason, null, $retryable);
		}
		foreach ((array) ($data['additional_errors'] ?? []) as $add) {
			if (is_array($add) && is_string($add['code'] ?? null)) {
				[$addCode, $addReason] = self::MAP[$add['code']] ?? [$add['code'], $add['code']];
				$items[] = Errors::item($addCode, is_string($add['message'] ?? null) ? $add['message'] : Errors::message($addCode), null, null, $addReason, null, $retryable);
			}
		}
		$extra['status'] = $status;
		$extra['errors'] = $items;
		if ($code !== $wpCode) {
			$extra['wp_code'] = $wpCode;
		}
		return ['code' => $code, 'message' => $message, 'data' => $extra];
	}
}
