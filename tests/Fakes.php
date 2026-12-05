<?php

declare(strict_types=1);

/**
 * Stand-ins for the outside world, shared by all tests: the Gateway connection and cPanel's UAPI.
 */

use SslPlugin\Cpanel\Uapi;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Gateway\TransportException;

/** Records what the client sends and answers what the test prepared */
final class FakeTransport implements HttpTransport
{
    /** @var array<int,array{method:string,url:string,headers:array,body:?string,timeout:int}> */
    public array $sent = [];

    /** @param HttpResponse|TransportException|array<int,HttpResponse|TransportException> $answer one answer for every call, or a list used in order (the last one repeats) */
    public function __construct(private HttpResponse|TransportException|array $answer)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $this->sent[] = compact('method', 'url', 'headers', 'body', 'timeout');
        $answer = $this->answer;
        if (is_array($answer)) {
            $answer = count($this->answer) > 1 ? array_shift($this->answer) : $this->answer[0];
        }
        if ($answer instanceof TransportException) {
            throw $answer;
        }

        return $answer;
    }
}

/** Answers UAPI calls from a prepared table and records what was asked */
#[AllowDynamicProperties]
final class FakeUapi implements Uapi
{
    /** @var array<int,array{0:string,1:array}> */
    public array $calls = [];

    /** @param array<string,mixed> $answers "Module::function" => data, or a UapiException to throw */
    public function __construct(private array $answers)
    {
    }

    public function call(string $module, string $function, array $arguments = []): mixed
    {
        $name          = $module . '::' . $function;
        $this->calls[] = [$name, $arguments];
        $answer        = $this->answers[$name] ?? null;
        if ($answer instanceof Closure) {
            $answer = $answer($arguments);
        }
        if ($answer instanceof UapiException) {
            throw $answer;
        }

        return $answer;
    }

    /** @return array<int,array> */
    public function argumentsOf(string $name): array
    {
        return array_values(array_map(static fn (array $c): array => $c[1], array_filter($this->calls, static fn (array $c): bool => $c[0] === $name)));
    }
}
