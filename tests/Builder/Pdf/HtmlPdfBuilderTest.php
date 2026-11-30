<?php

namespace Sensiolabs\GotenbergBundle\Tests\Builder\Pdf;

use PHPUnit\Framework\Attributes\TestWith;
use Sensiolabs\GotenbergBundle\Builder\BuilderInterface;
use Sensiolabs\GotenbergBundle\Builder\Payload;
use Sensiolabs\GotenbergBundle\Builder\Pdf\HtmlPdfBuilder;
use Sensiolabs\GotenbergBundle\Builder\Util\StreamedDataPart;
use Sensiolabs\GotenbergBundle\Builder\ValueObject\StreamedPart;
use Sensiolabs\GotenbergBundle\Exception\InvalidBuilderConfiguration;
use Sensiolabs\GotenbergBundle\Exception\MissingRequiredFieldException;
use Sensiolabs\GotenbergBundle\Exception\PartRenderingException;
use Sensiolabs\GotenbergBundle\Formatter\AssetBaseDirFormatter;
use Sensiolabs\GotenbergBundle\Test\Builder\GotenbergBuilderTestCase;
use Sensiolabs\GotenbergBundle\Tests\Builder\Behaviors\ChromiumPdfTestCaseTrait;
use Sensiolabs\GotenbergBundle\Tests\Builder\Behaviors\EmbedTestCaseTrait;
use Sensiolabs\GotenbergBundle\Tests\CollectDeprecationsTrait;
use Sensiolabs\GotenbergBundle\Tests\PayloadCapturingClient;
use Sensiolabs\GotenbergBundle\Twig\GotenbergExtension;
use Sensiolabs\GotenbergBundle\Twig\GotenbergRuntime;
use Symfony\Component\DependencyInjection\Container;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\TwigFunction;

/**
 * @extends GotenbergBuilderTestCase<HtmlPdfBuilder>
 */
final class HtmlPdfBuilderTest extends GotenbergBuilderTestCase
{
    /** @use ChromiumPdfTestCaseTrait<HtmlPdfBuilder> */
    use ChromiumPdfTestCaseTrait;
    use CollectDeprecationsTrait;

    /** @use EmbedTestCaseTrait<HtmlPdfBuilder> */
    use EmbedTestCaseTrait;

    protected function createBuilder(): HtmlPdfBuilder
    {
        return new HtmlPdfBuilder();
    }

    /**
     * @param HtmlPdfBuilder $builder
     */
    protected function initializeBuilder(BuilderInterface $builder, Container $container): HtmlPdfBuilder
    {
        return $builder
            ->contentFile('files/content.html')
        ;
    }

    public function testRequiredFormData(): void
    {
        $this->expectException(MissingRequiredFieldException::class);
        $this->expectExceptionMessage('Content is required');

        $this->getBuilder()
            ->generate()
        ;
    }

    public function testOutputFilename(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $this->getBuilder()
            ->contentFile('files/content.html')
            ->filename('test')
            ->generate()
        ;

        $this->assertGotenbergEndpoint('/forms/chromium/convert/html');
        $this->assertGotenbergHeader('Gotenberg-Output-Filename', 'test');
    }

    public function testWidth(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $this->getBuilder()
            ->contentFile('files/content.html')
            ->filename('test')
            ->paperWidth(200)
            ->paperHeight(150)
            ->generate()
        ;

        $this->assertGotenbergFormData('paperWidth', '200in');
        $this->assertGotenbergFormData('paperHeight', '150in');

        $this->assertGotenbergEndpoint('/forms/chromium/convert/html');
        $this->assertGotenbergHeader('Gotenberg-Output-Filename', 'test');
    }

    public function testWithTwigContentFile(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $twig = new Environment(new FilesystemLoader(self::FIXTURE_DIR), [
            'strict_variables' => true,
        ]);

        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        $this->container->set('twig', $twig);

        $this->getBuilder()
            ->content('templates/content.html.twig', ['name' => 'world'])
            ->generate()
        ;

        $expected = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My PDF</title>
            </head>
            <body>
                <h1>Hello world!</h1>
                <img src="logo.png" />
            </body>
        </html>

        HTML;

        $this->assertContentFile('index.html', 'text/html', $expected);
    }

