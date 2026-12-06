<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 transport for the real SDK client ({@see AnthropicFakes::transport()}): answers every request with a
 * closure and keeps the requests, so nothing reaches the network.
 */
final class RecordingTransport implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param  Closure(RequestInterface): ResponseInterface  $respond
     */
    public function __construct(private readonly Closure $respond) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return ($this->respond)($request);
    }
}
