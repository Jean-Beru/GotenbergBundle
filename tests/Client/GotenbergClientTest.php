<?php

namespace Sensiolabs\GotenbergBundle\Tests\Client;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sensiolabs\GotenbergBundle\Builder\Payload;
use Sensiolabs\GotenbergBundle\Client\GotenbergClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpFoundation\Response;

final class GotenbergClientTest extends TestCase
{
    public function testContentTypeBoundaryIsTheOneOfTheBody(): void
    {
        $requests = [];
        $gotenbergClient = new GotenbergClient(self::createRecordingHttpClient($requests));

        $gotenbergClient->call('/some/url', new Payload([['url' => 'https://google.com']], []));

        self::assertCount(1, $requests);
        self::assertSame(1, preg_match('#^multipart/form-data; boundary=(?P<boundary>.+)$#', $requests[0]['contentType'], $matches));
        self::assertStringStartsWith('--'.$matches['boundary']."\r\n", $requests[0]['body']);
        self::assertStringEndsWith('--'.$matches['boundary']."--\r\n", $requests[0]['body']);
    }

    public function testBodyIsSentAgainWhenTheRequestIsRetried(): void
    {
        $requests = [];
        $httpClient = new RetryableHttpClient(self::createRecordingHttpClient($requests, [503, 200]), new GenericRetryStrategy(delayMs: 0), 1);

        $response = (new GotenbergClient($httpClient))->call('/some/url', new Payload([['url' => 'https://google.com']], []));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $requests);
        self::assertNotSame('', $requests[0]['body']);
        self::assertSame($requests[0]['body'], $requests[1]['body']);
    }

    /**
     * @param list<array{contentType: string, body: string}> $requests
     * @param list<int>                                      $statusCodes
     */
    private static function createRecordingHttpClient(array &$requests, array $statusCodes = [200]): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$statusCodes): MockResponse {
            $body = '';
            while ('' !== $chunk = $options['body'](16372)) {
                $body .= $chunk;
            }

            $contentType = '';
            foreach ($options['headers'] as $header) {
                if (0 === stripos($header, 'content-type: ')) {
                    $contentType = substr($header, 14);
                }
            }

            $requests[] = ['contentType' => $contentType, 'body' => $body];

            return new MockResponse('', ['http_code' => array_shift($statusCodes) ?? 200]);
        }, 'http://localhost:3000');
    }

    public function testCallIsCorrectlyFormatted(): void
    {
        /** @var string $stream */
        $stream = file_get_contents(__DIR__.'/../Fixtures/pdf/simple_pdf.pdf');
        $mockResponse = new MockResponse($stream, [
            'http_code' => Response::HTTP_OK,
            'response_headers' => [
                'accept-ranges' => 'bytes',
                'content-disposition' => 'attachment; filename="simple_pdf.pdf"',
                'content-length' => \strlen($stream),
                'content-type' => 'application/pdf',
            ],
        ]);

        $mockClient = new MockHttpClient([$mockResponse], baseUri: 'http://localhost:3000');

        $payload = new Payload(
            [['url' => 'https://google.com']],
            ['SomeHeader' => 'SomeValue'],
        );

        $gotenbergClient = new GotenbergClient($mockClient);
        $response = $gotenbergClient->call('/some/url', $payload);

        self::assertSame(1, $mockClient->getRequestsCount());
        self::assertSame('POST', $mockResponse->getRequestMethod());
        self::assertSame('http://localhost:3000/some/url', $mockResponse->getRequestUrl());

        $requestHeaders = array_reduce($mockResponse->getRequestOptions()['headers'], static function (array $carry, string $header): array {
            [$key, $value] = explode(': ', $header, 2);

            $carry[$key] ??= [];
            $carry[$key][] = $value;

            return $carry;
        }, []);

        self::assertArrayHasKey('SomeHeader', $requestHeaders);
        self::assertSame('SomeValue', $requestHeaders['SomeHeader'][0]);

        self::assertArrayHasKey('Content-Type', $requestHeaders);
        $requestContentType = $requestHeaders['Content-Type'][0];

        self::assertMatchesRegularExpression('#^multipart/form-data; boundary=(?P<boundary>.*)$#', $requestContentType);

        $responseHeaders = $response->getHeaders();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $responseHeaders['content-type'][0]);
        self::assertSame('attachment; filename="simple_pdf.pdf"', $responseHeaders['content-disposition'][0]);
        self::assertSame('13624', $responseHeaders['content-length'][0]);
    }

    #[DataProvider('provideFilenameIsUnfolded')]
    public function testFilenameIsUnfolded(string $filename): void
    {
        $mockResponse = new MockResponse();
        $mockClient = new MockHttpClient([$mockResponse], baseUri: 'http://localhost:3000');

        $payload = new Payload(
            [['url' => 'https://google.com']],
            ['Gotenberg-Output-Filename' => $filename],
        );

        $gotenbergClient = new GotenbergClient($mockClient);
        $gotenbergClient->call('/some/url', $payload);

        self::assertContains("Gotenberg-Output-Filename: $filename", $mockResponse->getRequestOptions()['headers']);
    }

    public static function provideFilenameIsUnfolded(): \Generator
    {
        yield 'Short filename' => ['my_file'];
        yield 'Long filename' => ['my_file_with_a_very_long_filename_that_should_be_unfolded'];
        // @see https://github.com/sensiolabs/GotenbergBundle/issues/216
        yield 'Long filename with spaces' => ['Reservation - Holiday Park The Mooing Cow - 2025-0110'];
        yield 'Long filename with long spaces' => ['Reservation   -   Holiday   Park   The   Mooing   Cow   -   2025-0110'];
    }
}