    public function testWithLazyTwigContent(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $twig = new Environment(new FilesystemLoader(self::FIXTURE_DIR), [
            'strict_variables' => true,
        ]);

        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        $this->container->set('twig', $twig);

        $this->getBuilder()
            ->lazy()
            ->header('templates/header.html.twig', ['name' => 'world'])
            ->content('templates/content.html.twig', ['name' => 'world'])
            ->footer('templates/footer.html.twig', ['name' => 'world'])
            ->generate()
        ;

        $this->assertContentFileIsStreamed('header.html');
        $this->assertContentFileIsStreamed('index.html');
        $this->assertContentFileIsStreamed('footer.html');

        $this->assertContentFileContains('header.html', 'text/html', 'My Header');
        $this->assertContentFileContains('index.html', 'text/html', 'My PDF');
        $this->assertContentFileContains('footer.html', 'text/html', 'My Footer');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTwigContentRegistersAssetsFromTheTemplate(bool $lazy): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $twig = new Environment(new FilesystemLoader(self::FIXTURE_DIR), [
            'strict_variables' => true,
        ]);
        $twig->addExtension(new GotenbergExtension());
        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        $this->container->set('twig', $twig);

        $this->getBuilder()
            ->lazy($lazy)
            ->content('templates/header_with_asset.html.twig', ['name' => 'world'])
            ->generate()
        ;

        $this->assertGotenbergFormDataFile('files', 'image/png', self::FIXTURE_DIR.'/assets/logo.png');
    }

    public function testTwigContentKeepsWhatLegacyFunctionsEcho(): void
    {
        $this->useTwigTemplates(
            ['legacy.html.twig' => '<p>before</p>{{ legacy() }}<p>after</p>'],
            ['legacy' => static function (): void { echo '<b>echoed</b>'; }],
        );

        $this->expectOutputString('');

        $this->getBuilder()
            ->content('legacy.html.twig')
            ->generate()
        ;

        $this->assertContentFile('index.html', 'text/html', '<p>before</p><b>echoed</b><p>after</p>');
    }

    public function testGenerateDoesNotReadTheFilesOfANonLazyBody(): void
    {
        $this->getBuilder()
            ->contentRaw('<html></html>')
            ->addAsset('/srv/app/assets/logo.png')
            ->generate()
        ;

        $this->assertGotenbergFormDataFile('files', 'image/png', '/srv/app/assets/logo.png');
    }

    public function testLazyTwigContentIsOnlyRenderedWhenTheBodyIsSent(): void
    {
        $renderings = 0;
        $this->useTwigTemplates(
            ['counted.html.twig' => '<p>rendering {{ count() }}</p>'],
            ['count' => static function () use (&$renderings): int { return ++$renderings; }],
        );

        $client = new PayloadCapturingClient();
        $this->container->set('sensiolabs_gotenberg.client', $client);

        $this->getBuilder()
            ->lazy()
            ->content('counted.html.twig')
            ->generate()
        ;

        self::assertSame(0, $renderings);

        $body = implode('', iterator_to_array($client->getPayload()->bodyToIterable(), false));

        self::assertStringContainsString('<p>rendering 1</p>', $body);
    }

    public function testLazyTwigContentReportsRenderingErrorsOnItsOwnResult(): void
    {
        $this->useTwigTemplates(
            ['broken.html.twig' => '<p>before</p>{{ fail() }}'],
            ['fail' => static function (): never { throw new \DomainException('The template blew up.'); }],
        );

        $client = new PayloadCapturingClient();
        $this->container->set('sensiolabs_gotenberg.client', $client);

        $builder = $this->getBuilder()
            ->lazy()
            ->content('broken.html.twig')
        ;
        $results = [$builder->generate(), $builder->generateAsync()];

        foreach ($client->getPayloads() as $payload) {
            iterator_to_array($payload->bodyToIterable(), false);
        }

        foreach ($results as $result) {
            try {
                $result->getStatusCode();

                self::fail('A result must report the failure of its own request body.');
            } catch (PartRenderingException $e) {
                self::assertStringStartsWith('Could not render template "broken.html.twig" into PDF part "index.html".', $e->getMessage());
            }
        }
    }

    public function testLazyRenderingFailureIsKeptByTheClientAsserter(): void
    {
        $this->useTwigTemplates(
            ['broken.html.twig' => '<p>before</p>{{ fail() }}'],
            ['fail' => static function (): never { throw new \DomainException('The template blew up.'); }],
        );

        try {
            $this->getBuilder()
                ->lazy()
                ->content('broken.html.twig')
                ->generate()
            ;

            self::fail('A result that is never read must report the failure of its request body.');
        } catch (PartRenderingException $e) {
            self::assertSame($e, $this->client->getThrowable());
        }
    }

