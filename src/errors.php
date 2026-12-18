<?php

declare(strict_types=1);

// Typed errors, one per case of the protocol's error table. They live in one file, loaded by
// Composer's classmap, so the whole table reads at once.

namespace OtterAgents;

/** Base of every error of the SDK. */
class OtterAgentsException extends \RuntimeException
{
    /**
     * @param string $errorCode the protocol's code (spec_changed, ...) or the run's reason (max_steps, ...)
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = '',
        public readonly bool $retryable = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

/** 400: the spec or the request is invalid, or URL and key are missing. */
class InvalidException extends OtterAgentsException
{
}

/** 401: the key is missing, invalid or revoked. */
class UnauthorizedException extends OtterAgentsException
{
}

/** 404: the run does not exist or belongs to another tenant. */
class NotFoundException extends OtterAgentsException
{
}

/** 409: a run with this key exists with another spec. */
class SpecChangedException extends OtterAgentsException
{
}

/** 410: cancelling a run that already ended in completed or failed. */
class RunFinishedException extends OtterAgentsException
{
}

/** 429 (the tenant's cap of runs at once), or a run that ended at its step or duration limit. A job can try again later. */
class LimitException extends OtterAgentsException
{
}

/** The engine kept failing after every retry. The run stays alive and a retry with the same key picks it up. */
class UnavailableException extends OtterAgentsException
{
}

/** The run ended in failed for a reason other than a limit. The reason is in errorCode. */
class RunFailedException extends OtterAgentsException
{
}

/** The run was cancelled by the app or by Otter. */
class RunCancelledException extends OtterAgentsException
{
}
