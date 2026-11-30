<?php

namespace Sensiolabs\GotenbergBundle\Builder\Result;

use Sensiolabs\GotenbergBundle\Builder\Payload;
use Symfony\Contracts\HttpClient\ResponseInterface;

class GotenbergAsyncResult extends AbstractGotenbergResult
{
    public function __construct(
        private readonly ResponseInterface $response,
        private readonly Payload|null $payload = null,
    ) {
    }

    protected function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    protected function getPayload(): Payload|null
    {
        return $this->payload;
    }
}