    public function testLazyRequestsKeepTheirContentWhenTheBuilderIsReused(): void
    {
        $this->useTwigTemplates([
            'invoice.html.twig' => '<p>invoice for {{ customer }}</p><img src="{{ gotenberg_asset("assets/logo.png") }}" />',
        ]);

        $client = new PayloadCapturingClient();
        $this->container->set('sensiolabs_gotenberg.client', $client);

        $builder = $this->getBuilder()->lazy();
        $builder->content('invoice.html.twig', ['customer' => 'alice'])->generate();
        $builder->content('invoice.html.twig', ['customer' => 'bob'])->landscape()->generate();

        $bodies = array_map(
            static fn (Payload $payload): string => implode('', iterator_to_array($payload->bodyToIterable(), false)),
            $client->getPayloads(),
        );

        self::assertCount(2, $bodies);

        self::assertStringContainsString('invoice for alice', $bodies[0]);
        self::assertStringNotContainsString('invoice for bob', $bodies[0]);
        self::assertStringNotContainsString('name="landscape"', $bodies[0]);
        self::assertStringContainsString('filename="logo.png"', $bodies[0]);

        self::assertStringContainsString('invoice for bob', $bodies[1]);
        self::assertStringContainsString('name="landscape"', $bodies[1]);
        self::assertStringContainsString('filename="logo.png"', $bodies[1]);
    }

    public function testLazyTwigContentStillValidatesTheConfigurationOnGenerate(): void
    {
        $renderings = 0;
        $this->useTwigTemplates(
            ['counted.html.twig' => '<p>rendering {{ count() }}</p>'],
            ['count' => static function () use (&$renderings): int { return ++$renderings; }],
        );

        $this->container->set('sensiolabs_gotenberg.client', new PayloadCapturingClient());

        $builder = $this->getBuilder()
            ->lazy()
            ->content('counted.html.twig')
        ;

        try {
            // @phpstan-ignore argument.type
            $builder->stampOptions(['offset' => true])->generate();

            self::fail('The configuration must be validated on generate().');
        } catch (InvalidBuilderConfiguration $e) {
            self::assertSame('The "offset" stamp option must be a string or a number, "bool" given.', $e->getMessage());
        }

        self::assertSame(0, $renderings);
    }

    public function testLazyOnlyAppliesToTheTemplatesSetAfterIt(): void
    {
        $this->useTwigTemplates(['part.html.twig' => '<p>part</p>']);

        $this->getBuilder()
            ->content('part.html.twig')
            ->lazy()
            ->header('part.html.twig')
            ->lazy(false)
            ->footer('part.html.twig')
            ->generate()
        ;

        $streamed = [];
        foreach ($this->client->getBody() as $part) {
            if ($part instanceof StreamedDataPart) {
                $streamed[] = $part->getFilename();
            }
        }

        self::assertSame(['header.html'], $streamed);
    }

    public function testLazyPartsKeepTheirBuilderWhenTheirRenderingsInterleave(): void
    {
        $this->useTwigTemplates([
            'first.html.twig' => '<p>first</p><img src="{{ gotenberg_asset("assets/logo.png") }}" />',
            'second.html.twig' => '<p>second</p>',
        ]);

        $builder = $this->getBuilder()
            ->lazy()
            ->header('first.html.twig')
            ->content('second.html.twig')
        ;

        $first = $builder->getBodyBag()->get('header.html');
        $second = $builder->getBodyBag()->get('index.html');
        self::assertInstanceOf(StreamedPart::class, $first);
        self::assertInstanceOf(StreamedPart::class, $second);

        // The first rendering is suspended on its first chunk while the second one runs and releases the runtime.
        $firstRendering = ($first->renderer)();
        $html = $firstRendering->current();
        iterator_to_array(($second->renderer)(), false);

        for ($firstRendering->next(); $firstRendering->valid(); $firstRendering->next()) {
            $html .= $firstRendering->current();
        }

        self::assertSame('<p>first</p><img src="logo.png" />', $html);

        $assets = $builder->getBodyBag()->get('assets');
        self::assertIsArray($assets);
        self::assertCount(1, $assets);
    }

    /**
     * @param array<string, string>   $templates
     * @param array<string, callable> $functions
     */
    private function useTwigTemplates(array $templates, array $functions = []): void
    {
        $twig = new Environment(new ArrayLoader($templates), [
            'strict_variables' => true,
        ]);
        $twig->addExtension(new GotenbergExtension());
        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        foreach ($functions as $name => $function) {
            $twig->addFunction(new TwigFunction($name, $function, ['is_safe' => ['html']]));
        }

        $this->container->set('twig', $twig);
    }

