<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Http;

/**
 * A request that got no answer, and whether it went out to the server before it failed.
 */
class RequestFailed extends \Exception
{
    public function __construct(string $message, public readonly bool $wentOut)
    {
        parent::__construct($message);
    }
}
