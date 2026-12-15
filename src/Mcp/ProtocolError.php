<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * A request that is wrong in itself, answered with a JSON-RPC error. A tool that fails answers with
 * a normal result marked isError instead, so that the model can react to it.
 */
final class ProtocolError extends \RuntimeException
{
    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;
    public const int INTERNAL_ERROR = -32603;
    public const int UNSUPPORTED_VERSION = -32022;

    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(int $code, string $message, public readonly ?array $data = null)
    {
        parent::__construct($message, $code);
    }
}
