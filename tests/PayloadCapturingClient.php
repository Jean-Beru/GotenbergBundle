<?php

namespace Sensiolabs\GotenbergBundle\Tests;

use Sensiolabs\GotenbergBundle\Builder\Payload;
use Sensiolabs\GotenbergBundle\Client\GotenbergClientInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Keeps the payload without reading its body, unlike GotenbergClientAsserter.
 */
final class PayloadCapturingClient implements GotenbergClientInterface
{
    private readonly MockHttpClient $httpClient;

    /**
     * @var list<Payload>
     */
    private array $payloads = [];

    public function __construct()
    {
        $this->httpClient = new MockHttpClient();
    }

    public function call(string $endpoint, Payload $payload): ResponseInterface
    {
        $this->payloads[] = $payload;

        return $this->httpClient->request('POST', $endpoint);
    }

    public function stream(ResponseInterface $response): ResponseStreamInterface
    {
        return $this->httpClient->stream($response);
    }

    public function getPayload(): Payload
    {
        return $this->payloads[array_key_last($this->payloads) ?? 0] ?? throw new \LogicException('No calls done. Did you forget to call the generate method?');
    }

    /**
     * @return list<Payload>
     */
    public function getPayloads(): array
    {
        return $this->payloads;
    }
}
