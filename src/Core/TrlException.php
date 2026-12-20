<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * The one exception type of the module. Controllers convert it to a WP_Error:
 *   { code, message, data: { status, errors: [ error items ] } }
 */
final class TrlException extends \RuntimeException
{
	/**
	 * @param list<array<string, mixed>> $errors error items (Errors::item())
	 */
	public function __construct(
		public readonly string $errorCode,
		string $message = '',
		public readonly array $errors = [],
		public readonly ?int $httpStatus = null,
		public readonly array $extra = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($message !== '' ? $message : Errors::message($errorCode), 0, $previous);
	}

	/** @param list<array<string, mixed>> $errors */
	public static function validation(array $errors, string $message = ''): self
	{
		return new self('trl_validation_failed', $message, $errors);
	}

	public static function notFound(string $entityType, string $id): self
	{
		return new self('trl_not_found', "{$entityType} not found: {$id}", [
			Errors::item('trl_not_found', "{$entityType} not found.", null, $id),
		]);
	}

	public static function of(string $code, string $message = '', ?string $path = null, ?string $entityId = null, ?string $reason = null, ?array $allowed = null): self
	{
		return new self($code, $message, [Errors::item($code, $message !== '' ? $message : null, $path, $entityId, $reason, $allowed)]);
	}

	public function status(): int
	{
		return $this->httpStatus ?? Errors::status($this->errorCode);
	}

	public function toWpError(): \WP_Error
	{
		$data = ['status' => $this->status(), 'errors' => $this->errors !== [] ? $this->errors : [Errors::item($this->errorCode, $this->getMessage())]];
		return new \WP_Error($this->errorCode, $this->getMessage(), $data + $this->extra);
	}
}
