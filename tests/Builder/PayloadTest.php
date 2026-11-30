<?php

namespace Sensiolabs\GotenbergBundle\Tests\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sensiolabs\GotenbergBundle\Builder\Payload;
use Sensiolabs\GotenbergBundle\Builder\Util\StreamedDataPart;
use Sensiolabs\GotenbergBundle\Exception\LogicException;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;

#[CoversClass(Payload::class)]
final class PayloadTest extends TestCase
{
    /**
     * A streamed part registers extra fields while it is rendered, so the deferred fields must be resolved
     * against the state left behind by the parts already written to the wire.
     */
    public function testBodyToIterableSendsFieldsRegisteredWhileRendering(): void
    {
        $payload = new Payload(self::createBodyFactory(), []);

        self::assertSame(['index.html', 'late.txt'], self::filenamesOf($payload));
    }

    /**
     * Reading the fields before the body is sent cannot trigger the rendering, so the snapshot it returns is
     * incomplete. Memoizing it would make the request itself miss those fields.
     */
    public function testReadingBodyOptionsEarlyDoesNotTruncateTheBody(): void
    {
        $payload = new Payload(self::createBodyFactory(), []);

        self::assertCount(1, $payload->getBodyOptions());
        self::assertSame(['index.html', 'late.txt'], self::filenamesOf($payload));
    }

    public function testBodyIsNotResolvedUntilItHasBeenSent(): void
    {
        $payload = new Payload(self::createBodyFactory(), []);

        self::assertFalse($payload->isBodyResolved());

        self::filenamesOf($payload);

        self::assertTrue($payload->isBodyResolved());
    }

    public function testFieldsGivenUpfrontAreResolvedFromTheStart(): void
    {
        $payload = new Payload([['url' => 'https://example.com']], []);

        self::assertTrue($payload->isBodyResolved());
    }

    public function testBodyIsRestartedFromScratchOnEveryIteration(): void
    {
        $payload = new Payload(self::createBodyFactory(), []);

        foreach ($payload->bodyToIterable() as $chunk) {
            break; // breaks before full resolution
        }

        self::assertSame(['index.html', 'late.txt'], self::filenamesOf($payload));
    }

    public function testDeferredBodyStopsShortAndKeepsWhatFailed(): void
    {
        $failure = new \DomainException('The template blew up.');
        $payload = new Payload(static function () use ($failure): \Generator {
            yield ['url' => 'https://example.com'];

            throw $failure;
        }, []);

        $body = implode('', iterator_to_array($payload->bodyToIterable(), false));

        self::assertSame($failure, $payload->getFailure());
        self::assertFalse($payload->isBodyResolved());
        self::assertStringContainsString('https://example.com', $body);
        self::assertStringEndsNotWith("--\r\n", $body);
    }

    public function testFailureIsForgottenWhenTheBodyIsSentAgain(): void
    {
        $attempts = 0;
        $payload = new Payload(static function () use (&$attempts): \Generator {
            yield ['url' => 'https://example.com'];

            if (1 === ++$attempts) {
                throw new \DomainException('The template blew up.');
            }
        }, []);

        iterator_to_array($payload->bodyToIterable(), false);
        self::assertInstanceOf(\DomainException::class, $payload->getFailure());

        iterator_to_array($payload->bodyToIterable(), false);
        self::assertNull($payload->getFailure());
        self::assertTrue($payload->isBodyResolved());
    }

    public function testFieldsGivenUpfrontStillThrowWhileTheBodyIsSent(): void
    {
        $payload = new Payload([['files' => new DataPart(new File('/srv/app/assets/missing.pdf'))]], []);

        $this->expectException(InvalidArgumentException::class);

        iterator_to_array($payload->bodyToIterable(), false);
    }

    public function testPreparedHeadersCarryTheBoundaryOfTheBody(): void
    {
        $payload = new Payload([['url' => 'https://example.com']], ['Gotenberg-Trace' => 'debug']);

        $headers = $payload->getPreparedHeaders();
        $contentType = $headers->get('Content-Type');
        self::assertInstanceOf(ParameterizedHeader::class, $contentType);
        self::assertSame('multipart/form-data', $contentType->getValue());
        self::assertTrue($headers->has('Gotenberg-Trace'));

        $boundary = $contentType->getParameter('boundary');
        $body = implode('', iterator_to_array($payload->bodyToIterable(), false));

        self::assertStringStartsWith('--'.$boundary."\r\n", $body);
        self::assertStringEndsWith('--'.$boundary."--\r\n", $body);
    }

    public function testHeadersDoNotDescribeTheBody(): void
    {
        $payload = new Payload([['url' => 'https://example.com']], ['Gotenberg-Trace' => 'debug']);

        self::assertSame(['gotenberg-trace'], $payload->getHeaders()->getNames());
    }

    public function testFormDataIsRefusedUntilADeferredBodyHasBeenSent(): void
    {
        $payload = new Payload(self::createBodyFactory(), []);

        try {
            $payload->getFormData();

            self::fail('A deferred body has no form data before it is sent.');
        } catch (LogicException $e) {
            self::assertStringContainsString('bodyToIterable()', $e->getMessage());
        }

        self::filenamesOf($payload);

        self::assertCount(2, $payload->getFormData()->getParts());
    }

    /**
     * @return \Closure(): \Generator<int, array<string, mixed>>
     */
    private static function createBodyFactory(): \Closure
    {
        $registered = [];

        return static function () use (&$registered): \Generator {
            $registered = [];

            yield ['files' => new StreamedDataPart(static function () use (&$registered): \Generator {
                yield '<html>';
                $registered[] = 'late.txt';
                yield '</html>';
            }, 'index.html', 'text/html')];

            foreach ($registered as $name) {
                yield ['files' => new StreamedDataPart(static fn (): \Generator => yield 'late', $name, 'text/plain')];
            }
        };
    }

    /**
     * @return list<string>
     */
    private static function filenamesOf(Payload $payload): array
    {
        $body = implode('', iterator_to_array($payload->bodyToIterable(), false));

        preg_match_all('/filename="([^"]+)"/', $body, $matches);

        return $matches[1];
    }
}
