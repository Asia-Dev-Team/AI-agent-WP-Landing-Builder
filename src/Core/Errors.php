<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Catalog of machine-readable error codes: code => HTTP status, default message, retryable.
 * Modules add their own codes with register(). Served by GET /registry/errors.
 *
 * Error item (one problem) — the shape used everywhere in data.errors[]:
 *   { code, message, entity_id, path (JSON Pointer), reason, allowed, retryable }
 */
final class Errors
{
	/** @var array<string, array{status:int, message:string, retryable:bool, module:string}> */
	private static array $catalog = [
		'trl_invalid_json' => ['status' => 400, 'message' => 'Request body is not valid JSON.', 'retryable' => false, 'module' => 'core'],
		'trl_bad_request' => ['status' => 400, 'message' => 'The request is malformed.', 'retryable' => false, 'module' => 'core'],
		'trl_confirm_required' => ['status' => 400, 'message' => 'Deletion must be confirmed: send header X-Agent-Confirm equal to the entity id.', 'retryable' => false, 'module' => 'core'],
		'trl_forbidden' => ['status' => 403, 'message' => 'Not allowed.', 'retryable' => false, 'module' => 'core'],
		'trl_not_found' => ['status' => 404, 'message' => 'Entity not found.', 'retryable' => false, 'module' => 'core'],
		'trl_method_not_allowed' => ['status' => 405, 'message' => 'This method is not allowed for the route.', 'retryable' => false, 'module' => 'core'],
		'trl_revision_conflict' => ['status' => 409, 'message' => 'Revision conflict: the entity was changed by another request. Re-read it and retry with the current revision.', 'retryable' => true, 'module' => 'core'],
		'trl_idempotency_in_progress' => ['status' => 409, 'message' => 'A request with this Idempotency-Key is still being processed.', 'retryable' => true, 'module' => 'core'],
		'trl_conflict' => ['status' => 409, 'message' => 'The operation conflicts with the current state.', 'retryable' => false, 'module' => 'core'],
		'trl_dependency_conflict' => ['status' => 409, 'message' => 'The operation is blocked by dependent objects.', 'retryable' => false, 'module' => 'core'],
		'trl_payload_too_large' => ['status' => 413, 'message' => 'The request is too large.', 'retryable' => false, 'module' => 'core'],
		'trl_unsupported_media_type' => ['status' => 415, 'message' => 'Unsupported Content-Type.', 'retryable' => false, 'module' => 'core'],
		'trl_validation_failed' => ['status' => 422, 'message' => 'Request validation failed.', 'retryable' => false, 'module' => 'core'],
		'trl_patch_failed' => ['status' => 422, 'message' => 'The patch could not be applied.', 'retryable' => false, 'module' => 'core'],
		'trl_idempotency_mismatch' => ['status' => 422, 'message' => 'Idempotency-Key was already used with a different request.', 'retryable' => false, 'module' => 'core'],
		'trl_batch_failed' => ['status' => 422, 'message' => 'A batch operation failed; nothing was applied.', 'retryable' => false, 'module' => 'core'],
		'trl_locked_default' => ['status' => 422, 'message' => 'This value is a security or integrity limit and cannot be overridden.', 'retryable' => false, 'module' => 'core'],
		'trl_precondition_required' => ['status' => 428, 'message' => 'Send If-Match with the current revision of the entity.', 'retryable' => true, 'module' => 'core'],
		'trl_internal' => ['status' => 500, 'message' => 'Internal error.', 'retryable' => true, 'module' => 'core'],
		'trl_outcome_unknown' => ['status' => 500, 'message' => 'The operation may or may not have been applied (the database transaction was lost). Re-read the entity; repeat only with a new Idempotency-Key.', 'retryable' => false, 'module' => 'core'],
		'trl_busy' => ['status' => 503, 'message' => 'The database is busy (deadlock or lock wait timeout); nothing was applied. Retry the request.', 'retryable' => true, 'module' => 'core'],
	];

	public static function register(string $code, int $status, string $message, bool $retryable, string $module): void
	{
		if (!str_starts_with($code, 'trl_')) {
			throw new \InvalidArgumentException("Error codes must start with trl_: {$code}");
		}
		if (isset(self::$catalog[$code]) && self::$catalog[$code]['module'] !== $module) {
			throw new \LogicException("Error code {$code} already belongs to module " . self::$catalog[$code]['module']);
		}
		self::$catalog[$code] = ['status' => $status, 'message' => $message, 'retryable' => $retryable, 'module' => $module];
	}

	/** @return array<string, array{status:int, message:string, retryable:bool, module:string}> */
	public static function catalog(): array
	{
		ksort(self::$catalog);
		return self::$catalog;
	}

	public static function status(string $code): int
	{
		return self::$catalog[$code]['status'] ?? 500;
	}

	public static function message(string $code): string
	{
		return self::$catalog[$code]['message'] ?? 'Error.';
	}

	public static function retryable(string $code): bool
	{
		return self::$catalog[$code]['retryable'] ?? false;
	}

	/**
	 * Build one error item.
	 *
	 * @param list<mixed>|null $allowed
	 * @return array{code:string, message:string, entity_id:?string, path:?string, reason:?string, allowed:?array, retryable:bool}
	 */
	public static function item(
		string $code,
		?string $message = null,
		?string $path = null,
		?string $entityId = null,
		?string $reason = null,
		?array $allowed = null,
		?bool $retryable = null,
	): array {
		return [
			'code' => $code,
			'message' => $message ?? self::message($code),
			'entity_id' => $entityId,
			'path' => $path,
			'reason' => $reason,
			'allowed' => $allowed,
			'retryable' => $retryable ?? self::retryable($code),
		];
	}
}
