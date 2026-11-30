# Lazy rendering of Twig templates

By default, `content()`, `header()` and `footer()` render their Twig template right away and keep the whole HTML in memory until the request is sent to Gotenberg.

With `lazy()`, the template is only rendered while the HTTP request body is sent, and the HTML is streamed to Gotenberg chunk by chunk. Peak memory no longer grows with the size of the document.

```php
namespace App\Controller;

use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Component\HttpFoundation\Response;

class YourController
{
    public function yourControllerMethod(GotenbergPdfInterface $gotenberg): Response
    {
        return $gotenberg->html()
            ->lazy()
            ->content('content.html.twig', ['my_var' => 'value'])
            ->generate()
            ->stream()
        ;
    }
}
```

It can also be the default of a builder:

```yaml
# config/packages/sensiolabs_gotenberg.yaml

sensiolabs_gotenberg:
    default_options:
        pdf:
            html:
                lazy: true
```

## What changes with lazy rendering

> [!WARNING]
> Lazy rendering moves the rendering of your templates from your code to the HTTP request. Read the points below before enabling it.

- **Call `lazy()` first.** It only applies to the templates set after it: `->content('a.html.twig')->lazy()` renders `a.html.twig` right away.
- **Rendering errors are reported by the result.** A template that cannot be loaded (missing file, syntax error) still makes `content()`, `header()` or `footer()` throw. An error raised while it renders is thrown as a `PartRenderingException` by the result of that request: on the first call that reads it, such as `getStatusCode()`, `stream()` or `process()`, or when the result is destroyed without having been read. With the profiler enabled, `generate()` reads the result itself.
- **A template that fails still sends a request.** Its body stops short, Gotenberg rejects it with a 400, and the result throws the rendering error instead of that answer.
- **The builder is read by `generate()`, the template context is not.** Changing the builder after `generate()` does not affect a request that is not sent yet, and its configuration is validated by `generate()`. The template itself renders later: it sees its context objects, and ambient state such as the locale, as they are when the request is sent.
- **The HTTP client must stream the request body.** `CurlHttpClient` does. `NativeHttpClient` reads the whole body before sending it: the template is rendered by `generate()` and nothing is saved.
- **Rendering time counts against two timeouts.** Gotenberg waits for the whole form while the template renders, so a slow template can exceed its API timeout (30 seconds by default, see `--api-timeout`). A template that produces nothing for longer than the `timeout` option of the HTTP client (60 seconds by default) fails with an idle timeout.
- **A template cannot make HTTP requests through the transport that sends it.** A Twig function doing so fails while the body is being sent. In a Symfony application, every HTTP client service shares that transport.
- **Templates must yield their output.** What a Twig function or a legacy node `echo`es instead of returning is not captured: it goes to the output of your application, not to the document.
- **A retried request renders the template again.** With `RetryableHttpClient`, each attempt sends a freshly rendered body.

## Writing your own client

A custom `GotenbergClientInterface` must send a deferred body with `Payload::bodyToIterable()` and the headers of `Payload::getPreparedHeaders()`, which carry the matching multipart boundary. `Payload::getFormData()` throws a `LogicException` until such a body has been sent, as the assets a template registers are only known once it has rendered.

A deferred body that fails while it is sent does not throw: it stops short and keeps the error in `Payload::getFailure()`, which the result returned by the builder throws.