    public function testWithRawHtmlWithHeaderAndFooterParts(): void
    {
        $this->getBuilder()
            ->headerRaw(<<<HTML
            <!DOCTYPE html>
            <html lang="en">
                <head>
                    <meta charset="utf-8" />
                    <title>My PDF Header</title>
                </head>
                <body>
                    <h1>Hello world!</h1>
                    <img src="logo.png" />
                </body>
            </html>
            HTML)
            ->contentRaw(<<<HTML
            <!DOCTYPE html>
            <html lang="en">
                <head>
                    <meta charset="utf-8" />
                    <title>My PDF</title>
                </head>
                <body>
                    <h2>Hello world!</h2>
                    <img src="logo.png" />
                </body>
            </html>
            HTML)
            ->footerRaw(<<<HTML
            <!DOCTYPE html>
            <html lang="en">
                <head>
                    <meta charset="utf-8" />
                    <title>My PDF Footer</title>
                </head>
                <body>
                    <h6>Hello world!</h6>
                    <img src="logo.png" />
                </body>
            </html>
            HTML)
            ->generate()
        ;

        $this->assertContentFile('header.html', 'text/html', <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My PDF Header</title>
            </head>
            <body>
                <h1>Hello world!</h1>
                <img src="logo.png" />
            </body>
        </html>
        HTML);

        $this->assertContentFile('index.html', 'text/html', <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My PDF</title>
            </head>
            <body>
                <h2>Hello world!</h2>
                <img src="logo.png" />
            </body>
        </html>
        HTML);

        $this->assertContentFile('footer.html', 'text/html', <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My PDF Footer</title>
            </head>
            <body>
                <h6>Hello world!</h6>
                <img src="logo.png" />
            </body>
        </html>
        HTML);
    }

    public function testWithTwigAndHeaderFooterParts(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $twig = new Environment(new FilesystemLoader(self::FIXTURE_DIR), [
            'strict_variables' => true,
        ]);

        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        $this->container->set('twig', $twig);

        $this->getBuilder()
            ->header('templates/header.html.twig', ['name' => 'header'])
            ->content('templates/content.html.twig', ['name' => 'world'])
            ->footer('templates/footer.html.twig', ['name' => 'footer'])
            ->generate()
        ;

        $expectedHeader = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My Header</title>
            </head>
            <body>
                <h1>Hello header!</h1>
            </body>
        </html>

        HTML;

        $expectedContent = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My PDF</title>
            </head>
            <body>
                <h1>Hello world!</h1>
                <img src="logo.png" />
            </body>
        </html>

        HTML;

        $expectedFooter = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <title>My Footer</title>
            </head>
            <body>
                <h1>Hello footer!</h1>
            </body>
        </html>

        HTML;

        $this->assertContentFile('header.html', 'text/html', $expectedHeader);
        $this->assertContentFile('index.html', 'text/html', $expectedContent);
        $this->assertContentFile('footer.html', 'text/html', $expectedFooter);
    }

    public function testFilesAsHeaderAndFooter(): void
    {
        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $this->getBuilder()
            ->headerFile('files/header.html')
            ->contentFile('files/content.html')
            ->footerFile('files/footer.html')
            ->filename('test')
            ->generate()
        ;

        $this->assertGotenbergEndpoint('/forms/chromium/convert/html');
        $this->assertGotenbergHeader('Gotenberg-Output-Filename', 'test');

        $this->assertContentFile('header.html');
        $this->assertContentFile('index.html');
        $this->assertContentFile('footer.html');
    }

    public function testWithInvalidTwigTemplate(): void
    {
        $this->expectException(PartRenderingException::class);

        $this->container->set('asset_base_dir_formatter', new AssetBaseDirFormatter(self::FIXTURE_DIR, [self::FIXTURE_DIR]));

        $twig = new Environment(new FilesystemLoader(self::FIXTURE_DIR), [
            'strict_variables' => true,
        ]);

        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
            public function load(string $class): object|null
            {
                return GotenbergRuntime::class === $class ? new GotenbergRuntime() : null;
            }
        });

        $this->container->set('twig', $twig);

        $this->getBuilder()
            ->content('templates/invalid.html.twig', ['name' => 'world'])
            ->generate()
        ;
    }

    public function testTwigDependencyRequirement(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Twig is required to use "Sensiolabs\GotenbergBundle\Builder\Behaviors\Dependencies\TwigAwareTrait::getTwig" method. Try to run "composer require symfony/twig-bundle".');

        $this->getBuilder()
            ->content('templates/content.html.twig', ['name' => 'world'])
            ->generate()
        ;
    }

    /**
     * Counterpart of the screenshot builders: PDF builders keep the real header*() and footer*()
     * implementation, no deprecation must be triggered.
     */
    public function testContentHeaderAndFooterAreNotDeprecated(): void
    {
        $deprecations = $this->collectDeprecations(function (): void {
            $this->getBuilder()
                ->contentRaw('<h2>The content</h2>')
                ->headerRaw('<h1>The header</h1>')
                ->footerRaw('<h6>The footer</h6>')
                ->generate()
            ;
        });

        self::assertSame([], $deprecations);

        $this->assertContentFile('header.html', 'text/html', '<h1>The header</h1>');
        $this->assertContentFile('index.html', 'text/html', '<h2>The content</h2>');
        $this->assertContentFile('footer.html', 'text/html', '<h6>The footer</h6>');
    }
}
